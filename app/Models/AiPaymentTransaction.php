<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AiPaymentTransaction extends Model
{
    protected $fillable = [
        'order_id',
        'user_id',
        'plan_id',
        'provider',
        'amount_idr',
        'duration_days_snapshot',
        'status',
        'payment_type',
        'snap_token',
        'snap_redirect_url',
        'provider_transaction_id',
        'provider_status_code',
        'fraud_status',
        'paid_at',
        'expires_at',
        'raw_notification',
    ];

    protected $hidden = ['snap_token'];

    protected $casts = [
        'amount_idr' => 'integer',
        'duration_days_snapshot' => 'integer',
        'paid_at' => 'datetime',
        'expires_at' => 'datetime',
        'raw_notification' => 'array',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(AiPlan::class, 'plan_id');
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(UserAiSubscription::class, 'payment_transaction_id');
    }
}
