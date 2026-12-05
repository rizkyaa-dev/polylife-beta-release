<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Resources\Api\JadwalResource;
use App\Http\Resources\Api\ReminderItemResource;
use App\Http\Resources\Api\TodolistResource;
use App\Models\AiChatRun;
use App\Models\AiChatRunStep;
use App\Models\AiChatSession;
use App\Models\Jadwal;
use App\Models\Keuangan;
use App\Models\KeuanganBudget;
use App\Models\Matkul;
use App\Models\PushSubscription;
use App\Models\Reminder;
use App\Models\Todolist;
use App\Models\Tugas;
use App\Models\User;
use App\Models\UserProfile;
use App\Queries\Keuangan\AvailableMonthOptionsQuery;
use App\Services\Ai\Actions\AiWriteActionRegistry;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\AiRunDispatcher;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\AiToolRegistry;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\DTOs\LlmToolCall;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Providers\DeepSeekLlmClient;
use App\Services\Ai\Providers\GeminiLlmClient;
use App\Services\Ai\Providers\MockLlmClient;
use App\Services\Ai\Providers\OpenAiLlmClient;
use App\Services\Ai\Tools\GetAcademicSummaryTool;
use App\Services\ReminderPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Minishlink\WebPush\WebPush;

function tzPatchMobileTokenFor(User $user): string
{
    return $user->createToken('test-mobile', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;
}

function tzPatchMakeCourseForUser(User $user, string $kode = 'IF101', string $nama = 'Algoritma'): Matkul
{
    return Matkul::query()->create([
        'user_id' => $user->id,
        'kode' => $kode,
        'nama' => $nama,
        'kelas' => 'A;',
        'dosen' => 'Dr. Test',
        'semester' => 5,
        'sks' => 3,
        'hari' => 'Senin;',
        'jam_mulai' => '08:00;',
        'jam_selesai' => '10:00;',
        'ruangan' => 'R101;',
        'warna_label' => '#4F46E5',
        'catatan' => '',
    ]);
}

afterEach(function () {
    Carbon::setTestNow();
});

test('V-ACT-04: mobile finance statistik & anggaran endpoints match mobile contracts and enforce tenant isolation', function () {
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $token = tzPatchMobileTokenFor($user);

    // 1. Unauthenticated requests reject with 401
    $this->getJson('/api/v1/keuangan/statistik')->assertUnauthorized();
    $this->getJson('/api/v1/keuangan/anggaran')->assertUnauthorized();
    $this->postJson('/api/v1/keuangan/anggaran', [])->assertUnauthorized();
    $this->deleteJson('/api/v1/keuangan/anggaran/1')->assertUnauthorized();

    // 2. Empty statistik encodes topKategori maps as JSON objects {}, not []
    $emptyStat = $this->withToken($token)->getJson('/api/v1/keuangan/statistik?tahun=2026')->assertOk();
    $emptyStat->assertJsonStructure([
        'data' => [
            'tahun',
            'tahun_options',
            'labels',
            'seriesPemasukan',
            'seriesPengeluaran',
            'seriesNet',
            'cumulativeSaldo',
            'totalPemasukan',
            'totalPengeluaran',
            'totalNet',
            'avgPemasukan',
            'avgPengeluaran',
            'savingsRate',
            'isDefisit',
            'proyeksiLabel',
            'proyeksiAkhirTahun',
            'topKategoriPengeluaran',
            'topKategoriPemasukan',
            'anomali',
            'saran',
        ],
    ]);
    expect($emptyStat->getContent())->toContain('"topKategoriPengeluaran":{}')
        ->toContain('"topKategoriPemasukan":{}');

    // 3. Populated statistik returns accurate totals
    Keuangan::query()->create([
        'user_id' => $user->id,
        'jenis' => 'pemasukan',
        'kategori' => 'Gaji',
        'nominal' => 2000000,
        'tanggal' => '2026-05-05',
    ]);
    Keuangan::query()->create([
        'user_id' => $user->id,
        'jenis' => 'pengeluaran',
        'kategori' => 'Makanan',
        'nominal' => 500000,
        'tanggal' => '2026-05-06',
    ]);

    $this->withToken($token)->getJson('/api/v1/keuangan/statistik?tahun=2026')
        ->assertOk()
        ->assertJsonPath('data.tahun', 2026)
        ->assertJsonPath('data.totalPemasukan', 2000000)
        ->assertJsonPath('data.totalPengeluaran', 500000);

    // 4. Budget store (201 create, 200 update), validation (422), index, and tenant-scoped delete
    $created = $this->withToken($token)->postJson('/api/v1/keuangan/anggaran', [
        'kategori' => '  Makanan  ',
        'nominal_limit' => 800000,
        'bulan' => 5,
        'tahun' => 2026,
    ])->assertCreated();
    $budgetId = (int) $created->json('data.id');

    $this->withToken($token)->postJson('/api/v1/keuangan/anggaran', [
        'kategori' => 'Makanan',
        'nominal_limit' => 1000000,
        'bulan' => 5,
        'tahun' => 2026,
    ])->assertOk();

    $this->withToken($token)->postJson('/api/v1/keuangan/anggaran', [
        'kategori' => str_repeat('K', 101),
        'nominal_limit' => 9999999999999.99,
        'bulan' => 5,
        'tahun' => 2026,
    ])->assertUnprocessable();

    $this->withToken($token)->getJson('/api/v1/keuangan/anggaran?bulan=5&tahun=2026')
        ->assertOk()
        ->assertJsonPath('data.month', 5)
        ->assertJsonPath('data.year', 2026)
        ->assertJsonPath('data.items.0.id', $budgetId)
        ->assertJsonPath('data.items.0.nominal_limit', 1000000)
        ->assertJsonPath('data.items.0.actual_spent', 500000);

    $otherBudget = KeuanganBudget::query()->create([
        'user_id' => $otherUser->id,
        'kategori' => 'Lainnya',
        'nominal_limit' => 300000,
        'bulan' => 5,
        'tahun' => 2026,
    ]);

    $this->withToken($token)->deleteJson("/api/v1/keuangan/anggaran/{$otherBudget->id}")->assertNotFound();
    $this->withToken($token)->deleteJson("/api/v1/keuangan/anggaran/{$budgetId}")->assertOk();
    $this->assertDatabaseMissing('keuangan_budgets', ['id' => $budgetId]);
});

test('V-ACT-08: AiAgentOrchestrator catches AiActionException cleanly without tool_execution_failed', function () {
    $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
    Todolist::query()->create(['user_id' => $user->id, 'nama_item' => 'Baca Modul A', 'status' => false]);
    Todolist::query()->create(['user_id' => $user->id, 'nama_item' => 'Baca Modul B', 'status' => false]);

    $mock = new MockLlmClient();
    $mock->queueResponse(new LlmResponse(
        content: null,
        toolCalls: [
            new LlmToolCall('call_read_err', 'search_catatan', ['query' => '   ']),
            new LlmToolCall('call_mut_err', 'create_reminder', [
                'target_type' => 'todolist',
                'target_query' => 'Baca Modul',
                'waktu_reminder' => now('Asia/Jakarta')->addDay()->toIso8601String(),
            ]),
        ]
    ));
    $mock->queueResponse(new LlmResponse(content: 'Mohon perjelas kata kunci dan target yang dimaksud.', toolCalls: []));
    $this->app->instance(LlmClientInterface::class, $mock);

    $result = app(AiAgentOrchestrator::class)->handle($user, 'Cari catatan kosong dan buat reminder');

    expect($result['reply'])->toBe('Mohon perjelas kata kunci dan target yang dimaksud.');

    $steps = AiChatRunStep::query()->where('kind', 'tool_call')->orderBy('id')->get();
    expect($steps)->toHaveCount(2);
    expect($steps[0]->status)->toBe('failed')
        ->and($steps[0]->private_payload['status'] ?? null)->toBe('action_rejected')
        ->and($steps[0]->private_payload['message'] ?? '')->not->toContain('tool_execution_failed');
    expect($steps[1]->status)->toBe('failed')
        ->and($steps[1]->private_payload['status'] ?? null)->toBe('action_rejected');
});

test('V-ACT-09: ReminderPushService fires on user wall-clock timezone instead of shifting 7 hours', function () {
    Carbon::setTestNow(Carbon::create(2026, 5, 10, 7, 0, 0, 'UTC')); // 14:00:00 WIB

    $wibUser = User::factory()->create(['account_status' => 'active']);
    $todoWib = Todolist::query()->create(['user_id' => $wibUser->id, 'nama_item' => 'Minum Air', 'status' => false]);
    Reminder::query()->create([
        'user_id' => $wibUser->id,
        'todolist_id' => $todoWib->id,
        'waktu_reminder' => '2026-05-10 14:00:00',
        'aktif' => true,
    ]);
    PushSubscription::query()->create([
        'user_id' => $wibUser->id,
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/test-wib',
        'p256dh' => 'key',
        'auth_token' => 'auth',
        'content_encoding' => 'aes128gcm',
    ]);

    $nyUser = User::factory()->create(['account_status' => 'active']);
    UserProfile::query()->create(['user_id' => $nyUser->id, 'timezone' => 'America/New_York']); // 07:00 UTC = 03:00 EDT
    $todoNy = Todolist::query()->create(['user_id' => $nyUser->id, 'nama_item' => 'NY Task', 'status' => false]);
    Reminder::query()->create([
        'user_id' => $nyUser->id,
        'todolist_id' => $todoNy->id,
        'waktu_reminder' => '2026-05-10 03:00:00',
        'aktif' => true,
    ]);
    PushSubscription::query()->create([
        'user_id' => $nyUser->id,
        'endpoint' => 'https://fcm.googleapis.com/fcm/send/test-ny',
        'p256dh' => 'key',
        'auth_token' => 'auth',
        'content_encoding' => 'aes128gcm',
    ]);

    $fakeWebPush = new class extends WebPush {
        /** @var list<array<string, mixed>> */
        public array $captured = [];

        public function __construct() {}

        public function queueNotification(\Minishlink\WebPush\SubscriptionInterface $subscription, ?string $payload = null, array $options = [], array $auth = []): void
        {
            $this->captured[] = json_decode((string) $payload, true);
        }

        public function flush(?int $batchSize = null): \Generator
        {
            if (false) {
                yield;
            }
        }
    };

    $service = new class($fakeWebPush) extends ReminderPushService {
        public function __construct(private readonly WebPush $fake) {}

        protected function canSend(): bool
        {
            return true;
        }

        protected function buildWebPush(): WebPush
        {
            return $this->fake;
        }
    };

    $sent = $service->sendDueReminderPushes(now());
    expect($sent)->toBe(10)
        ->and($fakeWebPush->captured)->toHaveCount(10);

    $deadlines = collect($fakeWebPush->captured)->pluck('data.deadline')->unique()->values()->all();
    expect($deadlines)->toContain('2026-05-10T14:00:00+07:00')
        ->toContain('2026-05-10T03:00:00-04:00');
});

test('V-ACT-10, V-ACT-11, V-ACT-12: API resources and write endpoints consistently round-trip WIB wall-clock time', function () {
    $user = User::factory()->create();
    $token = tzPatchMobileTokenFor($user);

    // Resources serialize raw wall-clock as +07:00
    $todo = Todolist::query()->create(['user_id' => $user->id, 'nama_item' => 'Cek Timezone', 'status' => false]);
    $reminder = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-05-10 14:30:00',
        'aktif' => true,
    ]);
    $todo->load('reminders');
    $reminder->load('todolist');

    $remData = (new ReminderItemResource($reminder))->resolve(new Request());
    expect($remData['scheduled_at'])->toBe('2026-05-10T14:30:00+07:00');

    $todoData = (new TodolistResource($todo))->resolve(new Request());
    expect($todoData['reminder_at'])->toBe('2026-05-10T14:30:00+07:00');

    $jadwal = Jadwal::query()->create([
        'user_id' => $user->id,
        'jenis' => 'personal',
        'title' => 'Agenda Malam',
        'tanggal_mulai' => '2026-05-10',
        'tanggal_selesai' => '2026-05-10',
        'start_time' => '18:00:00',
        'end_time' => '19:00:00',
        'is_completed' => false,
    ]);
    $jadwalData = (new JadwalResource($jadwal))->resolve(new Request());
    expect($jadwalData['start_at'])->toBe('2026-05-10T18:00:00+07:00')
        ->and($jadwalData['end_at'])->toBe('2026-05-10T19:00:00+07:00');

    // Write endpoints convert UTC 'Z' ISO to WIB wall-clock DB storage
    $apiRem = $this->withToken($token)->postJson('/api/v1/reminder', [
        'reminder_target' => 'todolist',
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-05-10T07:30:00Z',
        'aktif' => true,
    ])->assertCreated();
    expect($apiRem->json('data.scheduled_at'))->toBe('2026-05-10T14:30:00+07:00');
    expect(Reminder::findOrFail($apiRem->json('data.id'))->getRawOriginal('waktu_reminder'))->toBe('2026-05-10 14:30:00');

    $apiJadwal = $this->withToken($token)->postJson('/api/v1/jadwal', [
        'title' => 'Kuliah Malam',
        'type' => 'personal',
        'start_at' => '2026-05-10T11:00:00Z',
        'end_at' => '2026-05-10T12:00:00Z',
    ])->assertCreated();
    expect($apiJadwal->json('data.start_at'))->toBe('2026-05-10T18:00:00+07:00');
    $createdJadwal = Jadwal::findOrFail($apiJadwal->json('data.id'));
    expect($createdJadwal->tanggal_mulai->toDateString())->toBe('2026-05-10')
        ->and($createdJadwal->start_time)->toBe('18:00:00');
});

