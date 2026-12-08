<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiAffiliationEntitlement;
use App\Models\AiPlan;
use App\Models\AiResetBank;
use App\Models\AiResetBankEvent;
use App\Models\AiRoleEntitlement;
use App\Models\AiUsageLedger;
use App\Models\UserAiSubscription;
use Illuminate\Support\Carbon;

final class AiResetBankWindowSettlement
{
    /** The caller holds the ledger lock and saves the usage and journal changes together. */
    public static function reopenAfterUsage(AiUsageLedger $ledger): void
    {
        if ($ledger->bank_settled_at === null || $ledger->reset_at !== null
            || ! array_key_exists('bank_credit_ceiling', $ledger->getAttributes())) {
            return;
        }
        if ($ledger->bank_source_limit === null && $ledger->bank_credit_ceiling === null) {
            // A pre-migration posting records the actual deposit after clipping.
            // Only that amount can safely be reversed.
            $posted = AiResetBankEvent::query()->where('user_id', $ledger->user_id)
                ->where('event_type', 'banked')->where('window_type', $ledger->period_type)
                ->where('meta->ledger_id', $ledger->id)->value('tokens_delta');
            if ($posted > 0) {
                $ledger->bank_credit_ceiling = $ledger->bank_credited_tokens = (int) $posted;
            }
        }
        if ($ledger->bank_credit_ceiling !== null) {
            $ledger->bank_settled_at = null;
        }
    }

    public static function sourceWindow(?int $weekly, ?int $monthly, bool $bypass = false): ?string
    {
        if ($bypass) {
            return null;
        }
        if ($weekly !== null) {
            return AiUsageLedgerService::PERIOD_WEEKLY;
        }

        return $monthly === null ? null : AiUsageLedgerService::PERIOD_MONTHLY;
    }

    /** Called inside the transaction holding the bank row lock. */
    public function settle(AiResetBank $bank, int $cap, array $entitlement, Carbon $now, Carbon $anchor): Carbon
    {
        $ledgers = AiUsageLedger::query()
            ->where('user_id', $bank->user_id)
            ->where('window_ends_at', '<=', $now)
            ->whereNull('bank_settled_at')
            ->orderBy('window_ends_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $legacyLimits = [];
        foreach ($ledgers as $ledger) {
            if ($ledger->reset_at === null && $ledger->bank_source_limit === null) {
                // Older writers did not snapshot the quota. Resolve the owner of the
                // window once per scope, even when the subscription has since expired.
                $scope = explode(':', $ledger->period_key);
                $key = $scope[0] === 'free' ? 'free' : implode(':', array_slice($scope, 0, 2));
                $limits = $legacyLimits[$key] ??= $this->legacyLimits($bank->user_id, $scope, $entitlement);
                $ledger->bank_source_limit = $limits[$ledger->period_type] ?? 0;
            }
            if ($ledger->reset_at === null && $ledger->bank_source_limit > 0) {
                $this->bookCredit($bank, $ledger, $cap, $now);
                if ($ledger->window_ends_at->gt($anchor)) {
                    $anchor = $ledger->window_ends_at->copy();
                }
            }
            $ledger->bank_settled_at = $now;
            $ledger->save();
        }

        return $anchor;
    }

    private function bookCredit(AiResetBank $bank, AiUsageLedger $ledger, int $cap, Carbon $now): void
    {
        $limit = $ledger->bank_source_limit;
        $remaining = max(0, $limit - $ledger->total_tokens);
        $ratio = $ledger->total_tokens === 0
            ? AiResetBankService::IDLE_CAPTURE_RATIO : AiResetBankService::BANK_CAPTURE_RATIO;
        $earned = $remaining > $limit * AiResetBankService::MIN_REMAINING_RATIO ? (int) floor($remaining * $ratio) : 0;

        // A callback can arrive after the user spends a ticket. Never re-award
        // credit that was already clipped by capacity at the original settlement.
        $isCorrection = $ledger->bank_credit_ceiling !== null;
        $ledger->bank_credit_ceiling ??= $bank->creditRoom($cap);
        $target = min($earned, $ledger->bank_credit_ceiling);
        $delta = $bank->applyTokenDelta($target - $ledger->bank_credited_tokens, $cap);
        $ledger->bank_credited_tokens += $delta;
        if ($ledger->bank_credited_tokens < $target) {
            $ledger->bank_credit_ceiling = $ledger->bank_credited_tokens;
        }

        if ($delta !== 0) {
            AiResetBankEvent::query()->create([
                'user_id' => $bank->user_id,
                'event_type' => $isCorrection ? 'bank_adjusted' : 'banked',
                'window_type' => $ledger->period_type,
                'tokens_delta' => $delta,
                'meta' => ['ledger_id' => $ledger->id, 'capture_ratio' => $ratio],
                'created_at' => $now,
            ]);
        }
    }

    /** Best available terms for unbooked pre-migration windows. */
    private function legacyLimits(int $userId, array $scope, array $current): array
    {
        [$kind, $id] = array_pad($scope, 2, null);
        if ($kind === 'sub') {
            $sub = UserAiSubscription::with('plan')->where('user_id', $userId)->find($id);
            $weekly = $sub?->weekly_token_limit_snapshot ?? $sub?->plan?->weekly_token_limit;
            $monthly = $sub?->monthly_token_limit_snapshot ?? $sub?->plan?->monthly_token_limit;
        } elseif (in_array($kind, ['free', 'role', 'aff'], true)) {
            $rule = match ($kind) {
                'role' => AiRoleEntitlement::with('plan')->where('role_key', $id)->first(),
                'aff' => AiAffiliationEntitlement::with('plan')->find($id),
                default => null,
            };
            if ($kind !== 'free' && ($rule === null || $rule->bypass_limits)) {
                return [];
            }
            $plan = $rule?->plan ?? AiPlan::where('code', 'free')->first();
            $weekly = $rule?->custom_weekly_token_limit ?? $plan?->weekly_token_limit;
            $monthly = $rule?->custom_monthly_token_limit ?? $plan?->monthly_token_limit;
        } else {
            // Preserve the historical policy for old, unscoped ledger keys.
            $weekly = $current['weekly_token_limit'] ?? null;
            $monthly = $current['monthly_token_limit'] ?? null;
            if ($current['bypass_limits'] ?? false) {
                return [];
            }
        }

        $source = self::sourceWindow($weekly, $monthly);

        return $source === null ? [] : [$source => $weekly ?? $monthly];
    }
}
