<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiAffiliationEntitlement;
use App\Models\AiPlan;
use App\Models\AiRoleEntitlement;
use App\Models\User;
use App\Models\UserAiSubscription;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

final class AiEntitlementResolver
{
    public function __construct(
        private readonly AiUsageLedgerService $ledgerService
    ) {}

    public function resolve(User $user): AiEntitlement
    {
        $timezone = (string) config('ai_subscription.timezone', 'Asia/Jakarta');
        $nowTz = Carbon::now($timezone);
        $dailyKey = $nowTz->format('Y-m-d');

        if (! AiSubscriptionSchema::isReady()) {
            Log::warning('ai.subscription.schema_pending');

            return $this->fromFreePlan(null, $dailyKey);
        }

        $freePlan = AiPlan::query()->where('code', 'free')->first();
        $candidates = [];

        // 1. Role override
        $roleKey = $user->roleKeyFromAdminLevel();
        $roleRule = AiRoleEntitlement::query()
            ->with('plan')
            ->where('role_key', $roleKey)
            ->where('is_active', true)
            ->first();

        if ($roleRule !== null) {
            $candidates[] = $this->fromRoleRule($roleRule, $freePlan, $dailyKey, $nowTz, $user);
        }

        // 2. Verified affiliation override (ONLY when affiliation is verified)
        if ($user->hasVerifiedAffiliation() && $user->affiliation_template_id !== null) {
            $affiliationRule = AiAffiliationEntitlement::query()
                ->with('plan')
                ->where('affiliation_template_id', $user->affiliation_template_id)
                ->where('is_active', true)
                ->first();

            if ($affiliationRule !== null && $affiliationRule->isCurrentlyActive()) {
                $candidates[] = $this->fromAffiliationRule($affiliationRule, $freePlan, $dailyKey, $nowTz, $user);
            }
        }

        // 3. Active paid or manually granted user subscription
        $activeSub = UserAiSubscription::query()
            ->with('plan')
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->where('ends_at', '>', now())
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->first();

        if ($activeSub !== null && $activeSub->plan !== null) {
            $candidates[] = $this->fromUserSubscription($activeSub, $dailyKey);
        }

        if ($candidates === []) {
            return $this->fromFreePlan($freePlan, $dailyKey);
        }

        // Bypass always wins (role bypass > affiliation bypass)
        foreach ($candidates as $candidate) {
            if ($candidate['entitlement']->bypassLimits) {
                return $candidate['entitlement'];
            }
        }

        usort($candidates, function (array $a, array $b): int {
            $scoreCmp = $b['score'] <=> $a['score'];
            if ($scoreCmp !== 0) {
                return $scoreCmp;
            }

            return $b['priority'] <=> $a['priority'];
        });

        return $candidates[0]['entitlement'];
    }

    /**
     * @return array<string, mixed>
     */
    public function summaryFor(User $user): array
    {
        $entitlement = $this->resolve($user);
        $usage = $this->ledgerService->usageSnapshot(
            $user->id,
            $entitlement->dailyPeriodKey,
            $entitlement->cyclePeriodKey,
            $entitlement->windowScopePrefix
        );

        return $entitlement->toApiArray($usage, route('ai-subscription.index'));
    }

