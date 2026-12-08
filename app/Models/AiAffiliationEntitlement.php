<?php

namespace App\Models;

use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiAffiliationEntitlement extends Model
{
    protected $fillable = [
        'affiliation_template_id',
        'plan_id',
        'bypass_limits',
        'custom_daily_chat_limit',
        'custom_daily_token_limit',
        'custom_cycle_token_limit',
        'custom_five_hour_token_limit',
        'custom_weekly_token_limit',
        'custom_monthly_token_limit',
        'allowed_modes_override',
        'max_thinking_effort_override',
        'is_active',
        'starts_at',
        'ends_at',
        'updated_by',
        'notes',
    ];

    protected $casts = [
        'bypass_limits' => 'boolean',
        'custom_daily_chat_limit' => 'integer',
        'custom_daily_token_limit' => 'integer',
        'custom_cycle_token_limit' => 'integer',
        'custom_five_hour_token_limit' => 'integer',
        'custom_weekly_token_limit' => 'integer',
        'custom_monthly_token_limit' => 'integer',
        'allowed_modes_override' => 'array',
        'is_active' => 'boolean',
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
    ];

    public function affiliationTemplate(): BelongsTo
    {
        return $this->belongsTo(AffiliationTemplate::class, 'affiliation_template_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AiPlan::class, 'plan_id');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function isCurrentlyActive(): bool
    {
        if (! $this->is_active) {
            return false;
        }
        if ($this->starts_at !== null && $this->starts_at->isFuture()) {
            return false;
        }
        if ($this->ends_at !== null && $this->ends_at->isPast()) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>|null
     */
    public function normalizedAllowedModesOverride(): ?array
    {
        if (! is_array($this->allowed_modes_override) || $this->allowed_modes_override === []) {
            return null;
        }

        $valid = array_map(fn (ResponseMode $m) => $m->value, ResponseMode::cases());
        $modes = array_values(array_unique(array_intersect(
            array_map(fn ($v) => strtolower(trim((string) $v)), $this->allowed_modes_override),
            $valid
        )));

        return $modes !== [] ? $modes : null;
    }

    public function maxThinkingEffortOverrideEnum(): ?ThinkingEffort
    {
        return $this->max_thinking_effort_override
            ? ThinkingEffort::tryFrom((string) $this->max_thinking_effort_override)
            : null;
    }
}
