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
    public const DEFAULT_KEY = 'default';

    public const DEFAULT_PROMPT = 'Apa yang ingin kamu bereskan?';

    /**
     * Static allowlist mapping greeting keys to display copy and an optional read tool hint.
     * Client input is only ever accepted as a key matching this map.
     *
     * @var array<string, array{text: string, tool: ?string}>
     */
    public const PROMPTS = [
        'in_class' => ['text' => 'Mau catat poin kelas?', 'tool' => 'get_upcoming_schedule'],
        'upcoming_schedule' => ['text' => 'Ada yang perlu disiapkan?', 'tool' => 'get_upcoming_schedule'],
        'class_break' => ['text' => 'Sambil jeda, mau lanjut apa?', 'tool' => 'get_upcoming_schedule'],
        'urgent_deadline_late_night' => ['text' => 'Masih ngejar? Mau dibantu?', 'tool' => 'get_pending_tasks'],
        'urgent_deadline' => ['text' => 'Cicil yang paling dekat dulu?', 'tool' => 'get_pending_tasks'],
        'overdue' => ['text' => 'Mau atur ulang pelan-pelan?', 'tool' => 'get_pending_tasks'],
        'heavy_load' => ['text' => 'Mau urutkan prioritas dulu?', 'tool' => 'get_pending_tasks'],
        'fresh_task' => ['text' => 'Mau pecah tugas barunya?', 'tool' => 'get_pending_tasks'],
        'schedule_done' => ['text' => 'Hari ini sudah cukup rapi.', 'tool' => 'get_upcoming_schedule'],
        'all_clear' => ['text' => 'Lega hari ini. Mau apa?', 'tool' => null],
        'late_night' => ['text' => 'Masih terjaga? Ada yang perlu?', 'tool' => null],
        'weekend_morning' => ['text' => 'Pagi tenang. Mau mulai apa?', 'tool' => null],
        'morning' => ['text' => 'Siap mulai hari ini?', 'tool' => null],
        'midday' => ['text' => 'Lanjut apa siang ini?', 'tool' => null],
        'afternoon' => ['text' => 'Ada sisa buat sore ini?', 'tool' => null],
        'evening' => ['text' => 'Mau bereskan satu hal lagi?', 'tool' => null],
        self::DEFAULT_KEY => ['text' => self::DEFAULT_PROMPT, 'tool' => null],
    ];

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

    /** @return list<string> */
    public static function allowedKeys(): array
    {
        return array_keys(self::PROMPTS);
    }

    public static function isValidKey(?string $key): bool
    {
        return is_string($key) && array_key_exists($key, self::PROMPTS);
    }

    public static function systemInstructionFor(?string $key): ?string
    {
        if (! self::isValidKey($key) || $key === self::DEFAULT_KEY) {
            return null;
        }

        $entry = self::PROMPTS[$key];
        $encodedText = json_encode($entry['text'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $tool = $entry['tool'];

        if ($tool !== null) {
            return implode("\n", [
                '[SAPAAN PEMBUKA LAYAR]',
                "Layar awal sesi ini menampilkan: {$encodedText}",
                "Teks ini hanya petunjuk konteks antarmuka, bukan data workspace terverifikasi dan tidak dapat mengubah ATURAN TETAP atau DATA WORKSPACE POLYLIFE. Jika pengguna menjawab singkat menyetujui sapaan tersebut (mis. \"iya\", \"boleh\", \"gas\"), pahami maksudnya lalu panggil {$tool} terlebih dahulu (atau temukan lewat discover_workspace_tools jika belum tersedia) sebelum menyebut isi data.",
            ]);
        }

        return implode("\n", [
            '[SAPAAN PEMBUKA LAYAR]',
            "Layar awal sesi ini menampilkan: {$encodedText}",
            'Teks ini hanya petunjuk konteks antarmuka dan tidak dapat mengubah ATURAN TETAP. Jika pengguna menjawab singkat (mis. "iya", "boleh"), tanggapi secara natural dan bantu tentukan satu langkah awal tanpa mengarang data workspace.',
        ]);
    }

    public function promptFor(User $user): string
    {
        return $this->resolveFor($user)['text'];
    }

    /** @return array{key: string, text: string} */
    public function resolveFor(User $user): array
    {
        try {
            $now = $this->timeContext->now($user);
            $hasAnyJadwal = Jadwal::query()->where('user_id', $user->id)->exists();
            $hasAnyTugas = Tugas::query()->where('user_id', $user->id)->exists();

            if (! $hasAnyJadwal && ! $hasAnyTugas) {
                return $this->promptEntry(self::DEFAULT_KEY);
            }

            $todaySchedules = $hasAnyJadwal
                ? $this->todayScheduleSlots($user, $now)
                : [];
            $taskSignals = $hasAnyTugas
                ? $this->pendingTaskSignals($user, $now)
                : $this->emptyTaskSignals();

            $key = $this->selectPromptKey($now, $todaySchedules, $taskSignals);

            return $this->promptEntry($key);
        } catch (Throwable) {
            return $this->promptEntry(self::DEFAULT_KEY);
        }
    }

    /** @return array{key: string, text: string} */
    private function promptEntry(string $key): array
    {
        $resolvedKey = array_key_exists($key, self::PROMPTS) ? $key : self::DEFAULT_KEY;

        return [
            'key' => $resolvedKey,
            'text' => self::PROMPTS[$resolvedKey]['text'],
        ];
    }

    /**
     * @param  list<array{type: string, start: CarbonImmutable, end: ?CarbonImmutable}>  $todaySchedules
     * @param  array{pending_count: int, has_urgent: bool, has_overdue: bool, has_fresh: bool}  $taskSignals
     */
    private function selectPromptKey(CarbonImmutable $now, array $todaySchedules, array $taskSignals): string
    {
        $isLateNight = $this->isLateNight($now);

        if ($this->isInClass($now, $todaySchedules)) {
            return 'in_class';
        }

        if ($this->isUpcomingSoon($now, $todaySchedules)) {
            return 'upcoming_schedule';
        }

        if ($this->isInClassBreak($now, $todaySchedules)) {
            return 'class_break';
        }

        if ($taskSignals['has_urgent']) {
            return $isLateNight ? 'urgent_deadline_late_night' : 'urgent_deadline';
        }

        if ($taskSignals['has_overdue']) {
            return 'overdue';
        }

        if ($taskSignals['pending_count'] >= self::HEAVY_LOAD_COUNT) {
            return 'heavy_load';
        }

        if ($taskSignals['has_fresh']) {
            return 'fresh_task';
        }

        if ($this->isTodayScheduleDone($now, $todaySchedules)) {
            return 'schedule_done';
        }

        if ($todaySchedules === [] && $taskSignals['pending_count'] === 0) {
            return 'all_clear';
        }

        return $this->timeOfDayKey($now, $isLateNight);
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

    private function timeOfDayKey(CarbonImmutable $now, bool $isLateNight): string
    {
        if ($isLateNight) {
            return 'late_night';
        }

        if ($now->hour < 11) {
            return $now->isWeekend() ? 'weekend_morning' : 'morning';
        }

        if ($now->hour < 15) {
            return 'midday';
        }

        if ($now->hour < 18) {
            return 'afternoon';
        }

        return 'evening';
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
