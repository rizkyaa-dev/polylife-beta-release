<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiUsageLedger;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

final class AiUsageLedgerService
{
    public const PERIOD_FIVE_HOUR = 'five_hour';

    public const PERIOD_WEEKLY = 'weekly';

    public const PERIOD_MONTHLY = 'monthly';

    public function findOrCreateLocked(int $userId, string $periodType, string $periodKey): AiUsageLedger
    {
        $existing = AiUsageLedger::query()
            ->where('user_id', $userId)
            ->where('period_type', $periodType)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        try {
            return AiUsageLedger::query()->create([
                'user_id' => $userId,
                'period_type' => $periodType,
                'period_key' => $periodKey,
                'chat_count' => 0,
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
            ]);
        } catch (QueryException) {
            return AiUsageLedger::query()
                ->where('user_id', $userId)
                ->where('period_type', $periodType)
                ->where('period_key', $periodKey)
                ->lockForUpdate()
                ->firstOrFail();
        }
    }

    public function findActiveWindow(int $userId, string $periodType, string $scopePrefix, bool $lock = false): ?AiUsageLedger
    {
        $query = AiUsageLedger::query()
            ->where('user_id', $userId)
            ->where('period_type', $periodType)
            ->where('period_key', 'like', $scopePrefix.':%')
            ->where('window_ends_at', '>', now())
            ->orderByDesc('window_ends_at');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function findOrCreateActiveWindowLocked(int $userId, string $periodType, string $scopePrefix, ?int $bankSourceLimit = null): AiUsageLedger
    {
        $existing = $this->findActiveWindow($userId, $periodType, $scopePrefix, lock: true);
        if ($existing !== null) {
            return $existing;
        }

        $now = Carbon::now();
        $endsAt = $this->windowEndFrom($now, $periodType);
        $periodKey = $scopePrefix.':'.$now->copy()->utc()->format('YmdHis');

        $attributes = [
            'user_id' => $userId,
            'period_type' => $periodType,
            'chat_count' => 0,
            'prompt_tokens' => 0,
            'completion_tokens' => 0,
            'total_tokens' => 0,
            'window_starts_at' => $now,
            'window_ends_at' => $endsAt,
        ];
        if (Schema::hasColumn('ai_usage_ledgers', 'bank_source_limit')) {
            $attributes['bank_source_limit'] = $bankSourceLimit;
        }

        try {
            return AiUsageLedger::query()->create($attributes + ['period_key' => $periodKey]);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->findOrCreateLocked($userId, $periodType, $periodKey);
            if ($existing->window_ends_at !== null && $existing->window_ends_at->isFuture()) {
                return $existing;
            }

            $retryKey = substr(
                $scopePrefix.':'.$now->copy()->utc()->format('YmdHis').':'.bin2hex(random_bytes(3)),
                0,
                64
            );

            return AiUsageLedger::query()->create($attributes + ['period_key' => $retryKey]);
        }
    }

    public function recordChatStart(int $userId, string $dailyKey, ?string $cycleKey, ?array $windowKeys = null): void
    {
        $daily = $this->findOrCreateLocked($userId, 'daily', $dailyKey);
        $daily->increment('chat_count');

        if ($cycleKey !== null && $cycleKey !== '') {
            $cycle = $this->findOrCreateLocked($userId, 'cycle', $cycleKey);
            $cycle->increment('chat_count');
        }

        foreach ((array) $windowKeys as $periodType => $periodKey) {
            if (is_string($periodType) && is_string($periodKey) && $periodKey !== '') {
                $window = $this->findOrCreateLocked($userId, $periodType, $periodKey);
                $window->increment('chat_count');
            }
        }
    }

    public function refundChatStart(int $userId, ?string $dailyKey, ?string $cycleKey, ?array $windowKeys = null): void
    {
        if ($dailyKey !== null && $dailyKey !== '') {
            $this->decrementChatCount($userId, 'daily', $dailyKey);
        }

        if ($cycleKey !== null && $cycleKey !== '') {
            $this->decrementChatCount($userId, 'cycle', $cycleKey);
        }

        foreach ((array) $windowKeys as $periodType => $periodKey) {
            if (is_string($periodType) && is_string($periodKey) && $periodKey !== '') {
                $this->decrementChatCount($userId, $periodType, $periodKey);
            }
        }
    }

    public static function calculateWeightedTokens(
        int $promptTokens,
        int $completionTokens,
        int $rawTotalTokens,
        float $inputWeight = 0.5,
        float $outputWeight = 2.0
    ): int {
        $in = max(0, $promptTokens);
        $out = max(0, $completionTokens);

        if ($in > 0 || $out > 0) {
            $weighted = (int) round(($in * max(0.0, $inputWeight)) + ($out * max(0.0, $outputWeight)));
            if ($weighted === 0 && (($in > 0 && $inputWeight > 0) || ($out > 0 && $outputWeight > 0))) {
                return 1;
            }

            return $weighted;
        }

        return max(0, $rawTotalTokens);
    }

    /**
     * @param  array<string, string>|null  $windowKeys
     */
    public function recordTokenUsage(
        int $userId,
        ?string $dailyKey,
        ?string $cycleKey,
        int $promptTokens,
        int $completionTokens,
        int $totalTokens,
        ?array $windowKeys = null,
        float $inputWeight = 0.5,
        float $outputWeight = 2.0
    ): void {
        $effectiveTotal = self::calculateWeightedTokens(
            $promptTokens,
            $completionTokens,
            $totalTokens,
            $inputWeight,
            $outputWeight
        );
        if ($effectiveTotal <= 0 && $promptTokens <= 0 && $completionTokens <= 0) {
            return;
        }

        if ($dailyKey !== null && $dailyKey !== '') {
            $this->addTokens($userId, 'daily', $dailyKey, $promptTokens, $completionTokens, $effectiveTotal);
        }

        if ($cycleKey !== null && $cycleKey !== '') {
            $this->addTokens($userId, 'cycle', $cycleKey, $promptTokens, $completionTokens, $effectiveTotal);
        }

        foreach ((array) $windowKeys as $periodType => $periodKey) {
            if (is_string($periodType) && is_string($periodKey) && $periodKey !== '') {
                $this->addTokens($userId, $periodType, $periodKey, $promptTokens, $completionTokens, $effectiveTotal);
            }
        }
    }

    /**
     * @return array{
     *     daily_chats_used: int,
     *     daily_tokens_used: int,
     *     cycle_tokens_used: int,
     *     five_hour_tokens_used: int,
     *     five_hour_resets_at: ?string,
     *     weekly_tokens_used: int,
     *     weekly_resets_at: ?string,
     *     monthly_tokens_used: int,
     *     monthly_resets_at: ?string
     * }
     */
    public function usageSnapshot(int $userId, string $dailyKey, ?string $cycleKey, string $scopePrefix = 'free'): array
    {
        if (! AiSubscriptionSchema::isReady()) {
            return [
                'daily_chats_used' => 0,
                'daily_tokens_used' => 0,
                'cycle_tokens_used' => 0,
                'five_hour_tokens_used' => 0,
                'five_hour_resets_at' => null,
                'weekly_tokens_used' => 0,
                'weekly_resets_at' => null,
                'monthly_tokens_used' => 0,
                'monthly_resets_at' => null,
            ];
        }

        $daily = AiUsageLedger::query()
            ->where('user_id', $userId)
            ->where('period_type', 'daily')
            ->where('period_key', $dailyKey)
            ->first();

        $cycle = ($cycleKey !== null && $cycleKey !== '')
            ? AiUsageLedger::query()
                ->where('user_id', $userId)
                ->where('period_type', 'cycle')
                ->where('period_key', $cycleKey)
                ->first()
            : null;

        $fiveHour = $this->findActiveWindow($userId, self::PERIOD_FIVE_HOUR, $scopePrefix);
        $weekly = $this->findActiveWindow($userId, self::PERIOD_WEEKLY, $scopePrefix);
        $monthly = $this->findActiveWindow($userId, self::PERIOD_MONTHLY, $scopePrefix);

        return [
            'daily_chats_used' => (int) ($daily?->chat_count ?? 0),
            'daily_tokens_used' => (int) ($daily?->total_tokens ?? 0),
            'cycle_tokens_used' => (int) ($cycle?->total_tokens ?? 0),
            'five_hour_tokens_used' => (int) ($fiveHour?->total_tokens ?? 0),
            'five_hour_resets_at' => $fiveHour?->window_ends_at?->toIso8601String(),
            'weekly_tokens_used' => (int) ($weekly?->total_tokens ?? 0),
            'weekly_resets_at' => $weekly?->window_ends_at?->toIso8601String(),
            'monthly_tokens_used' => (int) ($monthly?->total_tokens ?? 0),
            'monthly_resets_at' => $monthly?->window_ends_at?->toIso8601String(),
        ];
    }

    private function addTokens(
        int $userId,
        string $periodType,
        string $periodKey,
        int $promptTokens,
        int $completionTokens,
        int $effectiveTotal
    ): void {
        $ledger = $this->findOrCreateLocked($userId, $periodType, $periodKey);
        if ($effectiveTotal > 0) {
            AiResetBankWindowSettlement::reopenAfterUsage($ledger);
        }
        $ledger->update([
            'prompt_tokens' => $ledger->prompt_tokens + max(0, $promptTokens),
            'completion_tokens' => $ledger->completion_tokens + max(0, $completionTokens),
            'total_tokens' => $ledger->total_tokens + max(0, $effectiveTotal),
        ]);
    }

    private function decrementChatCount(int $userId, string $periodType, string $periodKey): void
    {
        $ledger = AiUsageLedger::query()
            ->where('user_id', $userId)
            ->where('period_type', $periodType)
            ->where('period_key', $periodKey)
            ->lockForUpdate()
            ->first();

        if ($ledger !== null && $ledger->chat_count > 0) {
            $ledger->decrement('chat_count');
        }
    }

    /**
     * Expire active quota windows for the given users so their remaining quota returns to 100%
     * while preserving historical ledger rows for audit.
     *
     * @param  array<int, int|string>  $userIds
     * @param  array<int, string>  $periodTypes
     */
    public function resetActiveWindowsForUsers(
        array $userIds,
        array $periodTypes = [self::PERIOD_FIVE_HOUR, self::PERIOD_WEEKLY, self::PERIOD_MONTHLY]
    ): int {
        if (! AiSubscriptionSchema::isReady()) {
            return 0;
        }

        $normalizedIds = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            static fn (int $id): bool => $id > 0
        )));

        $normalizedTypes = array_values(array_intersect(
            $periodTypes,
            [self::PERIOD_FIVE_HOUR, self::PERIOD_WEEKLY, self::PERIOD_MONTHLY]
        ));

        if ($normalizedIds === [] || $normalizedTypes === []) {
            return 0;
        }

        $now = Carbon::now();
        $expiredAt = $now->copy()->subSecond();
        $affected = 0;
        $updatePayload = [
            'window_ends_at' => $expiredAt,
            'updated_at' => $now,
        ];
        if (Schema::hasColumn('ai_usage_ledgers', 'reset_at')) {
            $updatePayload['reset_at'] = $now;
        }
        if (Schema::hasColumn('ai_usage_ledgers', 'bank_settled_at')) {
            $updatePayload['bank_settled_at'] = $now;
        }

        foreach (array_chunk($normalizedIds, 500) as $chunk) {
            $affected += AiUsageLedger::query()
                ->whereIn('user_id', $chunk)
                ->whereIn('period_type', $normalizedTypes)
                ->where('window_ends_at', '>', $now)
                ->update($updatePayload);
        }

        return $affected;
    }

    private function windowEndFrom(CarbonInterface $start, string $periodType): CarbonInterface
    {
        return match ($periodType) {
            self::PERIOD_FIVE_HOUR => $start->copy()->addHours(5),
            self::PERIOD_WEEKLY => $start->copy()->addDays(7),
            self::PERIOD_MONTHLY => $start->copy()->addDays(30),
            default => $start->copy()->addDays(30),
        };
    }
}