test('V-ACT-13: SyncController::saveJadwal preserves matkul_id_list and semester on mobile update', function () {
    $user = User::factory()->create();
    $token = tzPatchMobileTokenFor($user);
    $matkul = tzPatchMakeCourseForUser($user, 'IF202', 'Struktur Data');
    $jadwal = Jadwal::query()->create([
        'user_id' => $user->id,
        'matkul_id_list' => (string) $matkul->id,
        'jenis' => 'kuliah',
        'title' => 'Struktur Data',
        'tanggal_mulai' => '2026-05-10',
        'tanggal_selesai' => '2026-05-10',
        'semester' => 5,
        'start_time' => '08:00:00',
        'end_time' => '10:00:00',
        'is_completed' => false,
    ]);

    $push = $this->withToken($token)->postJson('/api/v1/sync/push', [
        'operations' => [[
            'operation_id' => (string) Str::uuid(),
            'entity_type' => 'jadwal',
            'action' => 'update',
            'client_uuid' => $jadwal->sync_uuid,
            'server_id' => $jadwal->id,
            'base_server_version' => (int) $jadwal->server_version,
            'payload' => [
                'title' => 'Struktur Data',
                'type' => 'kuliah',
                'start_at' => '2026-05-10T08:00:00+07:00',
                'end_at' => '2026-05-10T10:00:00+07:00',
                'completed' => true,
            ],
        ]],
    ])->assertOk();

    $fresh = $jadwal->fresh();
    expect($fresh->matkul_id_list)->toBe((string) $matkul->id)
        ->and($fresh->semester)->toBe(5)
        ->and($fresh->is_completed)->toBeTrue()
        ->and($push->json('data.operations.0.record.matkul_names'))->toBe(['Struktur Data']);
});

