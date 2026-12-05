<?php

use App\Http\Controllers\Api\AuthController;
use App\Models\Catatan;
use App\Models\Jadwal;
use App\Models\Keuangan;
use App\Models\KeuanganBudget;
use App\Models\Matkul;
use App\Models\SyncOperation;
use App\Models\User;
use App\Services\Ai\Actions\CreateCatatanAction;
use App\Services\Ai\Actions\CreateKeuanganAction;
use App\Services\Ai\Actions\SetFinanceBudgetAction;
use App\Services\Ai\Actions\UpdateCatatanAction;
use App\Services\Ai\Actions\UpdateKeuanganAction;
use App\Services\Ai\ProposalFreshnessGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function stabilityMobileToken(User $user): string
{
    return $user->createToken(
        'stability-test',
        [AuthController::MOBILE_API_ABILITY],
        now()->addDay()
    )->plainTextToken;
}

// ---------------------------------------------------------------------------
// V-ACT-02: DB-aligned upper bounds across Web, API, Sync, and AI actions
// ---------------------------------------------------------------------------

test('V-ACT-02 rejects out-of-range budget limits and accepts exact DECIMAL(14,2) max', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $budgetAction = app(SetFinanceBudgetAction::class);

    foreach (['1242592837000', '1e12', '999999999999.995', '999999999999.990001', '1e309'] as $badLimit) {
        $this->actingAs($user)
            ->post(route('keuangan.anggaran.store'), [
                'kategori' => 'Makanan',
                'nominal_limit' => $badLimit,
                'bulan' => 8,
                'tahun' => 2026,
            ])
            ->assertSessionHasErrors(['nominal_limit']);

        expect(fn () => $budgetAction->validatePayload([
            'expected_record_hash' => 'missing',
            'kategori' => 'Makanan',
            'nominal_limit' => $badLimit,
            'bulan' => 8,
            'tahun' => 2026,
        ]))->toThrow(ValidationException::class);
    }

    $this->actingAs($user)
        ->post(route('keuangan.anggaran.store'), [
            'kategori' => str_repeat('K', 100),
            'nominal_limit' => '999999999999.99',
            'bulan' => 8,
            'tahun' => 2026,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(KeuanganBudget::where('user_id', $user->id)->count())->toBe(1);
});

test('V-ACT-02 rejects oversized keuangan nominal, kategori, and UTF-8 byte deskripsi across Web, API, Sync, and AI', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $token = stabilityMobileToken($user);
    $tooLongKategori = str_repeat('A', 101);
    $tooLongDeskripsiBytes = str_repeat("\u{1F600}", 16384); // 16,384 chars = 65,536 UTF-8 bytes > 65,535

    $this->actingAs($user)
        ->post(route('keuangan.store'), [
            'jenis' => 'pengeluaran',
            'kategori' => $tooLongKategori,
            'deskripsi' => $tooLongDeskripsiBytes,
            'nominal' => '1242592837000',
            'tanggal' => '2026-10-02',
        ])
        ->assertSessionHasErrors(['kategori', 'deskripsi', 'nominal']);

    $this->app['auth']->forgetGuards();
    $this->withToken($token)
        ->postJson(route('api.v1.keuangan.store'), [
            'jenis' => 'pengeluaran',
            'kategori' => $tooLongKategori,
            'deskripsi' => $tooLongDeskripsiBytes,
            'nominal' => '999999999999.995',
            'tanggal' => '2026-10-02',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['kategori', 'deskripsi', 'nominal']);

    $syncResponse = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => (string) Str::uuid(),
                'entity_type' => 'keuangan',
                'action' => 'create',
                'client_uuid' => (string) Str::uuid(),
                'payload' => [
                    'jenis' => 'pengeluaran',
                    'kategori' => $tooLongKategori,
                    'deskripsi' => $tooLongDeskripsiBytes,
                    'nominal' => '1242592837000',
                    'tanggal' => '2026-10-02',
                ],
            ]],
        ])
        ->assertOk();
    expect($syncResponse->json('data.operations.0.status'))->toBe('failed');

    $createAi = app(CreateKeuanganAction::class);
    expect(fn () => $createAi->validatePayload([
        'jenis' => 'pengeluaran',
        'kategori' => $tooLongKategori,
        'nominal' => '1242592837000',
        'tanggal' => '2026-10-02',
        'deskripsi' => $tooLongDeskripsiBytes,
    ]))->toThrow(ValidationException::class);

    $existing = Keuangan::factory()->for($user)->create();
    $updateAi = app(UpdateKeuanganAction::class);
    expect(fn () => $updateAi->validatePayload([
        'keuangan_id' => $existing->id,
        'expected_record_hash' => ProposalFreshnessGuard::snapshot($existing),
        'jenis' => 'pengeluaran',
        'kategori' => $tooLongKategori,
        'nominal' => '999999999999.995',
        'tanggal' => '2026-10-02',
        'deskripsi' => $tooLongDeskripsiBytes,
    ]))->toThrow(ValidationException::class);

    // Valid exact boundary succeeds
    $this->withToken($token)
        ->postJson(route('api.v1.keuangan.store'), [
            'jenis' => 'pemasukan',
            'kategori' => str_repeat('B', 100),
            'nominal' => '999999999999.99',
            'tanggal' => '2026-10-02',
        ])
        ->assertCreated();
});

