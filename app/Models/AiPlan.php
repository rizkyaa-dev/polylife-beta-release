<?php

namespace App\Models;

use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AiPlan extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'price_idr',
        'duration_days',
        'daily_chat_limit',
        'daily_token_limit',
        'cycle_token_limit',
        'five_hour_token_limit',
        'weekly_token_limit',
        'monthly_token_limit',
        'input_token_weight',
        'output_token_weight',
        'allowed_modes',
        'max_thinking_effort',
        'sort_order',
        'is_active',
        'is_public',
    ];

    protected $casts = [
        'price_idr' => 'integer',
        'duration_days' => 'integer',
        'daily_chat_limit' => 'integer',
        'daily_token_limit' => 'integer',
        'cycle_token_limit' => 'integer',
        'five_hour_token_limit' => 'integer',
        'weekly_token_limit' => 'integer',
        'monthly_token_limit' => 'integer',
        'input_token_weight' => 'float',
        'output_token_weight' => 'float',
        'allowed_modes' => 'array',
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'is_public' => 'boolean',
    ];

    public function subscriptions(): HasMany
    {
        return $this->hasMany(UserAiSubscription::class, 'plan_id');
    }

    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(AiPaymentTransaction::class, 'plan_id');
    }

    /**
     * @return list<string>
     */
    public function normalizedAllowedModes(): array
    {
        $valid = array_map(fn (ResponseMode $m) => $m->value, ResponseMode::cases());
        $modes = array_values(array_unique(array_intersect(
            array_map(fn ($v) => strtolower(trim((string) $v)), (array) ($this->allowed_modes ?? ['eco'])),
            $valid
        )));

        return $modes !== [] ? $modes : [ResponseMode::Eco->value];
    }

    public function maxThinkingEffortEnum(): ThinkingEffort
    {
        return ThinkingEffort::tryFrom((string) $this->max_thinking_effort) ?? ThinkingEffort::Low;
    }

    public function rankScore(): int
    {
        $modeBonus = in_array(ResponseMode::Default->value, $this->normalizedAllowedModes(), true) ? 1_000_000_000 : 0;
        $effortBonus = $this->maxThinkingEffortEnum()->rank() * 100_000_000;
        $tokenScore = (int) ($this->monthly_token_limit ?? $this->cycle_token_limit ?? (($this->weekly_token_limit ?? 0) * 4) ?: (($this->daily_token_limit ?? 0) * 30));

        return $modeBonus + $effortBonus + $tokenScore + ((int) $this->price_idr);
    }

    public static function ensureDefaults(): void
    {
        if (static::query()->exists()) {
            return;
        }

        foreach ((array) config('ai_subscription.default_plans', []) as $plan) {
            static::query()->updateOrCreate(
                ['code' => $plan['code']],
                [
                    'name' => $plan['name'],
                    'description' => $plan['description'] ?? null,
                    'price_idr' => (int) $plan['price_idr'],
                    'duration_days' => (int) $plan['duration_days'],
                    'daily_chat_limit' => $plan['daily_chat_limit'] ?? null,
                    'daily_token_limit' => $plan['daily_token_limit'] ?? null,
                    'cycle_token_limit' => $plan['cycle_token_limit'] ?? null,
                    'five_hour_token_limit' => $plan['five_hour_token_limit'] ?? null,
                    'weekly_token_limit' => $plan['weekly_token_limit'] ?? null,
                    'monthly_token_limit' => $plan['monthly_token_limit'] ?? null,
                    'input_token_weight' => $plan['input_token_weight'] ?? 0.5,
                    'output_token_weight' => $plan['output_token_weight'] ?? 2.0,
                    'allowed_modes' => $plan['allowed_modes'],
                    'max_thinking_effort' => $plan['max_thinking_effort'],
                    'sort_order' => (int) ($plan['sort_order'] ?? 0),
                    'is_active' => (bool) ($plan['is_active'] ?? true),
                    'is_public' => (bool) ($plan['is_public'] ?? true),
                ]
            );
        }
    }
}
