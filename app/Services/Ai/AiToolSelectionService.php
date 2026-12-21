<?php

namespace App\Services\Ai;

use App\Services\Ai\DTOs\LlmMessage;
use Illuminate\Support\Str;

final class AiToolSelectionService
{
    /** @var array<string, list<string>> */
    private const DOMAIN_TOOLS = [
        'schedule' => [
            'get_upcoming_schedule', 'search_schedules', 'create_jadwal', 'update_jadwal', 'duplicate_schedule',
            'create_kegiatan', 'update_kegiatan', 'check_schedule_conflicts', 'find_free_time_slots', 'preview_schedule_change',
        ],
        'tasks' => [
            'get_pending_tasks', 'search_tasks', 'create_tugas', 'update_tugas', 'manage_tugas',
            'create_todolist', 'manage_todolist', 'suggest_task_breakdown', 'suggest_study_plan',
        ],
        'finance' => [
            'get_financial_summary', 'search_financial_transactions', 'create_keuangan', 'update_keuangan',
            'set_finance_budget', 'suggest_budget', 'suggest_financial_anomalies',
        ],
        'notes' => ['search_catatan', 'create_catatan', 'update_catatan', 'archive_note', 'restore_note'],
        'courses' => [
            'get_courses', 'search_courses', 'get_course_overview', 'compare_course_workload',
            'create_course', 'update_course', 'copy_course_to_semester',
        ],
        'academic' => ['get_academic_summary', 'get_grade_scale', 'record_academic_result'],
        'announcements' => ['get_announcements', 'mark_announcement_read'],
        'reminders' => ['get_reminders', 'create_reminder', 'update_reminder', 'snooze_reminder'],
        'overview' => ['get_workspace_overview', 'export_workspace_summary', 'prepare_weekly_review', 'detect_duplicate_records'],
    ];

    /** @var array<string, list<string>> */
    private const KEYWORDS = [
        'schedule' => ['jadwal', 'agenda', 'kegiatan', 'slot', 'bentrok', 'waktu kosong', 'free time', 'besok', 'lusa'],
        'tasks' => ['tugas', 'todo', 'to-do', 'deadline', 'pekerjaan', 'prioritas', 'rencana belajar', 'jadwal belajar'],
        'finance' => ['keuangan', 'uang', 'transaksi', 'pengeluaran', 'pemasukan', 'anggaran', 'budget', 'rupiah'],
        'notes' => ['catatan', 'note', 'ringkasan materi'],
        'courses' => ['mata kuliah', 'matkul', 'course', 'dosen', 'sks', 'kelas kuliah'],
        'academic' => ['ipk', 'ips', 'nilai kuliah', 'nilai akhir', 'nilai akademik', 'skala nilai', 'transkrip', 'akademik', 'semester'],
        'announcements' => ['pengumuman', 'announcement', 'kampus terbaru'],
        'reminders' => ['reminder', 'pengingat', 'ingatkan', 'tunda pengingat', 'snooze'],
        'overview' => ['workspace', 'overview workspace', 'review mingguan', 'weekly review', 'ekspor', 'export', 'duplikat data'],
    ];

    public function __construct(private readonly AiToolRegistry $registry) {}

    /**
     * @param  list<LlmMessage>  $history
     * @return list<array<string, mixed>>
     */
    public function declarations(string $prompt, array $history): array
    {
        $recentContext = collect($history)->reverse()->take(4)->pluck('content')->filter()->reverse()->implode(' ');
        $domains = $this->resolveDomains(Str::lower(Str::squish($recentContext.' '.$prompt)));

        if ($domains === []) {
            return $this->registry->getDeclarations();
        }

        $names = collect($domains)->flatMap(fn (string $domain): array => self::DOMAIN_TOOLS[$domain])->unique()->values()->all();

        return $this->registry->getDeclarations($names);
    }

    /** @return list<string> */
    public function domainNames(): array
    {
        return array_keys(self::DOMAIN_TOOLS);
    }

    /** @return list<string> */
    public function matchingDomains(string $prompt, array $history): array
    {
        $recent = collect($history)->where('role', 'user')->reverse()->take(2)->pluck('content')->implode(' ');

        return $this->resolveDomains(Str::lower(Str::squish($recent.' '.$prompt)));
    }

    /** @return list<string> */
    private function resolveDomains(string $text): array
    {
        $domains = collect(self::KEYWORDS)
            ->filter(fn (array $keywords): bool => collect($keywords)->contains(fn (string $keyword): bool => $this->matchesKeyword($text, $keyword)))
            ->keys();
        if (preg_match('/(?<![\p{L}\p{N}_])(?:[a-z]{2,4}[- ]\d{2,4}|[a-z]{3,4}\d{3,4})(?![\p{L}\p{N}_])/iu', $text) === 1) {
            $domains->push('courses');
        }

        return $domains->unique()->values()->all();
    }

    private function matchesKeyword(string $text, string $keyword): bool
    {
        return preg_match('/(?<![\p{L}\p{N}_])'.preg_quote($keyword, '/').'(?![\p{L}\p{N}_])/iu', $text) === 1;
    }

    /** @param list<string> $domains */
    public function forDomains(array $domains, bool $includeMutating = true): array
    {
        $names = collect($domains)->flatMap(fn (string $domain): array => self::DOMAIN_TOOLS[$domain] ?? [])
            ->unique();

        if (! $includeMutating) {
            $names = $names->filter(fn (string $name): bool => $this->registry->find($name)?->isMutating() !== true);
        }

        return $this->registry->getDeclarations($names->values()->all());
    }
}
