<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserAiSubscription extends Model
{
    protected $fillable = [
        'user_id',
        'plan_id',
        'status',
        'source',
        'starts_at',
        'ends_at',
        'token_limit_snapshot',
        'daily_chat_limit_snapshot',
        'daily_token_limit_snapshot',
        'five_hour_token_limit_snapshot',
        'weekly_token_limit_snapshot',
        'monthly_token_limit_snapshot',
        'payment_transaction_id',
        'renewed_from_id',
        'granted_by',
        'notes',
        'cancelled_at',
    ];

    protected $casts = [
        'starts_at' => 'datetime',
        'ends_at' => 'datetime',
        'renewed_from_id' => 'integer',
        'cancelled_at' => 'datetime',
        'token_limit_snapshot' => 'integer',
        'daily_chat_limit_snapshot' => 'integer',
        'daily_token_limit_snapshot' => 'integer',
        'five_hour_token_limit_snapshot' => 'integer',
        'weekly_token_limit_snapshot' => 'integer',
        'monthly_token_limit_snapshot' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AiPlan::class, 'plan_id');
    }

    public function paymentTransaction(): BelongsTo
    {
        return $this->belongsTo(AiPaymentTransaction::class, 'payment_transaction_id');
    }

    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    public function isCurrentlyActive(): bool
    {
        return $this->status === 'active'
            && $this->ends_at !== null
            && $this->ends_at->isFuture();
    }
}
