<?php

namespace App\Services\Ai;

use App\Models\Jadwal;
use App\Models\Tugas;
use App\Models\User;
use App\Services\Ai\Tools\GetUpcomingScheduleTool;
use Carbon\CarbonImmutable;
use Throwable;

class AiWelcomeGreetingService
{
    public const DEFAULT_PROMPT = 'Apa yang ingin kamu bereskan?';

    private const MAX_PENDING_TASKS = 50;

    private const UPCOMING_CLASS_WINDOW_MINUTES = 30;

    private const CLASS_BREAK_MAX_MINUTES = 90;

    private const URGENT_DEADLINE_HOURS = 24;

    private const HEAVY_LOAD_COUNT = 4;

    private const FRESH_TASK_HOURS = 24;

    public function __construct(
        private readonly UserTimeContext $timeContext,
        private readonly GetUpcomingScheduleTool $upcomingSchedule,
    ) {}

    public function promptFor(User $user): string
    {
        try {
            $now = $this->timeContext->now($user);
            $hasAnyJadwal = Jadwal::query()->where('user_id', $user->id)->exists();
            $hasAnyTugas = Tugas::query()->where('user_id', $user->id)->exists();

            if (! $hasAnyJadwal && ! $hasAnyTugas) {
                return self::DEFAULT_PROMPT;
            }

            $todaySchedules = $hasAnyJadwal
                ? $this->todayScheduleSlots($user, $now)
                : [];
            $taskSignals = $hasAnyTugas
                ? $this->pendingTaskSignals($user, $now)
                : $this->emptyTaskSignals();

            return $this->selectPrompt($now, $todaySchedules, $taskSignals);
        } catch (Throwable) {
            return self::DEFAULT_PROMPT;
        }
    }

    /**
     * @param  list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>  $todaySchedules
     * @param  array{pending_count: int, has_urgent: bool, has_overdue: bool, has_fresh: bool}  $taskSignals
     */
    private function selectPrompt(CarbonImmutable $now, array $todaySchedules, array $taskSignals): string
    {
        $isLateNight = $this->isLateNight($now);

        if ($this->isInClass($now, $todaySchedules)) {
            return 'Mau catat poin kelas?';
        }

        if ($this->isUpcomingSoon($now, $todaySchedules)) {
            return 'Ada yang perlu disiapkan?';
        }

        if ($this->isInClassBreak($now, $todaySchedules)) {
            return 'Sambil jeda, mau lanjut apa?';
        }

        if ($taskSignals['has_urgent']) {
            return $isLateNight
                ? 'Masih ngejar? Mau dibantu?'
                : 'Cicil yang paling dekat dulu?';
        }

        if ($taskSignals['has_overdue']) {
            return 'Mau atur ulang pelan-pelan?';
        }

        if ($taskSignals['pending_count'] >= self::HEAVY_LOAD_COUNT) {
            return 'Mau urutkan prioritas dulu?';
        }

        if ($taskSignals['has_fresh']) {
            return 'Mau pecah tugas barunya?';
        }

        if ($this->isTodayScheduleDone($now, $todaySchedules)) {
            return 'Hari ini sudah cukup rapi.';
        }

        if ($todaySchedules === [] && $taskSignals['pending_count'] === 0) {
            return 'Lega hari ini. Mau apa?';
        }

        return $this->timeOfDayPrompt($now, $isLateNight);
    }

    /**
     * @return list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>
     */
    private function todayScheduleSlots(User $user, CarbonImmutable $now): array
    {
        $today = $now->toDateString();
        $result = $this->upcomingSchedule->execute($user, [
            'start_date' => $today,
            'end_date' => $today,
        ]);

        $slots = [];
        foreach ($result['schedules'] ?? [] as $occurrence) {
            if (! is_array($occurrence)) {
                continue;
            }

            $start = $this->parseClockOnDate($now, $occurrence['start_time'] ?? null);
            if ($start === null) {
                continue;
            }

            $end = $this->parseClockOnDate($now, $occurrence['end_time'] ?? null);
            if ($end !== null && $end->lte($start)) {
                $end = null;
            }

            $slots[] = [
                'type' => (string) ($occurrence['type'] ?? ''),
                'start' => $start,
                'end' => $end,
            ];
        }

        usort($slots, fn (array $a, array $b): int => $a['start']->getTimestamp() <=> $b['start']->getTimestamp());

        return $slots;
    }

