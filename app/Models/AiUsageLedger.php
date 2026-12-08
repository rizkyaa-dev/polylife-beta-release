<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiUsageLedger extends Model
{
    protected $fillable = [
        'user_id',
        'period_type',
        'period_key',
        'chat_count',
        'prompt_tokens',
        'completion_tokens',
        'total_tokens',
        'window_starts_at',
        'window_ends_at',
        'reset_at',
        'bank_settled_at',
        'bank_source_limit',
        'bank_credit_ceiling',
        'bank_credited_tokens',
    ];

    protected $casts = [
        'chat_count' => 'integer',
        'prompt_tokens' => 'integer',
        'completion_tokens' => 'integer',
        'total_tokens' => 'integer',
        'window_starts_at' => 'datetime',
        'window_ends_at' => 'datetime',
        'reset_at' => 'datetime',
        'bank_settled_at' => 'datetime',
        'bank_source_limit' => 'integer',
        'bank_credit_ceiling' => 'integer',
        'bank_credited_tokens' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
