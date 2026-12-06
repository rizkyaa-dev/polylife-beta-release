<?php

namespace App\Services;

use App\Models\PushSubscription;
use App\Models\Reminder;
use App\Models\ReminderPushLog;
use App\Support\Security\PushEndpointValidator;
use App\Support\Time\WorkspaceClock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription as WebPushSubscription;
use Minishlink\WebPush\WebPush;

class ReminderPushService
{
    /**
    * Seconds before due time when push should fire.
    */
    private const MILESTONES = [86400, 3600, 300, 60, 0];

    public function sendDueReminderPushes(?Carbon $now = null): int
    {
        if (! $this->canSend()) {
            return 0;
        }

        $referenceNow = $now ? $now->copy() : Carbon::now();
        $clock = app(WorkspaceClock::class);
        $webPush = $this->buildWebPush();

        $totalSent = 0;

        $this->dueRemindersQuery($referenceNow)->chunkById(100, function (Collection $reminders) use ($referenceNow, $clock, $webPush, &$totalSent): void {
            $reminderIds = $reminders->pluck('id')->all();
            $sentLogs = [];
            if ($reminderIds !== []) {
                $existingLogs = ReminderPushLog::query()
                    ->whereIn('reminder_id', $reminderIds)
                    ->get(['reminder_id', 'user_id', 'milestone_seconds']);
                foreach ($existingLogs as $log) {
                    $sentLogs[$log->reminder_id.':'.$log->user_id.':'.$log->milestone_seconds] = true;
                }
            }

            $pendingLogRows = [];
            $chunkQueued = 0;

            foreach ($reminders as $reminder) {
                $deadline = $clock->parseWallClockFromRaw(
                    $reminder->getRawOriginal('waktu_reminder') ?? $reminder->waktu_reminder,
                    $reminder->user
                );
                if (! $deadline) {
                    continue;
                }

                $nowForUser = $referenceNow->copy()->setTimezone($deadline->getTimezone());
                $secondsLeft = $nowForUser->diffInSeconds($deadline, false);
                if ($secondsLeft < -86400 || $secondsLeft > 86400) {
                    continue;
                }

                foreach (self::MILESTONES as $milestone) {
                    if ($secondsLeft > $milestone) {
                        continue;
                    }

                    $logKey = $reminder->id.':'.$reminder->user_id.':'.$milestone;
                    if (isset($sentLogs[$logKey])) {
                        continue;
                    }

                    $sentForReminder = $this->queueReminderNotifications($reminder, $milestone, $webPush, $deadline);

                    if ($sentForReminder > 0) {
                        $sentLogs[$logKey] = true;
                        $pendingLogRows[] = [
                            'reminder_id' => $reminder->id,
                            'user_id' => $reminder->user_id,
                            'milestone_seconds' => $milestone,
                            'sent_at' => $referenceNow->copy()->utc(),
                        ];
                        $chunkQueued += $sentForReminder;
                    }
                }
            }

            if ($chunkQueued === 0) {
                return;
            }

            $expiredEndpoints = [];
            try {
                foreach ($webPush->flush() as $report) {
                    if ($report->isSubscriptionExpired()) {
                        $expiredEndpoints[] = (string) $report->getEndpoint();
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('reminder.push.flush_failed', ['error' => $e->getMessage()]);
            }

            if ($expiredEndpoints !== []) {
                PushSubscription::query()->whereIn('endpoint', array_values(array_unique($expiredEndpoints)))->delete();
            }

            if ($pendingLogRows !== []) {
                ReminderPushLog::query()->insertOrIgnore($pendingLogRows);
            }

            $totalSent += $chunkQueued;
        });

        return $totalSent;
    }

    protected function canSend(): bool
    {
        $hasKeys = config('services.webpush.public_key') && config('services.webpush.private_key');

        return $hasKeys && class_exists(WebPush::class);
    }

    protected function buildWebPush(): WebPush
    {
        $options = [
            'VAPID' => [
                'subject' => config('services.webpush.subject') ?: config('app.url'),
                'publicKey' => config('services.webpush.public_key'),
                'privateKey' => config('services.webpush.private_key'),
            ],
        ];

        return app(PushEndpointValidator::class)->createWebPush($options);
    }

    protected function dueRemindersQuery(Carbon $now)
    {
        $nowUtc = $now->copy()->utc();

        return Reminder::with(['user.profile', 'user.pushSubscriptions', 'todolist', 'tugas', 'jadwal', 'kegiatan'])
            ->where('aktif', true)
            ->whereBetween('waktu_reminder', [
                $nowUtc->copy()->subHours(40)->format('Y-m-d H:i:s'),
                $nowUtc->copy()->addHours(40)->format('Y-m-d H:i:s'),
            ]);
    }

    protected function dueReminders(Carbon $now): Collection
    {
        return $this->dueRemindersQuery($now)->get();
    }

    protected function resolveTitle(Reminder $reminder): string
    {
        return optional($reminder->todolist)->nama_item
            ?? optional($reminder->tugas)->nama_tugas
            ?? optional($reminder->kegiatan)->nama_kegiatan
            ?? optional($reminder->jadwal)->catatan_tambahan
            ?? 'Reminder';
    }

    protected function queueReminderNotifications(Reminder $reminder, int $milestoneSeconds, WebPush $webPush, ?Carbon $deadline = null): int
    {
        $user = $reminder->user;
        if (! $user) {
            return 0;
        }

        $subscriptions = $user->pushSubscriptions;
        if ($subscriptions->isEmpty()) {
            return 0;
        }

        $title = $this->resolveTitle($reminder);
        $resolvedDeadline = $deadline ?? app(WorkspaceClock::class)->parseWallClockFromRaw(
            $reminder->getRawOriginal('waktu_reminder') ?? $reminder->waktu_reminder,
            $user
        );
        $deadlineIso = $resolvedDeadline?->toIso8601String() ?? '';
        $url = route('workspace.home');
        $tag = sprintf('reminder-%s-%s', $reminder->id, $milestoneSeconds);

        $body = match (true) {
            $milestoneSeconds <= 0 => 'Waktu habis. Segera selesaikan atau jadwalkan ulang.',
            $milestoneSeconds <= 60 => 'Tinggal 1 menit lagi.',
            $milestoneSeconds <= 300 => 'Tinggal 5 menit lagi.',
            $milestoneSeconds <= 3600 => 'Tinggal 1 jam lagi.',
            default => 'Reminder akan segera jatuh tempo.',
        };

        $payload = json_encode([
            'title' => $title,
            'body' => $body,
            'url' => $url,
            'tag' => $tag,
            'data' => [
                'url' => $url,
                'deadline' => $deadlineIso,
                'reminder_id' => $reminder->id,
                'milestone' => $milestoneSeconds,
            ],
        ]);

        $queued = 0;
        $endpointValidator = app(PushEndpointValidator::class);

        /** @var PushSubscription $subscription */
        foreach ($subscriptions as $subscription) {
            if (! $endpointValidator->isSafeForDelivery((string) $subscription->endpoint)) {
                Log::warning('reminder.push.blocked_unsafe_endpoint', [
                    'subscription_id' => $subscription->id,
                ]);

                continue;
            }

            try {
                $webPush->queueNotification(
                    WebPushSubscription::create([
                        'endpoint' => $subscription->endpoint,
                        'publicKey' => $subscription->p256dh,
                        'authToken' => $subscription->auth_token,
                        'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
                    ]),
                    $payload
                );
                $queued++;
            } catch (\Throwable $e) {
                Log::warning('reminder.push.queue_failed', [
                    'subscription_id' => $subscription->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $queued;
    }

    protected function alreadySent(int $reminderId, int $userId, int $milestoneSeconds): bool
    {
        return ReminderPushLog::where([
            'reminder_id' => $reminderId,
            'user_id' => $userId,
            'milestone_seconds' => $milestoneSeconds,
        ])->exists();
    }

    protected function markSent(int $reminderId, int $userId, int $milestoneSeconds, Carbon $timestamp): void
    {
        ReminderPushLog::create([
            'reminder_id' => $reminderId,
            'user_id' => $userId,
            'milestone_seconds' => $milestoneSeconds,
            'sent_at' => $timestamp,
        ]);
    }

    protected function dropExpiredSubscription(string $endpoint): void
    {
        PushSubscription::where('endpoint', $endpoint)->delete();
    }
}
