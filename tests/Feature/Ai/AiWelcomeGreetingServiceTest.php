<?php

namespace Tests\Feature\Ai;

use App\Models\Jadwal;
use App\Models\Tugas;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Ai\AiWelcomeGreetingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiWelcomeGreetingServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_new_user_without_workspace_data_gets_default_prompt(): void
    {
        $user = $this->createUserInTimezone('Asia/Jakarta');

        $this->assertPrompt('Apa yang ingin kamu bereskan?', $user);
    }

    public function test_schedule_activity_states_take_priority_without_leaking_titles(): void
    {
        // Monday 2026-12-21 in Asia/Jakarta
        CarbonImmutable::setTestNow('2026-12-21 03:00:00 UTC'); // 10:00 WIB
        $user = $this->createUserInTimezone('Asia/Jakarta');

        Jadwal::query()->create([
            'user_id' => $user->id,
            'jenis' => 'kuliah',
            'title' => 'Algoritma Rahasia',
            'tanggal_mulai' => '2026-12-21',
            'tanggal_selesai' => '2026-12-21',
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);
        // Also has urgent task to confirm in-class wins.
        $this->createTask($user, '2026-12-21 15:00:00', 'Skripsi Final');

        $inClass = $this->assertPrompt('Mau catat poin kelas?', $user);
        $this->assertStringNotContainsString('Algoritma', $inClass);
        $this->assertStringNotContainsString('Skripsi', $inClass);

        // Upcoming schedule within 30 minutes
        CarbonImmutable::setTestNow('2026-12-21 01:40:00 UTC'); // 08:40 WIB
        $this->assertPrompt('Ada yang perlu disiapkan?', $user);

        // Short break (<= 90m) between two schedule entries, next > 30m away
        Jadwal::query()->create([
            'user_id' => $user->id,
            'jenis' => 'kegiatan',
            'title' => 'Diskusi Kelompok',
            'tanggal_mulai' => '2026-12-21',
            'tanggal_selesai' => '2026-12-21',
            'start_time' => '12:00',
            'end_time' => '13:30',
        ]);
        CarbonImmutable::setTestNow('2026-12-21 04:10:00 UTC'); // 11:10 WIB (gap 60m, next in 50m)
        $this->assertPrompt('Sambil jeda, mau lanjut apa?', $user);
    }

    public function test_task_urgency_states_are_subtle_and_respect_late_night(): void
    {
        CarbonImmutable::setTestNow('2026-12-21 07:00:00 UTC'); // 14:00 WIB
        $user = $this->createUserInTimezone('Asia/Jakarta');

        $this->createTask($user, '2026-12-22 10:00:00', 'Tugas Kalkulus Rahasia');
        $urgent = $this->assertPrompt('Cicil yang paling dekat dulu?', $user);
        $this->assertStringNotContainsString('Kalkulus', $urgent);

        // Late night + urgent deadline switches to softer wording
        CarbonImmutable::setTestNow('2026-12-21 16:15:00 UTC'); // 23:15 WIB (still < 24h before 10:00)
        $this->assertPrompt('Masih ngejar? Mau dibantu?', $user);

        // Overdue task
        $overdueUser = $this->createUserInTimezone('Asia/Jakarta');
        CarbonImmutable::setTestNow('2026-12-21 07:00:00 UTC'); // 14:00 WIB
        $this->createTask($overdueUser, '2026-12-20 12:00:00', 'Laporan Lama');
        $this->assertPrompt('Mau atur ulang pelan-pelan?', $overdueUser);

        // Heavy load (>= 4 pending tasks, none urgent/overdue)
        $busyUser = $this->createUserInTimezone('Asia/Jakarta');
        for ($i = 1; $i <= 4; $i++) {
            $task = $this->createTask($busyUser, '2026-12-25 12:00:00', "Tugas {$i}");
            $task->forceFill(['created_at' => now()->subDays(3)])->saveQuietly();
        }
        $this->assertPrompt('Mau urutkan prioritas dulu?', $busyUser);

        // Fresh task (created within 24h, deadline far out)
        $freshUser = $this->createUserInTimezone('Asia/Jakarta');
        $this->createTask($freshUser, '2026-12-28 12:00:00', 'Tugas Baru');
        $this->assertPrompt('Mau pecah tugas barunya?', $freshUser);
    }

    public function test_schedule_done_and_all_clear_and_time_of_day_fallbacks(): void
    {
        $user = $this->createUserInTimezone('Asia/Jakarta');
        CarbonImmutable::setTestNow('2026-12-21 11:00:00 UTC'); // Monday 18:00 WIB

        // Today's schedule already finished
        Jadwal::query()->create([
            'user_id' => $user->id,
            'jenis' => 'kuliah',
            'title' => 'Sistem Operasi',
            'tanggal_mulai' => '2026-12-21',
            'tanggal_selesai' => '2026-12-21',
            'start_time' => '08:00',
            'end_time' => '10:00',
        ]);
        $this->assertPrompt('Hari ini sudah cukup rapi.', $user);

        // All clear (has completed task history, no schedule today, 0 pending)
        $clearUser = $this->createUserInTimezone('Asia/Jakarta');
        $doneTask = $this->createTask($clearUser, '2026-12-20 12:00:00', 'Selesai', completed: true);
        $doneTask->forceFill(['created_at' => now()->subDays(5)])->saveQuietly();
        $this->assertPrompt('Lega hari ini. Mau apa?', $clearUser);

        // Time-of-day prompts for a user with an old far-future pending task
        $timeUser = $this->createUserInTimezone('Asia/Jakarta');
        $futureTask = $this->createTask($timeUser, '2026-12-30 12:00:00', 'Rencana');
        $futureTask->forceFill(['created_at' => CarbonImmutable::parse('2026-12-10 00:00:00 UTC')])->saveQuietly();

        $cases = [
            ['2026-12-21 01:00:00 UTC', 'Siap mulai hari ini?'],         // Mon 08:00 WIB
            ['2026-12-20 01:00:00 UTC', 'Pagi tenang. Mau mulai apa?'], // Sun 08:00 WIB
            ['2026-12-21 05:30:00 UTC', 'Lanjut apa siang ini?'],        // Mon 12:30 WIB
            ['2026-12-21 09:00:00 UTC', 'Ada sisa buat sore ini?'],      // Mon 16:00 WIB
            ['2026-12-21 13:00:00 UTC', 'Mau bereskan satu hal lagi?'],  // Mon 20:00 WIB
            ['2026-12-21 18:15:00 UTC', 'Masih terjaga? Ada yang perlu?'], // Tue 01:15 WIB
        ];

        foreach ($cases as [$utc, $expected]) {
            CarbonImmutable::setTestNow($utc);
            $this->assertPrompt($expected, $timeUser);
        }
    }

    public function test_workspace_view_renders_dynamic_greeting_prompt(): void
    {
        CarbonImmutable::setTestNow('2026-12-21 03:00:00 UTC'); // 10:00 WIB
        $user = $this->createUserInTimezone('Asia/Jakarta');
        Jadwal::query()->create([
            'user_id' => $user->id,
            'jenis' => 'kuliah',
            'title' => 'Jaringan Komputer',
            'tanggal_mulai' => '2026-12-21',
            'tanggal_selesai' => '2026-12-21',
            'start_time' => '09:00',
            'end_time' => '11:00',
        ]);

        $this->actingAs($user)
            ->get(route('ai.workspace'))
            ->assertOk()
            ->assertSee('Mau catat poin kelas?')
            ->assertDontSee('Jaringan Komputer');
    }

    private function assertPrompt(string $expected, User $user): string
    {
        $actual = app(AiWelcomeGreetingService::class)->promptFor($user);
        $this->assertSame($expected, $actual);
        $this->assertLessThanOrEqual(30, mb_strlen($actual), "Prompt exceeded 30 chars: {$actual}");

        return $actual;
    }

    private function createUserInTimezone(string $timezone): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'account_status' => 'active',
        ]);
        UserProfile::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['timezone' => $timezone]
        );

        return $user->fresh('profile');
    }

    private function createTask(User $user, string $deadline, string $name, bool $completed = false): Tugas
    {
        return Tugas::query()->create([
            'user_id' => $user->id,
            'nama_tugas' => $name,
            'deadline' => $deadline,
            'status_selesai' => $completed,
        ]);
    }
}