test('V-ACT-14: ReminderPayloadService honors boolean aktif=false across AI, API, Sync, and Web form', function () {
    $user = User::factory()->create();
    $token = tzPatchMobileTokenFor($user);
    $todo = Todolist::query()->create(['user_id' => $user->id, 'nama_item' => 'Reminder Target', 'status' => false]);

    // 1. AI update_reminder(active: false) on a past reminder persists aktif = false
    $pastReminder = Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2020-01-01 09:00:00',
        'aktif' => true,
    ]);

    $proposal = app(AiToolRegistry::class)->find('update_reminder')->execute($user, [
        'target_type' => 'todolist',
        'target_query' => 'Reminder Target',
        'active' => false,
    ]);
    app(AiWriteActionRegistry::class)->execute('update_reminder', $user, $proposal['payload']);
    expect($pastReminder->fresh()->aktif)->toBeFalse();

    // 2. JSON API POST /api/v1/reminder with aktif: false persists false
    $apiRes = $this->withToken($token)->postJson('/api/v1/reminder', [
        'reminder_target' => 'todolist',
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-05-11 09:00:00',
        'aktif' => false,
    ])->assertCreated();
    expect($apiRes->json('data.active'))->toBeFalse();
    expect(Reminder::findOrFail($apiRes->json('data.id'))->aktif)->toBeFalse();

    // 3. Sync push with aktif: false persists false
    $syncUuid = (string) Str::uuid();
    $this->withToken($token)->postJson('/api/v1/sync/push', [
        'operations' => [[
            'operation_id' => (string) Str::uuid(),
            'entity_type' => 'reminder',
            'action' => 'create',
            'client_uuid' => $syncUuid,
            'payload' => [
                'reminder_target' => 'todolist',
                'todolist_id' => $todo->id,
                'waktu_reminder' => '2026-05-12T09:00:00+07:00',
                'aktif' => false,
            ],
        ]],
    ])->assertOk();
    expect(Reminder::where('sync_uuid', $syncUuid)->firstOrFail()->aktif)->toBeFalse();

    // 4. Web form checkbox unchecked (omitted) persists false, checked ('1') persists true
    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    $this->actingAs($user, 'web')->post(route('reminder.store'), [
        'reminder_target' => 'todolist',
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-05-13T09:00',
    ])->assertRedirect();
    expect(Reminder::latest('id')->first()->aktif)->toBeFalse();
});