    /**
     * @return array{entitlement: AiEntitlement, score: int, priority: int}
     */
    private function fromRoleRule(AiRoleEntitlement $rule, ?AiPlan $freePlan, string $dailyKey, Carbon $nowTz, User $user): array
    {
        $basePlan = $rule->plan ?? $freePlan;
        $allModes = array_map(fn (ResponseMode $m) => $m->value, ResponseMode::cases());
        $latestAssignmentAt = $user->isAdminOnly()
            ? \App\Models\AdminAssignment::query()
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->max('assigned_at')
            : null;
        $effectiveStart = collect([$rule->created_at, $latestAssignmentAt])
            ->filter()
            ->map(static fn ($ts): Carbon => Carbon::parse($ts))
            ->sortByDesc(static fn (Carbon $ts): int => $ts->getTimestamp())
            ->first();

        if ($rule->bypass_limits) {
            $entitlement = new AiEntitlement(
                planCode: $basePlan?->code ?? 'pro',
                planName: $basePlan?->name ?? 'Unlimited',
                source: 'role_override',
                sourceLabel: 'Akses Role ('.$rule->role_key.')',
                isPaid: true,
                bypassLimits: true,
                allowedModes: $allModes,
                maxThinkingEffort: ThinkingEffort::Max,
                dailyChatLimit: null,
                dailyTokenLimit: null,
                cycleTokenLimit: null,
                dailyPeriodKey: $dailyKey,
                cyclePeriodKey: null,
                fiveHourTokenLimit: null,
                weeklyTokenLimit: null,
                monthlyTokenLimit: null,
                windowScopePrefix: 'role:'.$rule->role_key,
                inputTokenWeight: (float) ($basePlan?->input_token_weight ?? 0.5),
                outputTokenWeight: (float) ($basePlan?->output_token_weight ?? 2.0),
            );

            return ['entitlement' => $entitlement, 'score' => PHP_INT_MAX, 'priority' => 30];
        }

        $allowedModes = $rule->normalizedAllowedModesOverride() ?? ($basePlan?->normalizedAllowedModes() ?? ['eco']);
        $maxEffort = $rule->maxThinkingEffortOverrideEnum() ?? ($basePlan?->maxThinkingEffortEnum() ?? ThinkingEffort::Low);
        $dailyChat = $rule->custom_daily_chat_limit ?? $basePlan?->daily_chat_limit;
        $dailyToken = $rule->custom_daily_token_limit ?? $basePlan?->daily_token_limit;
        $cycleToken = $rule->custom_cycle_token_limit ?? $basePlan?->cycle_token_limit;
        $fiveHourToken = $rule->custom_five_hour_token_limit ?? $basePlan?->five_hour_token_limit;
        $weeklyToken = $rule->custom_weekly_token_limit ?? $basePlan?->weekly_token_limit;
        $monthlyToken = $rule->custom_monthly_token_limit ?? $basePlan?->monthly_token_limit;

        $entitlement = new AiEntitlement(
            planCode: $basePlan?->code ?? 'custom',
            planName: $basePlan?->name ?? 'Role Plan',
            source: 'role_override',
            sourceLabel: 'Akses Role ('.$rule->role_key.')',
            isPaid: ($basePlan?->code ?? 'free') !== 'free' || $cycleToken !== null || $weeklyToken !== null || ($monthlyToken !== null && $monthlyToken > 60000),
            bypassLimits: false,
            allowedModes: $allowedModes,
            maxThinkingEffort: $maxEffort,
            dailyChatLimit: $dailyChat,
            dailyTokenLimit: $dailyToken,
            cycleTokenLimit: $cycleToken,
            dailyPeriodKey: $dailyKey,
            cyclePeriodKey: $cycleToken !== null ? 'role:'.$rule->role_key.':'.$nowTz->format('Y-m') : null,
            fiveHourTokenLimit: $fiveHourToken,
            weeklyTokenLimit: $weeklyToken,
            monthlyTokenLimit: $monthlyToken,
            windowScopePrefix: 'role:'.$rule->role_key,
            inputTokenWeight: (float) ($basePlan?->input_token_weight ?? 0.5),
            outputTokenWeight: (float) ($basePlan?->output_token_weight ?? 2.0),
            startsAt: $effectiveStart,
        );

        return ['entitlement' => $entitlement, 'score' => $this->score($allowedModes, $maxEffort, $monthlyToken, $weeklyToken, $cycleToken, $dailyToken), 'priority' => 20];
    }

