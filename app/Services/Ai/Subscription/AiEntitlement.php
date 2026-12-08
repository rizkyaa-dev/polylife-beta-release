<?php

namespace App\Services\Ai\Subscription;

use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use Carbon\CarbonInterface;

final class AiEntitlement
{
    /**
     * @param  list<string>  $allowedModes
     */
    public function __construct(
        public readonly string $planCode,
        public readonly string $planName,
        public readonly string $source,
        public readonly string $sourceLabel,
        public readonly bool $isPaid,
        public readonly bool $bypassLimits,
        public readonly array $allowedModes,
        public readonly ThinkingEffort $maxThinkingEffort,
        public readonly ?int $dailyChatLimit,
        public readonly ?int $dailyTokenLimit,
        public readonly ?int $cycleTokenLimit,
        public readonly string $dailyPeriodKey,
        public readonly ?string $cyclePeriodKey,
        public readonly ?int $fiveHourTokenLimit = null,
        public readonly ?int $weeklyTokenLimit = null,
        public readonly ?int $monthlyTokenLimit = null,
        public readonly string $windowScopePrefix = 'free',
        public readonly float $inputTokenWeight = 0.5,
        public readonly float $outputTokenWeight = 2.0,
        public readonly ?CarbonInterface $startsAt = null,
        public readonly ?CarbonInterface $endsAt = null,
        public readonly ?int $subscriptionId = null,
    ) {}

    public function allowsMode(ResponseMode $mode): bool
    {
        return in_array($mode->value, $this->allowedModes, true);
    }

    public function defaultMode(): ResponseMode
    {
        return $this->allowsMode(ResponseMode::Default)
            ? ResponseMode::Default
            : ResponseMode::Eco;
    }

    public function allowsThinkingEffort(ThinkingEffort $effort): bool
    {
        return ! $effort->exceeds($this->maxThinkingEffort);
    }

    /**
     * @param  array<string, mixed>  $usage
     * @return array<string, mixed>
     */
    public function toApiArray(array $usage, string $upgradeUrl): array
    {
        $dailyChatsUsed = (int) ($usage['daily_chats_used'] ?? 0);
        $dailyTokensUsed = (int) ($usage['daily_tokens_used'] ?? 0);
        $cycleTokensUsed = (int) ($usage['cycle_tokens_used'] ?? 0);
        $fiveHourTokensUsed = (int) ($usage['five_hour_tokens_used'] ?? 0);
        $weeklyTokensUsed = (int) ($usage['weekly_tokens_used'] ?? 0);
        $monthlyTokensUsed = (int) ($usage['monthly_tokens_used'] ?? 0);

        return [
            'plan_code' => $this->planCode,
            'plan_name' => $this->planName,
            'source' => $this->source,
            'source_label' => $this->sourceLabel,
            'is_paid' => $this->isPaid,
            'bypass_limits' => $this->bypassLimits,
            'allowed_modes' => $this->allowedModes,
            'default_mode' => $this->defaultMode()->value,
            'max_thinking_effort' => $this->maxThinkingEffort->value,
            'max_thinking_effort_label' => $this->maxThinkingEffort->label(),
            'daily_chat_limit' => $this->dailyChatLimit,
            'daily_chats_used' => $dailyChatsUsed,
            'daily_chats_remaining' => $this->dailyChatLimit !== null ? max(0, $this->dailyChatLimit - $dailyChatsUsed) : null,
            'daily_token_limit' => $this->dailyTokenLimit,
            'daily_tokens_used' => $dailyTokensUsed,
            'daily_tokens_remaining' => $this->dailyTokenLimit !== null ? max(0, $this->dailyTokenLimit - $dailyTokensUsed) : null,
            'cycle_token_limit' => $this->cycleTokenLimit,
            'cycle_tokens_used' => $cycleTokensUsed,
            'cycle_tokens_remaining' => $this->cycleTokenLimit !== null ? max(0, $this->cycleTokenLimit - $cycleTokensUsed) : null,
            'five_hour_token_limit' => $this->fiveHourTokenLimit,
            'five_hour_tokens_used' => $fiveHourTokensUsed,
            'five_hour_tokens_remaining' => $this->fiveHourTokenLimit !== null ? max(0, $this->fiveHourTokenLimit - $fiveHourTokensUsed) : null,
            'five_hour_resets_at' => $usage['five_hour_resets_at'] ?? null,
            'weekly_token_limit' => $this->weeklyTokenLimit,
            'weekly_tokens_used' => $weeklyTokensUsed,
            'weekly_tokens_remaining' => $this->weeklyTokenLimit !== null ? max(0, $this->weeklyTokenLimit - $weeklyTokensUsed) : null,
            'weekly_resets_at' => $usage['weekly_resets_at'] ?? null,
            'monthly_token_limit' => $this->monthlyTokenLimit,
            'monthly_tokens_used' => $monthlyTokensUsed,
            'monthly_tokens_remaining' => $this->monthlyTokenLimit !== null ? max(0, $this->monthlyTokenLimit - $monthlyTokensUsed) : null,
            'monthly_resets_at' => $usage['monthly_resets_at'] ?? null,
            'input_token_weight' => $this->inputTokenWeight,
            'output_token_weight' => $this->outputTokenWeight,
            'starts_at' => $this->startsAt?->toIso8601String(),
            'ends_at' => $this->endsAt?->toIso8601String(),
            'upgrade_url' => $upgradeUrl,
        ];
    }
}