test('V-ACT-16: Dashboard priority todo keeps completed items for 10 min in WIB and counts down without mojibake', function () {
    Carbon::setTestNow(Carbon::create(2026, 5, 10, 7, 0, 0, 'UTC')); // 14:00:00 WIB

    $user = User::factory()->create(['email_verified_at' => now()]);
    $todo = Todolist::query()->create(['user_id' => $user->id, 'nama_item' => 'Baru Selesai', 'status' => true]);
    $todo->forceFill(['updated_at' => Carbon::create(2026, 5, 10, 6, 58, 0, 'UTC')])->saveQuietly();

    $response = $this->actingAs($user, 'web')->get('/workspace/dashboard')->assertOk();
    $todosPrioritas = $response->viewData('todosPrioritas');
    expect($todosPrioritas->pluck('id')->all())->toContain($todo->id);

    $html = view('dashboard.partials.todo-card', [
        'todosPrioritas' => $todosPrioritas,
        'todolistIndexRoute' => route('todolist.index'),
        'todolistToggleEnabled' => true,
        'todolistEditEnabled' => true,
    ])->render();

    expect($html)->toContain('data-remove-after="480"')
        ->not->toContain('data-remove-after="720"')
        ->toContain('• hilang dalam')
        ->not->toContain('â€¢');
});

