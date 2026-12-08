<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiResetBank extends Model
{
    protected $fillable = [
        'user_id',
        'balance_tokens',
        'last_settled_at',
    ];

    protected $casts = [
        'balance_tokens' => 'integer',
        'adjustment_debt_tokens' => 'integer',
        'last_settled_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creditRoom(int $capacity): int
    {
        return $capacity > 0
            ? max(0, $capacity - $this->balance_tokens + $this->adjustment_debt_tokens)
            : PHP_INT_MAX;
    }

    /** Apply under the bank row lock. Future deposits cover any already-spent correction. */
    public function applyTokenDelta(int $delta, int $capacity): int
    {
        $delta = min($delta, $this->creditRoom($capacity));
        $net = $this->balance_tokens - $this->adjustment_debt_tokens + $delta;
        $this->balance_tokens = max(0, $net);
        $this->adjustment_debt_tokens = max(0, -$net);

        return $delta;
    }
}
