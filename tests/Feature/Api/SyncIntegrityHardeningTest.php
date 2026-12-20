<?php

use App\Actions\Catatan\BulkTrashCatatanAction;
use App\Actions\Todolist\ToggleTodolistStatusAction;
use App\Http\Controllers\Api\AuthController;
use App\Models\Catatan;
use App\Models\Jadwal;
use App\Models\Reminder;
use App\Models\Todolist;
use App\Models\Tugas;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Ai\Actions\ManageTodolistAction;
use App\Services\Ai\Actions\ManageTugasAction;
use App\Services\Ai\ProposalFreshnessGuard;
use Illuminate\Support\Str;

function syncIntegrityTokenFor(User $user): string
{
    return $user->createToken('sync-integrity-test', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;
}

test('sync pull preserves non-WIB user profile timezone on jadwal, todolist, and reminder', function () {
    $user = User::factory()->create();
    UserProfile::query()->create([
        'user_id' => $user->id,
        'timezone' => 'Asia/Makassar',
    ]);
    $token = syncIntegrityTokenFor($user);

    $jadwal = Jadwal::query()->create([
        'user_id' => $user->id,
        'jenis' => 'personal',
        'title' => 'Rapat WITA',
        'tanggal_mulai' => '2026-06-10',
        'tanggal_selesai' => '2026-06-10',
        'start_time' => '08:00:00',
        'end_time' => '09:30:00',
        'is_completed' => false,
    ]);

    $todo = Todolist::query()->create([
        'user_id' => $user->id,
        'nama_item' => 'Kirim Laporan WITA',
        'status' => false,
    ]);

    $reminder = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-06-10 08:30:00',
        'aktif' => true,
    ]);

    $pull = $this->withToken($token)
        ->getJson('/api/v1/sync/pull?limit=200&replay_boundary=1')
        ->assertOk();

    $pulledJadwal = collect($pull->json('data.entities.jadwal'))->firstWhere('id', $jadwal->id);
    $pulledTodo = collect($pull->json('data.entities.todolist'))->firstWhere('id', $todo->id);
    $pulledReminder = collect($pull->json('data.entities.reminder'))->firstWhere('id', $reminder->id);

    expect($pulledJadwal['start_at'])->toBe('2026-06-10T08:00:00+08:00')
        ->and($pulledJadwal['end_at'])->toBe('2026-06-10T09:30:00+08:00')
        ->and($pulledTodo['reminder_at'])->toBe('2026-06-10T08:30:00+08:00')
        ->and($pulledReminder['scheduled_at'])->toBe('2026-06-10T08:30:00+08:00');
});

test('deleting todolist or jadwal via sync push soft-deletes child reminders with bumped server_version', function () {
    $user = User::factory()->create();
    $token = syncIntegrityTokenFor($user);

    $todo = Todolist::query()->create([
        'user_id' => $user->id,
        'nama_item' => 'Tugas Sementara',
        'status' => false,
    ]);
    $todoReminder = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-06-12 09:00:00',
        'aktif' => true,
    ]);

    $jadwal = Jadwal::query()->create([
        'user_id' => $user->id,
        'jenis' => 'personal',
        'title' => 'Agenda Sementara',
        'tanggal_mulai' => '2026-06-12',
        'tanggal_selesai' => '2026-06-12',
        'start_time' => '10:00:00',
        'end_time' => '11:00:00',
        'is_completed' => false,
    ]);
    $jadwalReminder = Reminder::query()->create([
        'user_id' => $user->id,
        'jadwal_id' => $jadwal->id,
        'waktu_reminder' => '2026-06-12 09:30:00',
        'aktif' => true,
    ]);

    $todoRemVersionBefore = (int) $todoReminder->server_version;
    $jadwalRemVersionBefore = (int) $jadwalReminder->server_version;

    $this->withToken($token)->postJson('/api/v1/sync/push', [
        'operations' => [
            [
                'operation_id' => (string) Str::uuid(),
                'entity_type' => 'todolist',
                'action' => 'delete',
                'client_uuid' => $todo->sync_uuid,
                'server_id' => $todo->id,
                'base_server_version' => (int) $todo->server_version,
            ],
            [
                'operation_id' => (string) Str::uuid(),
                'entity_type' => 'jadwal',
                'action' => 'delete',
                'client_uuid' => $jadwal->sync_uuid,
                'server_id' => $jadwal->id,
                'base_server_version' => (int) $jadwal->server_version,
            ],
        ],
    ])->assertOk();

    $freshTodoRem = Reminder::withTrashed()->findOrFail($todoReminder->id);
    $freshJadwalRem = Reminder::withTrashed()->findOrFail($jadwalReminder->id);

    expect($freshTodoRem->trashed())->toBeTrue()
        ->and((int) $freshTodoRem->server_version)->toBeGreaterThan($todoRemVersionBefore)
        ->and($freshJadwalRem->trashed())->toBeTrue()
        ->and((int) $freshJadwalRem->server_version)->toBeGreaterThan($jadwalRemVersionBefore);

    $pull = $this->withToken($token)
        ->getJson('/api/v1/sync/pull?limit=200&replay_boundary=1')
        ->assertOk();

    $pulledReminders = collect($pull->json('data.entities.reminder'))->keyBy('id');
    expect($pulledReminders->get($todoReminder->id)['deleted_at'] ?? null)->not->toBeNull()
        ->and($pulledReminders->get($jadwalReminder->id)['deleted_at'] ?? null)->not->toBeNull();
});