test('V-ACT-18: AI tools and actions enforce user timezone for overdue, ISO serialization, and after:now', function () {
    Carbon::setTestNow(Carbon::create(2026, 5, 10, 8, 0, 0, 'UTC')); // 15:00:00 WIB, 04:00:00 EDT

    $wibUser = User::factory()->create();
    $course = tzPatchMakeCourseForUser($wibUser);
    $todo = Todolist::query()->create(['user_id' => $wibUser->id, 'nama_item' => 'Todo WIB', 'status' => false]);
    Tugas::query()->create([
        'user_id' => $wibUser->id,
        'matkul_id' => $course->id,
        'nama_tugas' => 'Tugas Telat WIB',
        'deskripsi' => 'Detail',
        'deadline' => '2026-05-10 12:00:00', // 3h past due in WIB
        'status_selesai' => false,
    ]);

    $tools = app(AiToolRegistry::class);
    $workload = $tools->find('compare_course_workload')->execute($wibUser, ['semester' => 5]);
    expect($workload['workloads'][0]['overdue_tasks'])->toBe(1);

    $search = $tools->find('search_tasks')->execute($wibUser, ['query' => 'Tugas Telat WIB', 'kind' => 'tugas']);
    expect($search['tasks'][0]['deadline'])->toBe('2026-05-10T12:00:00+07:00');

    $overview = $tools->find('get_course_overview')->execute($wibUser, ['target' => 'IF101']);
    expect($overview['tasks'][0]['deadline'])->toBe('2026-05-10T12:00:00+07:00');

    $breakdown = $tools->find('suggest_task_breakdown')->execute($wibUser, ['target' => 'Tugas Telat WIB']);
    expect($breakdown['task']['deadline'])->toBe('2026-05-10T12:00:00+07:00');

    $pending = $tools->find('get_pending_tasks')->execute($wibUser, []);
    expect($pending['tugas'][0]['deadline'])->toBe('2026-05-10T12:00:00+07:00');

    // Past WIB time (10:00 WIB < 15:00 WIB, even though 10:00 > 08:00 UTC) must be rejected
    $actions = app(AiWriteActionRegistry::class);
    expect(fn () => $actions->validatePayload('create_tugas', [
        'nama_tugas' => 'Telat',
        'deadline' => '2026-05-10 10:00:00',
        'status_selesai' => false,
    ], $wibUser))->toThrow(ValidationException::class);

    expect(fn () => $actions->validatePayload('create_reminder', [
        'reminder_target' => 'todolist',
        'todolist_id' => $todo->id,
        'waktu_reminder' => '2026-05-10 10:00:00',
        'aktif' => true,
    ], $wibUser))->toThrow(ValidationException::class);

    // Negative UTC user (America/New_York UTC-4: 08:00 UTC = 04:00 EDT) accepts 06:00 EDT even though 06:00 < 08:00 UTC
    $nyUser = User::factory()->create();
    UserProfile::query()->create(['user_id' => $nyUser->id, 'timezone' => 'America/New_York']);
    $validated = $actions->validatePayload('create_tugas', [
        'nama_tugas' => 'Future EDT',
        'deadline' => '2026-05-10 06:00:00',
        'status_selesai' => false,
    ], $nyUser);
    expect($validated['deadline'])->toBe('2026-05-10 06:00:00');
});

