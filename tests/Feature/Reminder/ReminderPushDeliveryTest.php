<?php

use App\Models\PushSubscription;
use App\Models\Reminder;
use App\Models\ReminderPushLog;
use App\Models\Todolist;
use App\Models\User;
use Illuminate\Support\Carbon;
use Tests\Support\RecordingReminderWebPush;

beforeEach(function () {
    $this->tick = Carbon::create(2026, 5, 10, 7, 0, 0, 'UTC');
    config(['app.dashboard_timezone' => 'Asia/Jakarta']);
    $user = User::factory()->create();
    $todo = Todolist::query()->create(['user_id' => $user->id, 'nama_item' => 'Study', 'status' => false]);
    $this->reminder = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-05-10 14:00:00',
        'aktif' => true,
    ]);
    $this->subscription = PushSubscription::query()->create([
        'user_id' => $user->id,
        'endpoint' => 'https://push.example.com/first',
        'p256dh' => 'synthetic',
        'auth_token' => 'synthetic',
        'content_encoding' => 'aes128gcm',
    ]);
    $this->transport = new RecordingReminderWebPush;
    $this->sender = $this->transport->service();
});

test('new reminders send only the current milestone with accurate remaining time', function () {
    $this->reminder->update(['waktu_reminder' => '2026-05-10 14:02:00']);
    expect($this->sender->sendDueReminderPushes($this->tick))->toBe(1)
        ->and($this->transport->captured[0]['data']['milestone'])->toBe(300)
        ->and($this->transport->captured[0]['body'])->toBe('Tinggal 2 menit lagi.')
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinute()))->toBe(1)
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinutes(2)))->toBe(1)
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinutes(3)))->toBe(0);
});

test('rescheduling reopens the due milestone exactly once without relying on a timestamp change', function () {
    $this->sender->sendDueReminderPushes($this->tick);
    $this->reminder->update(['waktu_reminder' => '2026-05-10 14:10:00']);
    $next = $this->tick->copy()->addMinutes(10);
    expect($this->sender->sendDueReminderPushes($next))->toBe(1)
        ->and($this->sender->sendDueReminderPushes($next))->toBe(0)
        ->and($this->transport->captured[1]['data']['deadline'])->toBe('2026-05-10T14:10:00+07:00');
});

test('unconfirmed deliveries create no receipt and the next scheduler tick can deliver', function ($failure) {
    $this->transport->responses = [$failure === 'throw' ? new RuntimeException('synthetic') : 503];
    $count = $this->sender->sendDueReminderPushes($this->tick);
    expect(ReminderPushLog::query()->count())->toBe(0)
        ->and($count)->toBe(0)
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinute()))->toBe(1)
        ->and(ReminderPushLog::query()->count())->toBe(1);
})->with(['throw', 'error']);

test('partial delivery retries only unconfirmed devices', function () {
    $this->subscription->replicate()->fill(['endpoint' => 'https://push.example.com/second'])->save();
    $this->transport->responses = [201, 503];
    expect($this->sender->sendDueReminderPushes($this->tick))->toBe(1)
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinute()))->toBe(1)
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinutes(2)))->toBe(0)
        ->and($this->transport->captured)->toHaveCount(3);
});

test('the normal countdown still delivers each threshold once including expiry', function () {
    foreach ([86400, 3600, 300, 60, 0] as $seconds) {
        $when = $this->tick->copy()->subSeconds($seconds);
        expect($this->sender->sendDueReminderPushes($when))->toBe(1)
            ->and($this->sender->sendDueReminderPushes($when))->toBe(0);
    }
    expect(collect($this->transport->captured)->pluck('data.milestone')->all())->toBe([86400, 3600, 300, 60, 0]);
});

test('a report received before a flush exception stays confirmed even on a shared endpoint', function () {
    $second = $this->reminder->replicate(['sync_uuid']);
    $second->save();
    $this->transport->responses = [201, new RuntimeException('synthetic')];
    expect($this->sender->sendDueReminderPushes($this->tick))->toBe(1)
        ->and($this->sender->sendDueReminderPushes($this->tick->copy()->addMinute()))->toBe(1)
        ->and($this->transport->captured[2]['data']['reminder_id'])->toBe($second->id);
});

test('expired subscriptions are removed without successful receipts', function () {
    $this->transport->responses = [410];
    expect($this->sender->sendDueReminderPushes($this->tick))->toBe(0)
        ->and(PushSubscription::query()->count())->toBe(0)
        ->and(ReminderPushLog::query()->count())->toBe(0);
});

test('a legacy receipt prevents repeat delivery until the reminder is changed', function () {
    ReminderPushLog::query()->create([
        'reminder_id' => $this->reminder->id,
        'user_id' => $this->reminder->user_id,
        'milestone_seconds' => 0,
        'sent_at' => $this->reminder->updated_at,
    ]);
    expect($this->sender->sendDueReminderPushes($this->tick))->toBe(0);
    $this->reminder->forceFill([
        'updated_at' => $this->reminder->updated_at->addMinute(),
        'waktu_reminder' => '2026-05-10 14:02:00',
    ])->save();
    expect($this->sender->sendDueReminderPushes($this->tick->copy()->addMinutes(2)))->toBe(1);
});