    /**
     * @return array{pending_count: int, has_urgent: bool, has_overdue: bool, has_fresh: bool}
     */
    private function pendingTaskSignals(User $user, CarbonImmutable $now): array
    {
        $tasks = Tugas::query()
            ->where('user_id', $user->id)
            ->where('status_selesai', false)
            ->orderBy('deadline')
            ->limit(self::MAX_PENDING_TASKS)
            ->get(['deadline', 'created_at']);

        if ($tasks->isEmpty()) {
            return $this->emptyTaskSignals();
        }

        $urgentCutoff = $now->addHours(self::URGENT_DEADLINE_HOURS);
        $freshCutoff = CarbonImmutable::now()->subHours(self::FRESH_TASK_HOURS);

        $hasUrgent = false;
        $hasOverdue = false;
        $hasFresh = false;

        foreach ($tasks as $task) {
            $deadline = $this->timeContext->parseWallClock($user, $task->getRawOriginal('deadline') ?? $task->deadline);
            if ($deadline !== null) {
                if ($deadline->lt($now)) {
                    $hasOverdue = true;
                } elseif ($deadline->lte($urgentCutoff)) {
                    $hasUrgent = true;
                }
            }

            if ($task->created_at !== null && CarbonImmutable::instance($task->created_at)->gte($freshCutoff)) {
                $hasFresh = true;
            }
        }

        return [
            'pending_count' => $tasks->count(),
            'has_urgent' => $hasUrgent,
            'has_overdue' => $hasOverdue,
            'has_fresh' => $hasFresh,
        ];
    }

    /**
     * @return array{pending_count: int, has_urgent: bool, has_overdue: bool, has_fresh: bool}
     */
    private function emptyTaskSignals(): array
    {
        return [
            'pending_count' => 0,
            'has_urgent' => false,
            'has_overdue' => false,
            'has_fresh' => false,
        ];
    }

    /**
     * @param  list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>  $slots
     */
    private function isInClass(CarbonImmutable $now, array $slots): bool
    {
        foreach ($slots as $slot) {
            if ($slot['type'] === 'kuliah' && $slot['end'] !== null && $now->gte($slot['start']) && $now->lt($slot['end'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>  $slots
     */
    private function isUpcomingSoon(CarbonImmutable $now, array $slots): bool
    {
        $cutoff = $now->addMinutes(self::UPCOMING_CLASS_WINDOW_MINUTES);

        foreach ($slots as $slot) {
            if ($slot['start']->gt($now) && $slot['start']->lte($cutoff)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>  $slots
     */
    private function isInClassBreak(CarbonImmutable $now, array $slots): bool
    {
        $lastEnded = null;
        $nextStart = null;

        foreach ($slots as $slot) {
            if ($slot['end'] !== null && $slot['end']->lte($now)) {
                if ($lastEnded === null || $slot['end']->gt($lastEnded)) {
                    $lastEnded = $slot['end'];
                }
            }

            if ($slot['start']->gt($now) && ($nextStart === null || $slot['start']->lt($nextStart))) {
                $nextStart = $slot['start'];
            }
        }

        if ($lastEnded === null || $nextStart === null) {
            return false;
        }

        return $lastEnded->diffInMinutes($nextStart) <= self::CLASS_BREAK_MAX_MINUTES;
    }

    /**
     * @param  list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>  $slots
     */
    private function isTodayScheduleDone(CarbonImmutable $now, array $slots): bool
    {
        if ($slots === []) {
            return false;
        }

        foreach ($slots as $slot) {
            $finishesAt = $slot['end'] ?? $slot['start']->addHour();
            if ($finishesAt->gt($now)) {
                return false;
            }
        }

        return true;
    }

    private function isLateNight(CarbonImmutable $now): bool
    {
        $minutes = ($now->hour * 60) + $now->minute;

        return $minutes >= (22 * 60 + 30) || $minutes < (5 * 60);
    }

    private function timeOfDayPrompt(CarbonImmutable $now, bool $isLateNight): string
    {
        if ($isLateNight) {
            return 'Masih terjaga? Ada yang perlu?';
        }

        if ($now->hour < 11) {
            return $now->isWeekend()
                ? 'Pagi tenang. Mau mulai apa?'
                : 'Siap mulai hari ini?';
        }

        if ($now->hour < 15) {
            return 'Lanjut apa siang ini?';
        }

        if ($now->hour < 18) {
            return 'Ada sisa buat sore ini?';
        }

        return 'Mau bereskan satu hal lagi?';
    }

    private function parseClockOnDate(CarbonImmutable $date, mixed $rawTime): ?CarbonImmutable
    {
        if (! is_string($rawTime) || ! preg_match('/^(\d{1,2}):(\d{2})/', trim($rawTime), $matches)) {
            return null;
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];
        if ($hour < 0 || $hour > 23 || $minute < 0 || $minute > 59) {
            return null;
        }

        return $date->setTime($hour, $minute, 0);
    }
}