test('V-ACT-02 enforces 36,000 raw UTF-8 byte cap on encrypted catatan.isi and 65,535 UTF-8 byte cap on jadwal.notes', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $token = stabilityMobileToken($user);

    $tooLongAscii = str_repeat('a', 36001);
    $tooLongEmoji = str_repeat("\u{1F600}", 9001); // 36,004 bytes
    $exactEmoji = str_repeat("\u{1F600}", 9000);   // 36,000 bytes
    $tooLongNotes = str_repeat("\u{1F600}", 16384); // 65,536 bytes

    foreach ([$tooLongAscii, $tooLongEmoji] as $badIsi) {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');
        $this->actingAs($user, 'web')
            ->post(route('catatan.store'), [
                'judul' => 'Catatan Panjang',
                'isi' => $badIsi,
                'tanggal' => '2026-10-02',
            ])
            ->assertSessionHasErrors(['isi']);

        $this->app['auth']->forgetGuards();
        $this->withToken($token)
            ->postJson(route('api.v1.catatan.store'), [
                'judul' => 'Catatan Panjang',
                'isi' => $badIsi,
                'tanggal' => '2026-10-02',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['isi']);

        $syncCatatan = $this->withToken($token)
            ->postJson(route('api.v1.sync.push'), [
                'operations' => [[
                    'operation_id' => (string) Str::uuid(),
                    'entity_type' => 'catatan',
                    'action' => 'create',
                    'client_uuid' => (string) Str::uuid(),
                    'payload' => [
                        'judul' => 'Catatan Panjang',
                        'isi' => $badIsi,
                        'tanggal' => '2026-10-02',
                    ],
                ]],
            ])
            ->assertOk();
        expect($syncCatatan->json('data.operations.0.status'))->toBe('failed');

        expect(fn () => app(CreateCatatanAction::class)->validatePayload([
            'judul' => 'Catatan Panjang',
            'isi' => $badIsi,
            'tanggal' => '2026-10-02',
            'show_preview' => true,
        ]))->toThrow(ValidationException::class);

        $note = Catatan::create([
            'user_id' => $user->id,
            'judul' => 'Awal',
            'isi' => 'Awal',
            'tanggal' => '2026-10-02',
        ]);
        expect(fn () => app(UpdateCatatanAction::class)->validatePayload([
            'catatan_id' => $note->id,
            'judul' => 'Awal',
            'isi' => $badIsi,
            'tanggal' => '2026-10-02',
            'show_preview' => true,
            'expected_record_hash' => ProposalFreshnessGuard::snapshot($note),
        ]))->toThrow(ValidationException::class);
    }

    // Exact 36,000 UTF-8 bytes fits safely inside MySQL TEXT (65,535 bytes) after encryption
    $createdCatatanId = $this->withToken($token)
        ->postJson(route('api.v1.catatan.store'), [
            'judul' => 'Pas 36KB',
            'isi' => $exactEmoji,
            'tanggal' => '2026-10-02',
        ])
        ->assertCreated()
        ->json('data.id');
    $savedNote = Catatan::findOrFail($createdCatatanId);
    expect(strlen((string) $savedNote->getRawOriginal('isi')))->toBeLessThanOrEqual(65535);

    // Jadwal notes > 65,535 UTF-8 bytes rejected on API & Sync
    $this->withToken($token)
        ->postJson(route('api.v1.jadwal.store'), [
            'title' => 'Jadwal Panjang',
            'type' => 'personal',
            'start_at' => '2026-10-03 09:00:00',
            'end_at' => '2026-10-03 10:00:00',
            'notes' => $tooLongNotes,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['notes']);

    $syncJadwal = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => (string) Str::uuid(),
                'entity_type' => 'jadwal',
                'action' => 'create',
                'client_uuid' => (string) Str::uuid(),
                'payload' => [
                    'title' => 'Jadwal Panjang',
                    'type' => 'personal',
                    'start_at' => '2026-10-03 09:00:00',
                    'end_at' => '2026-10-03 10:00:00',
                    'notes' => $tooLongNotes,
                ],
            ]],
        ])
        ->assertOk();
    expect($syncJadwal->json('data.operations.0.status'))->toBe('failed');
});