test('bulk trash, toggle todolist, AI completion, and API destroy increment server_version for sync conflict detection', function () {
    $user = User::factory()->create();
    $token = syncIntegrityTokenFor($user);

    // 1. BulkTrashCatatanAction
    $note = Catatan::query()->create([
        'user_id' => $user->id,
        'judul' => 'Catatan Bulk',
        'isi' => 'Isi awal',
        'preview_isi' => 'Isi awal',
        'show_preview' => true,
        'tanggal' => '2026-06-10',
        'status_sampah' => false,
    ]);
    $noteVersionBefore = (int) $note->server_version;
    app(BulkTrashCatatanAction::class)(collect([$note]));
    expect((int) $note->fresh()->server_version)->toBeGreaterThan($noteVersionBefore);

    // 2. ToggleTodolistStatusAction
    $todo = Todolist::query()->create([
        'user_id' => $user->id,
        'nama_item' => 'Toggle Me',
        'status' => false,
    ]);
    $todoRem = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-06-12 08:00:00',
        'aktif' => true,
    ]);
    $todoRemV = (int) $todoRem->server_version;
    app(ToggleTodolistStatusAction::class)($todo, true);
    expect((int) $todoRem->fresh()->server_version)->toBeGreaterThan($todoRemV)
        ->and($todoRem->fresh()->aktif)->toBeFalse();

    // 3. ManageTodolistAction (AI complete)
    $aiTodo = Todolist::query()->create([
        'user_id' => $user->id,
        'nama_item' => 'AI Todo',
        'status' => false,
    ]);
    $aiTodoRem = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $aiTodo->id,
        'waktu_reminder' => '2026-06-12 09:00:00',
        'aktif' => true,
    ]);
    $aiTodoRemV = (int) $aiTodoRem->server_version;
    app(ManageTodolistAction::class)->execute($user, [
        'expected_record_hash' => ProposalFreshnessGuard::snapshot($aiTodo->fresh()),
        'operation' => 'complete',
        'todolist_id' => $aiTodo->id,
    ]);
    expect((int) $aiTodoRem->fresh()->server_version)->toBeGreaterThan($aiTodoRemV);

    // 4. ManageTugasAction (AI complete)
    $tugas = Tugas::query()->create([
        'user_id' => $user->id,
        'nama_tugas' => 'AI Tugas',
        'deadline' => '2026-06-15 12:00:00',
        'status_selesai' => false,
    ]);
    $tugasRem = Reminder::query()->create([
        'user_id' => $user->id,
        'tugas_id' => $tugas->id,
        'waktu_reminder' => '2026-06-15 10:00:00',
        'aktif' => true,
    ]);
    $tugasRemV = (int) $tugasRem->server_version;
    app(ManageTugasAction::class)->execute($user, [
        'expected_record_hash' => ProposalFreshnessGuard::snapshot($tugas->fresh()),
        'operation' => 'complete',
        'tugas_id' => $tugas->id,
    ]);
    expect((int) $tugasRem->fresh()->server_version)->toBeGreaterThan($tugasRemV);

    // 5. API destroy Todolist & Jadwal
    $apiTodo = Todolist::query()->create([
        'user_id' => $user->id,
        'nama_item' => 'API Todo',
        'status' => false,
    ]);
    $apiTodoRem = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $apiTodo->id,
        'waktu_reminder' => '2026-06-16 09:00:00',
        'aktif' => true,
    ]);
    $apiTodoRemV = (int) $apiTodoRem->server_version;
    $this->withToken($token)->deleteJson("/api/v1/todolist/{$apiTodo->id}")->assertOk();
    expect((int) Reminder::withTrashed()->findOrFail($apiTodoRem->id)->server_version)->toBeGreaterThan($apiTodoRemV);

    $apiJadwal = Jadwal::query()->create([
        'user_id' => $user->id,
        'jenis' => 'personal',
        'title' => 'API Jadwal',
        'tanggal_mulai' => '2026-06-16',
        'tanggal_selesai' => '2026-06-16',
        'start_time' => '13:00:00',
        'end_time' => '14:00:00',
        'is_completed' => false,
    ]);
    $apiJadwalRem = Reminder::query()->create([
        'user_id' => $user->id,
        'jadwal_id' => $apiJadwal->id,
        'waktu_reminder' => '2026-06-16 12:30:00',
        'aktif' => true,
    ]);
    $apiJadwalRemV = (int) $apiJadwalRem->server_version;
    $this->withToken($token)->deleteJson("/api/v1/jadwal/{$apiJadwal->id}")->assertOk();
    expect((int) Reminder::withTrashed()->findOrFail($apiJadwalRem->id)->server_version)->toBeGreaterThan($apiJadwalRemV);
});
