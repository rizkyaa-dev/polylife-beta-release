<?php

namespace App\Services\Ai\Subscription;

use App\Models\User;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiEntitlementException;
use Illuminate\Support\Facades\Log;

final class AiEntitlementGuard
{
    public function __construct(
        private readonly AiEntitlementResolver $resolver,
        private readonly AiUsageLedgerService $ledgerService,
    ) {}

    public function resolveRequestedMode(User $user, ?ResponseMode $explicitMode): ResponseMode
    {
        if (! config('ai_subscription.enforced', true) || ! AiSubscriptionSchema::isReady()) {
            return $explicitMode ?? ResponseMode::Default;
        }

        $entitlement = $this->resolver->resolve($user);

        if ($explicitMode === null) {
            return $entitlement->defaultMode();
        }

        if (! $entitlement->allowsMode($explicitMode)) {
            throw AiEntitlementException::modeNotAllowed($entitlement->planName);
        }

        return $explicitMode;
    }

    public function assertThinkingEffortAllowed(User $user, ThinkingEffort $effort): void
    {
        if (! config('ai_subscription.enforced', true) || ! AiSubscriptionSchema::isReady()) {
            return;
        }

        $entitlement = $this->resolver->resolve($user);
        if (! $entitlement->allowsThinkingEffort($effort)) {
            throw AiEntitlementException::thinkingEffortNotAllowed(
                $entitlement->maxThinkingEffort->label(),
                $entitlement->planName
            );
        }
    }

    public function clampThinkingEffort(User $user, ThinkingEffort $effort): ThinkingEffort
    {
        if (! config('ai_subscription.enforced', true) || ! AiSubscriptionSchema::isReady()) {
            return $effort;
        }

        return $effort->clampTo($this->resolver->resolve($user)->maxThinkingEffort);
    }

    /**
     * Must be called inside beginTurn() DB::transaction() AFTER User::lockForUpdate()
     * and idempotency existingTurn() check.
     *
     * @return array{usage_daily_key: ?string, usage_cycle_key: ?string, usage_window_keys: array<string, string>}
     */
    public function admitTurnInsideTransaction(User $user, ResponseMode $responseMode): array
    {
        if (! AiSubscriptionSchema::isReady()) {
            Log::warning('ai.subscription.schema_pending');

            return [
                'usage_daily_key' => null,
                'usage_cycle_key' => null,
                'usage_window_keys' => [],
            ];
        }

        $entitlement = $this->resolver->resolve($user);

        if (! config('ai_subscription.enforced', true)) {
            return [
                'usage_daily_key' => $entitlement->dailyPeriodKey,
                'usage_cycle_key' => $entitlement->cyclePeriodKey,
                'usage_window_keys' => [],
            ];
        }

        $windowKeys = [];

        if (! $entitlement->bypassLimits) {
            if (! $entitlement->allowsMode($responseMode)) {
                throw AiEntitlementException::modeNotAllowed($entitlement->planName);
            }

            $daily = $this->ledgerService->findOrCreateLocked(
                $user->id,
                'daily',
                $entitlement->dailyPeriodKey
            );

            if ($entitlement->dailyChatLimit !== null && $daily->chat_count >= $entitlement->dailyChatLimit) {
                throw AiEntitlementException::dailyChatLimitExceeded($entitlement->dailyChatLimit);
            }

            if ($entitlement->dailyTokenLimit !== null && $daily->total_tokens >= $entitlement->dailyTokenLimit) {
                throw AiEntitlementException::dailyTokenLimitExceeded();
            }

            if ($entitlement->cycleTokenLimit !== null && $entitlement->cyclePeriodKey !== null) {
                $cycle = $this->ledgerService->findOrCreateLocked(
                    $user->id,
                    'cycle',
                    $entitlement->cyclePeriodKey
                );

                if ($cycle->total_tokens >= $entitlement->cycleTokenLimit) {
                    throw AiEntitlementException::cycleTokenLimitExceeded();
                }
            }

            $hasWeeklyGate = $entitlement->weeklyTokenLimit !== null;
            $bankSource = AiResetBankWindowSettlement::sourceWindow($entitlement->weeklyTokenLimit, $entitlement->monthlyTokenLimit);

            $windowChecks = [
                [AiUsageLedgerService::PERIOD_FIVE_HOUR, $entitlement->fiveHourTokenLimit, fn ($resetsAt) => AiEntitlementException::fiveHourTokenLimitExceeded($resetsAt)],
                [AiUsageLedgerService::PERIOD_WEEKLY, $entitlement->weeklyTokenLimit, fn ($resetsAt) => AiEntitlementException::weeklyTokenLimitExceeded($resetsAt)],
                [AiUsageLedgerService::PERIOD_MONTHLY, $entitlement->monthlyTokenLimit, fn ($resetsAt) => AiEntitlementException::monthlyTokenLimitExceeded($resetsAt)],
            ];

            foreach ($windowChecks as [$periodType, $limit, $makeException]) {
                if ($limit === null) {
                    continue;
                }

                $window = $this->ledgerService->findOrCreateActiveWindowLocked(
                    $user->id,
                    $periodType,
                    $entitlement->windowScopePrefix,
                    $periodType === $bankSource ? $limit : 0
                );

                $shouldEnforce = ! ($periodType === AiUsageLedgerService::PERIOD_MONTHLY && $hasWeeklyGate);

                if ($shouldEnforce && $window->total_tokens >= $limit) {
                    throw $makeException($window->window_ends_at);
                }

                $windowKeys[$periodType] = $window->period_key;
            }
        }

        $this->ledgerService->recordChatStart(
            $user->id,
            $entitlement->dailyPeriodKey,
            $entitlement->cyclePeriodKey,
            $windowKeys
        );

        return [
            'usage_daily_key' => $entitlement->dailyPeriodKey,
            'usage_cycle_key' => $entitlement->cyclePeriodKey,
            'usage_window_keys' => $windowKeys,
        ];
    }
}