// ---------------------------------------------------------------------------
// V-ACT-07: Inline Matkul creation in Jadwal
// ---------------------------------------------------------------------------

test('V-ACT-07 inline matkul creation succeeds without optional fields and handles duplicate kode safely', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $otherUser = User::factory()->create(['email_verified_at' => now()]);

    // 1. Create jadwal with matkul_create=1 and omitted matkul_kode / matkul_semester
    $this->actingAs($user)
        ->post(route('jadwal.store'), [
            'jenis' => 'kuliah',
            'tanggal_mulai' => '2026-10-05',
            'tanggal_selesai' => '2026-10-05',
            'matkul_create' => '1',
            'matkul_nama' => 'Kalkulus Lanjut',
        ])
        ->assertRedirect(route('jadwal.index'));

    $firstMatkul = Matkul::where('user_id', $user->id)->firstOrFail();
    expect($firstMatkul->nama)->toBe('Kalkulus Lanjut');
    expect($firstMatkul->kode)->not->toBeEmpty();
    expect(strlen($firstMatkul->kode))->toBeLessThanOrEqual(20);
    expect($firstMatkul->semester)->toBe(1);
    expect($firstMatkul->kelas)->toBe('');
    expect($firstMatkul->dosen)->toBe('');
    expect($firstMatkul->hari)->toBe('');
    expect($firstMatkul->jam_mulai)->toBe('');
    expect($firstMatkul->jam_selesai)->toBe('');
    expect($firstMatkul->ruangan)->toBe('');
    expect($firstMatkul->catatan)->toBe('');

    $jadwal = Jadwal::where('user_id', $user->id)->firstOrFail();
    expect($jadwal->matkul_id_list)->toContain((string) $firstMatkul->id);

    // 2. Second inline matkul with same nama and omitted kode gets a distinct kode
    $this->actingAs($user)
        ->post(route('jadwal.store'), [
            'jenis' => 'kuliah',
            'tanggal_mulai' => '2026-10-06',
            'tanggal_selesai' => '2026-10-06',
            'matkul_create' => '1',
            'matkul_nama' => 'Kalkulus Lanjut',
        ])
        ->assertRedirect(route('jadwal.index'));

    $matkuls = Matkul::where('user_id', $user->id)->orderBy('id')->get();
    expect($matkuls)->toHaveCount(2);
    expect($matkuls[1]->kode)->not->toBe($matkuls[0]->kode);

    // 3. Duplicate explicit kode (including case-insensitive) returns validation error, not 500
    $this->actingAs($user)
        ->post(route('jadwal.store'), [
            'jenis' => 'kuliah',
            'tanggal_mulai' => '2026-10-07',
            'tanggal_selesai' => '2026-10-07',
            'matkul_create' => '1',
            'matkul_nama' => 'Struktur Data',
            'matkul_kode' => 'IFK201',
        ])
        ->assertRedirect(route('jadwal.index'));

    $this->actingAs($user)
        ->post(route('jadwal.store'), [
            'jenis' => 'kuliah',
            'tanggal_mulai' => '2026-10-08',
            'tanggal_selesai' => '2026-10-08',
            'matkul_create' => '1',
            'matkul_nama' => 'Struktur Data 2',
            'matkul_kode' => 'ifk201',
        ])
        ->assertSessionHasErrors(['matkul_kode']);

    // 4. Another user can still use the same kode
    $this->actingAs($otherUser)
        ->post(route('jadwal.store'), [
            'jenis' => 'kuliah',
            'tanggal_mulai' => '2026-10-08',
            'tanggal_selesai' => '2026-10-08',
            'matkul_create' => '1',
            'matkul_nama' => 'Struktur Data',
            'matkul_kode' => 'IFK201',
        ])
        ->assertRedirect(route('jadwal.index'));
});

