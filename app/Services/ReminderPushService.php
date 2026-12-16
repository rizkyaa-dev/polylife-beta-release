<?php

namespace App\Services;

use App\Models\Reminder;
use App\Models\ReminderPushLog;
use App\Services\Reminder\ReminderPushBatch;
use App\Support\Security\PushEndpointValidator;
use App\Support\Time\WorkspaceClock;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Minishlink\WebPush\WebPush;

class ReminderPushService
{
    private const MILESTONES = [0, 60, 300, 3600, 86400];

    public function sendDueReminderPushes(?Carbon $now = null): int
    {
        if (! $this->canSend()) {
            return 0;
        }

        $now = $now?->copy() ?? Carbon::now();
        $totalSent = 0;
        $this->dueRemindersQuery($now)->chunkById(100, function (Collection $reminders) use ($now, &$totalSent): void {
            $totalSent += $this->sendChunk($reminders, $now);
        });

        return $totalSent;
    }

    private function sendChunk(Collection $reminders, Carbon $now): int
    {
        $clock = app(WorkspaceClock::class);
        $batch = new ReminderPushBatch($this->buildWebPush(), app(PushEndpointValidator::class));
        $logs = ReminderPushLog::query()
            ->whereIn('reminder_id', $reminders->modelKeys())
            ->get()
            ->keyBy(fn (ReminderPushLog $log) => $log->reminder_id.':'.$log->user_id.':'.$log->milestone_seconds);
        $receipts = [];

        foreach ($reminders as $reminder) {
            $subscriptions = $reminder->user?->pushSubscriptions;
            if (! $subscriptions || $subscriptions->isEmpty()) {
                continue;
            }

            $deadline = $clock->parseWallClockFromRaw($reminder->getRawOriginal('waktu_reminder'), $reminder->user);
            if (! $deadline) {
                continue;
            }

            $secondsLeft = $deadline->getTimestamp() - $now->getTimestamp();
            $milestone = $this->currentMilestone($secondsLeft);
            if ($milestone === null) {
                continue;
            }

            $log = $logs->get($reminder->id.':'.$reminder->user_id.':'.$milestone);
            // Legacy receipts covered the whole user and did not retain the deadline.
            if ($log && $log->deadline_epoch === null && $reminder->updated_at?->lte($log->sent_at)) {
                continue;
            }
            $delivered = $log?->deadline_epoch === $deadline->getTimestamp() ? $log->delivered_subscription_ids : [];
            $remaining = $subscriptions->except($delivered);
            if ($remaining->isEmpty()) {
                continue;
            }

            $receipts[$reminder->id] = [
                'reminder_id' => $reminder->id,
                'user_id' => $reminder->user_id,
                'milestone_seconds' => $milestone,
                'deadline_epoch' => $deadline->getTimestamp(),
                'delivered_subscription_ids' => $delivered,
                'sent_at' => $now->copy()->utc(),
            ];
            $payload = $this->payload($reminder, $deadline, $milestone, $secondsLeft);
            foreach ($remaining as $subscription) {
                $batch->queue($reminder->id, $subscription, $payload);
            }
        }

        $rows = [];
        $total = 0;
        foreach ($batch->flush() as $reminderId => $confirmed) {
            $row = $receipts[$reminderId];
            $row['delivered_subscription_ids'] = json_encode(
                array_merge($row['delivered_subscription_ids'], $confirmed),
                JSON_THROW_ON_ERROR
            );
            $rows[] = $row;
            $total += count($confirmed);
        }
        if ($rows !== []) {
            ReminderPushLog::query()->upsert(
                $rows,
                ['reminder_id', 'user_id', 'milestone_seconds'],
                ['deadline_epoch', 'delivered_subscription_ids', 'sent_at']
            );
        }

        return $total;
    }

    private function currentMilestone(int $secondsLeft): ?int
    {
        if ($secondsLeft >= -86400) {
            foreach (self::MILESTONES as $milestone) {
                if ($secondsLeft <= $milestone) {
                    return $milestone;
                }
            }
        }

        return null;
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
            ->whereHas('user', fn ($query) => $query->where('account_status', 'active')->whereNull('banned_at'))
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

    private function payload(Reminder $reminder, Carbon $deadline, int $milestone, int $secondsLeft): string
    {
        $url = route('workspace.home');
        $body = match (true) {
            $secondsLeft <= 0 => 'Waktu habis. Segera selesaikan atau jadwalkan ulang.',
            $secondsLeft < 60 => 'Tinggal kurang dari 1 menit lagi.',
            $secondsLeft === 3600 => 'Tinggal 1 jam lagi.',
            $secondsLeft < 3600 => sprintf('Tinggal %d menit lagi.', (int) ceil($secondsLeft / 60)),
            default => 'Reminder akan segera jatuh tempo.',
        };

        return json_encode([
            'title' => $this->resolveTitle($reminder),
            'body' => $body,
            'url' => $url,
            'tag' => sprintf('reminder-%s-%s', $reminder->id, $milestone),
            'data' => [
                'url' => $url,
                'deadline' => $deadline->toIso8601String(),
                'reminder_id' => $reminder->id,
                'milestone' => $milestone,
            ],
        ], JSON_THROW_ON_ERROR);
    }
}
