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
        'last_settled_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
