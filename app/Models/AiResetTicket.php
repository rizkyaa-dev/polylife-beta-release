<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiResetTicket extends Model
{
    protected $fillable = [
        'user_id',
        'window_type',
        'token_cost',
        'status',
        'claimed_at',
        'expires_at',
        'used_at',
        'expired_at',
        'refunded_tokens',
    ];

    protected $casts = [
        'token_cost' => 'integer',
        'claimed_at' => 'datetime',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'expired_at' => 'datetime',
        'refunded_tokens' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