    /**
     * @return array{entitlement: AiEntitlement, score: int, priority: int}
     */
    private function fromAffiliationRule(AiAffiliationEntitlement $rule, ?AiPlan $freePlan, string $dailyKey, Carbon $nowTz, User $user): array
    {
        $basePlan = $rule->plan ?? $freePlan;
        $allModes = array_map(fn (ResponseMode $m) => $m->value, ResponseMode::cases());
        $effectiveStart = collect([$rule->starts_at, $rule->created_at, $user->affiliation_verified_at])
            ->filter()
            ->map(static fn ($ts): Carbon => Carbon::parse($ts))
            ->sortByDesc(static fn (Carbon $ts): int => $ts->getTimestamp())
            ->first();

        if ($rule->bypass_limits) {
            $entitlement = new AiEntitlement(
                planCode: $basePlan?->code ?? 'pro',
                planName: $basePlan?->name ?? 'Afiliasi',
                source: 'affiliation',
                sourceLabel: 'Afiliasi Terverifikasi',
                isPaid: true,
                bypassLimits: true,
                allowedModes: $allModes,
                maxThinkingEffort: ThinkingEffort::Max,
                dailyChatLimit: null,
                dailyTokenLimit: null,
                cycleTokenLimit: null,
                dailyPeriodKey: $dailyKey,
                cyclePeriodKey: null,
                fiveHourTokenLimit: null,
                weeklyTokenLimit: null,
                monthlyTokenLimit: null,
                windowScopePrefix: 'aff:'.$rule->id,
                inputTokenWeight: (float) ($basePlan?->input_token_weight ?? 0.5),
                outputTokenWeight: (float) ($basePlan?->output_token_weight ?? 2.0),
                startsAt: $effectiveStart,
                endsAt: $rule->ends_at,
            );

            return ['entitlement' => $entitlement, 'score' => PHP_INT_MAX - 1, 'priority' => 15];
        }

        $allowedModes = $rule->normalizedAllowedModesOverride() ?? ($basePlan?->normalizedAllowedModes() ?? ['eco']);
        $maxEffort = $rule->maxThinkingEffortOverrideEnum() ?? ($basePlan?->maxThinkingEffortEnum() ?? ThinkingEffort::Low);
        $dailyChat = $rule->custom_daily_chat_limit ?? $basePlan?->daily_chat_limit;
        $dailyToken = $rule->custom_daily_token_limit ?? $basePlan?->daily_token_limit;
        $cycleToken = $rule->custom_cycle_token_limit ?? $basePlan?->cycle_token_limit;
        $fiveHourToken = $rule->custom_five_hour_token_limit ?? $basePlan?->five_hour_token_limit;
        $weeklyToken = $rule->custom_weekly_token_limit ?? $basePlan?->weekly_token_limit;
        $monthlyToken = $rule->custom_monthly_token_limit ?? $basePlan?->monthly_token_limit;

        $entitlement = new AiEntitlement(
            planCode: $basePlan?->code ?? 'plus',
            planName: $basePlan?->name ?? 'Afiliasi',
            source: 'affiliation',
            sourceLabel: 'Afiliasi Terverifikasi',
            isPaid: ($basePlan?->code ?? 'free') !== 'free' || $cycleToken !== null || $weeklyToken !== null || ($monthlyToken !== null && $monthlyToken > 60000),
            bypassLimits: false,
            allowedModes: $allowedModes,
            maxThinkingEffort: $maxEffort,
            dailyChatLimit: $dailyChat,
            dailyTokenLimit: $dailyToken,
            cycleTokenLimit: $cycleToken,
            dailyPeriodKey: $dailyKey,
            cyclePeriodKey: $cycleToken !== null ? 'aff:'.$rule->id.':'.$nowTz->format('Y-m') : null,
            fiveHourTokenLimit: $fiveHourToken,
            weeklyTokenLimit: $weeklyToken,
            monthlyTokenLimit: $monthlyToken,
            windowScopePrefix: 'aff:'.$rule->id,
            inputTokenWeight: (float) ($basePlan?->input_token_weight ?? 0.5),
            outputTokenWeight: (float) ($basePlan?->output_token_weight ?? 2.0),
            startsAt: $effectiveStart,
            endsAt: $rule->ends_at,
        );

        return ['entitlement' => $entitlement, 'score' => $this->score($allowedModes, $maxEffort, $monthlyToken, $weeklyToken, $cycleToken, $dailyToken), 'priority' => 10];
    }