// ---------------------------------------------------------------------------
// V-LAT-01 & V-LAT-03: Docker phpredis & AI queue workers
// ---------------------------------------------------------------------------

test('V-LAT-03 Dockerfile installs and enables phpredis extension', function () {
    $dockerfile = file_get_contents(base_path('Dockerfile'));

    expect($dockerfile)->toContain('pecl install')
        ->toContain('redis')
        ->toContain('docker-php-ext-enable redis')
        ->toContain('php -m');
});

test('V-LAT-01 compose files, deploy script, and hosting_guide configure dedicated ai:work worker', function () {
    $devCompose = file_get_contents(base_path('docker-compose.yml'));
    $prodCompose = file_get_contents(base_path('docker/production/compose.yml'));
    $deployPy = file_get_contents(base_path('docker/production/polylife-deploy.py'));
    $hostingGuide = file_get_contents(base_path('hosting_guide.md'));

    foreach ([$devCompose, $prodCompose, $hostingGuide] as $content) {
        expect($content)->toContain('ai-worker:')
            ->toContain('php artisan ai:work --ai-only')
            ->toContain('stop_grace_period: 1020s');
    }

    expect($deployPy)->toContain("'ai-worker'");
});

test('V-LAT-01 WorkAiQueue forwards production flags safely and omits --max-time on local queue:listen', function () {
    Queue::fake();

    $recorded = [];
    $fakeWork = new class($recorded) extends \Illuminate\Console\Command {
        protected $signature = 'queue:work {connection?} {--queue=} {--tries=} {--timeout=} {--sleep=} {--max-time=} {--once}';

        public function __construct(private array &$recorded)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->recorded[] = ['queue:work', $this->options()];

            return self::SUCCESS;
        }
    };
    $fakeListen = new class($recorded) extends \Illuminate\Console\Command {
        protected $signature = 'queue:listen {connection?} {--queue=} {--tries=} {--timeout=} {--sleep=}';

        public function __construct(private array &$recorded)
        {
            parent::__construct();
        }

        public function handle(): int
        {
            $this->recorded[] = ['queue:listen', $this->options()];

            return self::SUCCESS;
        }
    };

    $kernel = $this->app->make(\Illuminate\Contracts\Console\Kernel::class);
    $kernel->registerCommand($fakeWork);
    $kernel->registerCommand($fakeListen);

    $originalEnv = app()->environment();
    app()->detectEnvironment(fn () => 'production');
    config(['services.ai_queue_connection' => 'database']);

    $exitProd = Artisan::call('ai:work', [
        '--ai-only' => true,
        '--sleep' => '1',
        '--max-time' => '3600',
    ]);
    expect($exitProd)->toBe(0);
    expect($recorded)->toHaveCount(1);
    expect($recorded[0][0])->toBe('queue:work');
    expect($recorded[0][1]['queue'])->toBe('ai-fast,ai-compute,ai-heavy');
    expect((int) $recorded[0][1]['timeout'])->toBe(990);
    expect((int) $recorded[0][1]['tries'])->toBe(1);
    expect((int) $recorded[0][1]['sleep'])->toBe(1);
    expect((int) $recorded[0][1]['max-time'])->toBe(3600);

    app()->detectEnvironment(fn () => 'local');
    $exitLocal = Artisan::call('ai:work', [
        '--ai-only' => true,
        '--max-time' => '3600',
    ]);
    expect($exitLocal)->toBe(0);
    expect($recorded)->toHaveCount(2);
    expect($recorded[1][0])->toBe('queue:listen');

    app()->detectEnvironment(fn () => $originalEnv);
});

// ---------------------------------------------------------------------------
// V-LAT-09 (Backend): SyncController non-caching failures, self-heal, idempotency
// ---------------------------------------------------------------------------