test('V-LAT-04: day-31 month-rollover does not drop February or query March', function () {
    Carbon::setTestNow(Carbon::create(2026, 3, 31, 5, 0, 0, 'UTC')); // 2026-03-31 12:00 WIB

    $user = User::factory()->create();
    $token = tzPatchMobileTokenFor($user);

    Keuangan::query()->create([
        'user_id' => $user->id,
        'jenis' => 'pengeluaran',
        'kategori' => 'Februari',
        'nominal' => 50000,
        'tanggal' => '2026-02-15',
    ]);
    Keuangan::query()->create([
        'user_id' => $user->id,
        'jenis' => 'pengeluaran',
        'kategori' => 'Maret',
        'nominal' => 90000,
        'tanggal' => '2026-03-15',
    ]);

    $options = app(AvailableMonthOptionsQuery::class)->forUser($user->id, Carbon::create(2026, 2, 1), Carbon::today('Asia/Jakarta'));
    expect(collect($options)->pluck('value')->all())->toContain('2026-02');

    $this->withToken($token)->getJson('/api/v1/keuangan?bulan=2026-02')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.kategori', 'Februari');

    $this->app['auth']->forgetGuards();
    $this->app['auth']->shouldUse('web');
    $this->actingAs($user, 'web')->get('/workspace/dashboard?bulan=2026-02')
        ->assertOk()
        ->assertViewHas('bulanDipilih', '2026-02');
});

test('V-LAT-06: DeepSeekLlmClient keeps reasoning_content during final tool-less synthesis in thinking mode', function () {
    Http::fake([
        'https://api.deepseek.com/chat/completions' => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Ringkasan akhir.'], 'finish_reason' => 'stop']],
        ], 200),
    ]);

    $client = new DeepSeekLlmClient(apiKey: 'ds-key');
    $history = [
        new LlmMessage(role: 'user', content: 'Cek tugas'),
        new LlmMessage(
            role: 'assistant',
            content: null,
            toolCalls: [new LlmToolCall('call_1', 'get_pending_tasks', ['limit' => 5])],
            reasoningContent: 'Perlu memeriksa daftar tugas.'
        ),
        new LlmMessage(role: 'tool', content: null, toolResult: ['call_id' => 'call_1', 'tool_name' => 'get_pending_tasks', 'result' => ['count' => 0]]),
    ];

    $client->chat($history, [], 'System', new LlmRequestOptions(ThinkingEffort::High));

    Http::assertSent(function ($request) {
        $data = $request->data();

        return ($data['thinking'] ?? null) === ['type' => 'enabled']
            && ($data['messages'][2]['reasoning_content'] ?? null) === 'Perlu memeriksa daftar tugas.';
    });
});