    /**
     * @return array{entitlement: AiEntitlement, score: int, priority: int}
     */
    private function fromUserSubscription(UserAiSubscription $sub, string $dailyKey): array
    {
        $plan = $sub->plan;
        $allowedModes = $plan->normalizedAllowedModes();
        $maxEffort = $plan->maxThinkingEffortEnum();
        $dailyChat = $sub->daily_chat_limit_snapshot ?? $plan->daily_chat_limit;
        $dailyToken = $sub->daily_token_limit_snapshot ?? $plan->daily_token_limit;
        $cycleToken = $sub->token_limit_snapshot ?? $plan->cycle_token_limit;
        $fiveHourToken = $sub->five_hour_token_limit_snapshot ?? $plan->five_hour_token_limit;
        $weeklyToken = $sub->weekly_token_limit_snapshot ?? $plan->weekly_token_limit;
        $monthlyToken = $sub->monthly_token_limit_snapshot ?? $plan->monthly_token_limit;
        $isManual = $sub->source === 'endmin_grant';

        $entitlement = new AiEntitlement(
            planCode: $plan->code,
            planName: $plan->name,
            source: $isManual ? 'endmin_grant' : 'paid_subscription',
            sourceLabel: $isManual ? 'Aktivasi Super Admin' : 'Langganan Aktif',
            isPaid: $plan->code !== 'free',
            bypassLimits: false,
            allowedModes: $allowedModes,
            maxThinkingEffort: $maxEffort,
            dailyChatLimit: $dailyChat,
            dailyTokenLimit: $dailyToken,
            cycleTokenLimit: $cycleToken,
            dailyPeriodKey: $dailyKey,
            cyclePeriodKey: $cycleToken !== null ? 'sub:'.$sub->id : null,
            fiveHourTokenLimit: $fiveHourToken,
            weeklyTokenLimit: $weeklyToken,
            monthlyTokenLimit: $monthlyToken,
            windowScopePrefix: 'sub:'.$sub->id,
            inputTokenWeight: (float) ($plan->input_token_weight ?? 0.5),
            outputTokenWeight: (float) ($plan->output_token_weight ?? 2.0),
            startsAt: $sub->starts_at,
            endsAt: $sub->ends_at,
            subscriptionId: $sub->id,
        );

        return ['entitlement' => $entitlement, 'score' => $this->score($allowedModes, $maxEffort, $monthlyToken, $weeklyToken, $cycleToken, $dailyToken), 'priority' => 25];
    }

    private function fromFreePlan(?AiPlan $freePlan, string $dailyKey): AiEntitlement
    {
        return new AiEntitlement(
            planCode: $freePlan?->code ?? 'free',
            planName: $freePlan?->name ?? 'Free',
            source: 'free',
            sourceLabel: 'Paket Gratis',
            isPaid: false,
            bypassLimits: false,
            allowedModes: $freePlan?->normalizedAllowedModes() ?? ['eco'],
            maxThinkingEffort: $freePlan?->maxThinkingEffortEnum() ?? ThinkingEffort::Low,
            dailyChatLimit: $freePlan?->daily_chat_limit,
            dailyTokenLimit: $freePlan?->daily_token_limit,
            cycleTokenLimit: $freePlan?->cycle_token_limit,
            dailyPeriodKey: $dailyKey,
            cyclePeriodKey: null,
            fiveHourTokenLimit: $freePlan?->five_hour_token_limit,
            weeklyTokenLimit: $freePlan?->weekly_token_limit,
            monthlyTokenLimit: $freePlan !== null ? $freePlan->monthly_token_limit : 60000,
            windowScopePrefix: 'free',
            inputTokenWeight: (float) ($freePlan?->input_token_weight ?? 0.5),
            outputTokenWeight: (float) ($freePlan?->output_token_weight ?? 2.0),
        );
    }

    /**
     * @param  list<string>  $allowedModes
     */
    private function score(
        array $allowedModes,
        ThinkingEffort $maxEffort,
        ?int $monthlyToken,
        ?int $weeklyToken,
        ?int $cycleToken,
        ?int $dailyToken
    ): int {
        $modeBonus = in_array(ResponseMode::Default->value, $allowedModes, true) ? 1_000_000_000 : 0;
        $effortBonus = $maxEffort->rank() * 100_000_000;
        $tokenScore = $monthlyToken ?? $cycleToken ?? (($weeklyToken ?? 0) * 4) ?: (($dailyToken ?? 0) * 30);

        return $modeBonus + $effortBonus + $tokenScore;
    }
}
