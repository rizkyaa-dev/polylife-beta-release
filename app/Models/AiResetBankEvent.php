<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiResetBankEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'event_type',
        'window_type',
        'tokens_delta',
        'ticket_id',
        'meta',
        'created_at',
    ];

    protected $casts = [
        'tokens_delta' => 'integer',
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(AiResetTicket::class, 'ticket_id');
    }
}
