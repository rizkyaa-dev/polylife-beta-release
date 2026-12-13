<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ReminderPushLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'reminder_id',
        'user_id',
        'milestone_seconds',
        'deadline_epoch',
        'delivered_subscription_ids',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'deadline_epoch' => 'integer',
        'delivered_subscription_ids' => 'array',
    ];

    public function reminder()
    {
        return $this->belongsTo(Reminder::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