test('V-LAT-09 failed sync operations are not cached permanently and allow fixed retries with same operation_id', function () {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $token = stabilityMobileToken($user);
    $operationId = (string) Str::uuid();
    $clientUuid = (string) Str::uuid();

    // 1. Invalid create (empty isi) returns non-retryable failed status without inserting SyncOperation
    $first = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => $operationId,
                'entity_type' => 'catatan',
                'action' => 'create',
                'client_uuid' => $clientUuid,
                'payload' => [
                    'judul' => 'Tanpa isi',
                    'isi' => '',
                    'tanggal' => '2026-10-02',
                ],
            ]],
        ])
        ->assertOk();

    expect($first->json('data.operations.0.status'))->toBe('failed');
    expect($first->json('data.operations.0.retryable'))->toBeFalse();
    expect($first->json('data.operations.0.error.code'))->toBe('validation_failed');
    expect(SyncOperation::where('user_id', $user->id)->where('operation_uuid', $operationId)->count())->toBe(0);

    // 2. Retrying SAME operation_id with fixed payload succeeds
    $second = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => $operationId,
                'entity_type' => 'catatan',
                'action' => 'create',
                'client_uuid' => $clientUuid,
                'payload' => [
                    'judul' => 'Sudah diperbaiki',
                    'isi' => 'Isi sekarang terisi.',
                    'tanggal' => '2026-10-02',
                ],
            ]],
        ])
        ->assertOk();

    expect($second->json('data.operations.0.status'))->toBe('synced');
    expect(Catatan::where('user_id', $user->id)->count())->toBe(1);
    expect(SyncOperation::where('user_id', $user->id)->where('operation_uuid', $operationId)->where('status', 'synced')->count())->toBe(1);

    // 3. Replaying committed operation_id remains idempotent
    $replay = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => $operationId,
                'entity_type' => 'catatan',
                'action' => 'create',
                'client_uuid' => $clientUuid,
                'payload' => [
                    'judul' => 'Sudah diperbaiki',
                    'isi' => 'Isi sekarang terisi.',
                    'tanggal' => '2026-10-02',
                ],
            ]],
        ])
        ->assertOk();
    expect($replay->json('data.operations.0.status'))->toBe('synced');
    expect(Catatan::where('user_id', $user->id)->count())->toBe(1);

    // 4. Legacy pre-existing 'failed' SyncOperation row self-heals on retry
    $legacyOpId = (string) Str::uuid();
    $legacyClientUuid = (string) Str::uuid();
    SyncOperation::create([
        'user_id' => $user->id,
        'operation_uuid' => $legacyOpId,
        'entity_type' => 'catatan',
        'action' => 'create',
        'status' => 'failed',
        'response_json' => ['operation_id' => $legacyOpId, 'status' => 'failed'],
        'error_json' => ['message' => 'Legacy failed'],
    ]);

    $healed = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => $legacyOpId,
                'entity_type' => 'catatan',
                'action' => 'create',
                'client_uuid' => $legacyClientUuid,
                'payload' => [
                    'judul' => 'Legacy healed',
                    'isi' => 'Berhasil dipulihkan',
                    'tanggal' => '2026-10-02',
                ],
            ]],
        ])
        ->assertOk();
    expect($healed->json('data.operations.0.status'))->toBe('synced');

    // 5. Deleting an already-trashed record with stale base_server_version is idempotent (not conflict)
    $catatan = Catatan::create([
        'user_id' => $user->id,
        'judul' => 'Akan dihapus',
        'isi' => 'Isi',
        'tanggal' => '2026-10-02',
    ]);
    $staleVersion = (int) $catatan->server_version;
    $catatan->delete();

    $deleteReplay = $this->withToken($token)
        ->postJson(route('api.v1.sync.push'), [
            'operations' => [[
                'operation_id' => (string) Str::uuid(),
                'entity_type' => 'catatan',
                'action' => 'delete',
                'client_uuid' => $catatan->sync_uuid,
                'server_id' => $catatan->id,
                'base_server_version' => $staleVersion,
            ]],
        ])
        ->assertOk();
    expect($deleteReplay->json('data.operations.0.status'))->toBe('synced');
});