test('V-LAT-07 & V-LAT-15: Gemini merges consecutive tool results and OpenAI/Gemini normalize empty objects & parameterless schemas', function () {
    Http::fake([
        'https://generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => 'Gabungan OK']]], 'finishReason' => 'STOP']],
        ], 200),
        'https://api.openai.com/*' => Http::response([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'OpenAI OK'], 'finish_reason' => 'stop']],
        ], 200),
    ]);

    $academicTool = (new GetAcademicSummaryTool())->schema();

    $gemini = new GeminiLlmClient(apiKey: 'gem-key');
    $gemini->chat([
        new LlmMessage(role: 'user', content: 'Cek dua hal'),
        new LlmMessage(role: 'assistant', content: null, toolCalls: [
            new LlmToolCall('c1', 'get_academic_summary', []),
            new LlmToolCall('c2', 'get_pending_tasks', ['limit' => 5]),
        ]),
        new LlmMessage(role: 'tool', content: null, toolResult: ['call_id' => 'c1', 'tool_name' => 'get_academic_summary', 'result' => []]),
        new LlmMessage(role: 'tool', content: null, toolResult: ['call_id' => 'c2', 'tool_name' => 'get_pending_tasks', 'result' => ['count' => 1]]),
    ], [$academicTool]);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'generativelanguage.googleapis.com')) {
            return false;
        }
        $body = $request->body();
        $data = $request->data();

        return count($data['contents']) === 3
            && $data['contents'][2]['role'] === 'user'
            && count($data['contents'][2]['parts']) === 2
            && ! array_key_exists('parameters', $data['tools'][0]['functionDeclarations'][0])
            && str_contains($body, '"args":{}')
            && str_contains($body, '"response":{}');
    });

    $openai = new OpenAiLlmClient(apiKey: 'oa-key');
    $openai->chat([
        new LlmMessage(role: 'user', content: 'IPK?'),
        new LlmMessage(role: 'assistant', content: null, toolCalls: [new LlmToolCall('c1', 'get_academic_summary', [])]),
        new LlmMessage(role: 'tool', content: null, toolResult: ['call_id' => 'c1', 'tool_name' => 'get_academic_summary', 'result' => []]),
    ], [$academicTool]);

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), 'api.openai.com')) {
            return false;
        }
        $body = $request->body();

        return str_contains($body, '"arguments":"{}"')
            && str_contains($body, '"properties":{}');
    });
});

test('V-LAT-08: AiRunDispatcher stops redispatching past timeout/max attempts so worker_start_timeout fires in production', function () {
    Queue::fake();
    $originalEnv = $this->app['env'];
    $this->app['env'] = 'production';

    try {
        config([
            'services.ai_queue_connection' => 'database',
            'services.ai_redispatch_after_seconds' => 120,
            'services.ai_worker_start_timeout_seconds' => 300,
            'services.ai_max_dispatch_attempts' => 3,
        ]);

        $user = User::factory()->create(['account_status' => 'active']);
        $session = AiChatSession::create(['user_id' => $user->id, 'title' => 'Production Timeout']);
        $branch = $session->branches()->create();
        $session->update(['active_branch_id' => $branch->id]);
        $message = $session->messages()->create([
            'branch_id' => $branch->id,
            'role' => 'user',
            'content' => 'Test watchdog',
            'status' => 'pending',
        ]);
        $branch->update(['head_message_id' => $message->id]);

        $t0 = Carbon::create(2026, 5, 10, 8, 0, 0, 'UTC');
        Carbon::setTestNow($t0);
        $run = AiChatRun::create([
            'session_id' => $session->id,
            'branch_id' => $branch->id,
            'user_message_id' => $message->id,
            'status' => 'running',
            'started_at' => $t0,
            'last_dispatched_at' => $t0,
            'dispatch_attempts' => 1,
            'lease_expires_at' => $t0->copy()->addMinutes(10),
        ]);

        $dispatcher = app(AiRunDispatcher::class);
        $stateManager = app(AiRunStateManager::class);

        // t = 121s: 1st redispatch (attempts = 2)
        Carbon::setTestNow($t0->copy()->addSeconds(121));
        expect($dispatcher->redispatchOrphaned())->toBe(1);
        expect($run->fresh()->dispatch_attempts)->toBe(2);

        // t = 242s: 2nd redispatch (attempts = 3, hits max_dispatch_attempts = 3)
        Carbon::setTestNow($t0->copy()->addSeconds(242));
        expect($dispatcher->redispatchOrphaned())->toBe(1);
        expect($run->fresh()->dispatch_attempts)->toBe(3);

        // t = 301s: past worker_start_timeout (300s) -> redispatchOrphaned does not redispatch; expireStale fails with worker_start_timeout
        Carbon::setTestNow($t0->copy()->addSeconds(301));
        expect($dispatcher->redispatchOrphaned())->toBe(0);
        expect($stateManager->expireStale())->toBe(1);
        $failedRun = $run->fresh();
        expect($failedRun->status)->toBe('failed')
            ->and($failedRun->error_code)->toBe('worker_start_timeout');
        expect($stateManager->failIfWorkerDidNotStart($failedRun))->toBeFalse();
    } finally {
        $this->app['env'] = $originalEnv;
    }
});
