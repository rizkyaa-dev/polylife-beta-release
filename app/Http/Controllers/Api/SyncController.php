<?php

namespace App\Http\Controllers\Api;

use App\Actions\Catatan\DeleteCatatanAction;
use App\Http\Controllers\Controller;
use App\Http\Resources\Api\CatatanResource;
use App\Http\Resources\Api\JadwalResource;
use App\Http\Resources\Api\KeuanganResource;
use App\Http\Resources\Api\ReminderItemResource;
use App\Http\Resources\Api\TodolistResource;
use App\Models\Catatan;
use App\Models\CatatanDeletion;
use App\Models\Jadwal;
use App\Models\Keuangan;
use App\Models\Reminder;
use App\Models\SyncOperation;
use App\Models\Todolist;
use App\Models\User;
use App\Services\Jadwal\KuliahScheduleService;
use App\Services\Reminder\ReminderPayloadService;
use App\Services\Reminder\TodolistReminderService;
use App\Services\Sync\SyncPullCursor;
use App\Support\Time\WorkspaceClock;
use App\Support\Validation\WorkspacePayloadLimits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SyncController extends Controller
{
    private const MAX_PUSH_OPERATIONS = 50;

    /**
     * @var array<string, class-string<Model>>
     */
    private array $models = [
        'catatan' => Catatan::class,
        'todolist' => Todolist::class,
        'jadwal' => Jadwal::class,
        'keuangan' => Keuangan::class,
        'reminder' => Reminder::class,
    ];

    public function __construct(
        private readonly KuliahScheduleService $kuliahScheduleService,
        private readonly ReminderPayloadService $reminderPayloadService,
        private readonly TodolistReminderService $todolistReminderService,
        private readonly DeleteCatatanAction $deleteCatatan,
    ) {}

    public function push(Request $request): JsonResponse
    {
        $validated = Validator::make($request->all(), [
            'operations' => ['required', 'array', 'max:'.self::MAX_PUSH_OPERATIONS],
            'operations.*.operation_id' => ['required', 'uuid'],
            'operations.*.entity_type' => ['required', Rule::in(array_keys($this->models))],
            'operations.*.action' => ['required', Rule::in(['create', 'update', 'delete', 'restore', 'purge'])],
            'operations.*.client_uuid' => ['required_if:operations.*.action,purge', 'nullable', 'uuid'],
            'operations.*.server_id' => ['nullable', 'integer', 'min:1'],
            'operations.*.base_server_version' => ['nullable', 'integer', 'min:1'],
            'operations.*.payload' => ['nullable', 'array'],
        ])->validate();

        foreach ($validated['operations'] as $index => $operation) {
            if ($operation['action'] === 'purge' && $operation['entity_type'] !== 'catatan') {
                throw ValidationException::withMessages(["operations.$index.action" => 'Hapus permanen hanya untuk catatan.']);
            }
        }

        $results = [];
        foreach ($validated['operations'] as $operation) {
            $results[] = $this->processOperation($request->user()->id, $operation);
        }

        return response()->json([
            'data' => [
                'operations' => $results,
                'server_time' => now()->toIso8601String(),
            ],
        ]);
    }

    public function pull(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        if ($request->hasAny(['lookup_type', 'lookup_uuid'])) {
            return $this->lookupConflict($request, $userId);
        }

        $cursor = SyncPullCursor::read($request->query('cursor'), $request->boolean('replay_boundary'), array_keys($this->models));
        $limit = min(max((int) $request->integer('limit', 0), 0), 1000);
        $hasMore = false;
        $entities = [];

        foreach (array_keys($this->models) as $entityType) {
            $rows = $this->changedRows($entityType, $userId, $cursor, $limit);
            if ($limit && $rows->count() > $limit) {
                $hasMore = true;
                $rows = $rows->take($limit);
            }
            if ($last = $rows->last()) {
                $cursor->advance($entityType, $last->updated_at, $last->id);
            }
            $entities[$entityType] = $this->serializeCollection($entityType, $rows, $userId);
        }

        $data = [
            'cursor' => $cursor->encode($hasMore),
            'entities' => $entities,
        ];
        if ($limit > 0) {
            $data['has_more'] = $hasMore;
        }

        return response()->json([
            'data' => $data,
        ]);
    }

    // A dirty row can predate the workspace cursor. Resolve it independently.
    private function lookupConflict(Request $request, int $userId): JsonResponse
    {
        $lookup = Validator::make($request->query(), [
            'lookup_type' => ['required', Rule::in(array_keys($this->models))],
            'lookup_uuid' => ['required', 'uuid'],
        ])->validate();
        $type = $lookup['lookup_type'];
        $uuid = $lookup['lookup_uuid'];
        $record = $this->models[$type]::withTrashed()->where('user_id', $userId)->where('sync_uuid', $uuid)->first();
        if (! $record && $type === 'catatan') {
            $record = CatatanDeletion::where('user_id', $userId)->where('sync_uuid', $uuid)->first();
        }
        abort_unless($record, 404);
        if ($record instanceof Jadwal || $record instanceof Todolist || $record instanceof Reminder) {
            $record->loadMissing('user.profile');
        }

        return response()->json(['data' => ['record' => $this->serializeRecord($type, $record)]]);
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function processOperation(int $userId, array $operation): array
    {
        $existing = SyncOperation::query()
            ->where('user_id', $userId)
            ->where('operation_uuid', $operation['operation_id'])
            ->first();

        if ($existing && $existing->status === 'synced') {
            return $this->replay($existing, $operation);
        }

        try {
            return DB::transaction(function () use ($userId, $operation, $existing): array {
                if ($existing) {
                    SyncOperation::query()
                        ->where('user_id', $userId)
                        ->where('operation_uuid', $operation['operation_id'])
                        ->where('status', '!=', 'synced')
                        ->delete();
                }

                $result = $this->applyOperation($userId, $operation);

                if (($result['status'] ?? null) === 'synced') {
                    SyncOperation::query()->create([
                        'user_id' => $userId,
                        'operation_uuid' => $operation['operation_id'],
                        'entity_type' => $operation['entity_type'],
                        'entity_id' => $result['server_id'] ?? null,
                        'action' => $operation['action'],
                        'status' => 'synced',
                        'response_json' => $result,
                        'error_json' => null,
                    ]);
                }

                return $result;
            });
        } catch (ValidationException $exception) {
            return $this->failedResult(
                $operation,
                $exception->validator->errors()->first() ?: 'Payload operasi sync tidak valid.',
                status: 'failed',
                retryable: false,
                code: 'validation_failed',
                fields: $exception->errors(),
            );
        } catch (UniqueConstraintViolationException $exception) {
            $committed = SyncOperation::query()
                ->where('user_id', $userId)
                ->where('operation_uuid', $operation['operation_id'])
                ->where('status', 'synced')
                ->first();

            if ($committed) {
                return $this->replay($committed, $operation);
            }

            if (($operation['action'] ?? null) === 'create' && ! empty($operation['client_uuid'])) {
                $existingRecord = $this->findByClientUuid(
                    (string) $operation['entity_type'],
                    $userId,
                    (string) $operation['client_uuid']
                );
                if ($existingRecord) {
                    return $this->existingCreate($operation, $existingRecord);
                }
            }

            report($exception);

            return $this->failedResult(
                $operation,
                'Operasi sync mengalami konflik konkuren. Silakan coba lagi.',
                status: 'failed',
                retryable: true,
                code: 'server_error',
            );
        } catch (\Throwable $exception) {
            report($exception);

            return $this->failedResult(
                $operation,
                'Operasi sync gagal diproses.',
                status: 'failed',
                retryable: true,
                code: 'server_error',
            );
        }
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function applyOperation(int $userId, array $operation): array
    {
        $entityType = (string) $operation['entity_type'];
        $action = (string) $operation['action'];
        $clientUuid = $operation['client_uuid'] ?? null;
        $payload = is_array($operation['payload'] ?? null) ? $operation['payload'] : [];

        if ($action === 'create') {
            if (! is_string($clientUuid) || trim($clientUuid) === '') {
                return $this->failedResult(
                    $operation,
                    'client_uuid wajib diisi untuk create.',
                    status: 'failed',
                    retryable: false,
                    code: 'validation_failed',
                );
            }

            $existing = $this->findByClientUuid($entityType, $userId, $clientUuid);
            if ($existing) {
                return $this->existingCreate($operation, $existing);
            }
            if ($entityType === 'catatan') {
                $deleted = CatatanDeletion::where('user_id', $userId)->where('sync_uuid', $clientUuid)->first();
                if ($deleted) {
                    return $this->conflict($operation, $deleted);
                }
            }

            $record = $this->createRecord($entityType, $userId, $clientUuid, $payload);

            return $this->successResult($operation, $record);
        }

        $record = $this->findTargetRecord($entityType, $userId, $operation);
        if ($action === 'purge') {
            if ($record && $record->sync_uuid !== $clientUuid) {
                return $this->failedResult($operation, 'Identitas catatan berubah.', retryable: false);
            }
            if (! $record) {
                $deleted = CatatanDeletion::where('user_id', $userId)->where('sync_uuid', $clientUuid)->first();
                if ($deleted) {
                    return $this->successResult($operation, $deleted);
                }
            }
        }
        if (! $record) {
            return $this->failedResult(
                $operation,
                'Record target tidak ditemukan.',
                status: 'not_found',
                retryable: false,
                code: 'not_found',
            );
        }

        if ($action === 'delete' && method_exists($record, 'trashed') && $record->trashed()) {
            return $this->successResult($operation, $record);
        }

        if ($action === 'restore' && method_exists($record, 'trashed') && ! $record->trashed()) {
            return $this->successResult($operation, $record);
        }

        $baseVersion = $operation['base_server_version'] ?? null;
        if ($baseVersion !== null && (int) $baseVersion !== (int) ($record->server_version ?? 1)) {
            return $this->conflict($operation, $record);
        }

        if ($action === 'purge' && $record instanceof Catatan) {
            ($this->deleteCatatan)($record);
            $deleted = CatatanDeletion::where('user_id', $userId)->findOrFail($record->id);

            return $this->successResult($operation, $deleted);
        }

        if ($action === 'delete') {
            if (method_exists($record, 'trashed') && ! $record->trashed()) {
                $record->delete();
                $record = $this->findTargetRecord($entityType, $userId, [
                    'server_id' => $record->id,
                ]) ?? $record;
            }

            return $this->successResult($operation, $record);
        }

        if ($action === 'restore') {
            if (method_exists($record, 'restore') && method_exists($record, 'trashed') && $record->trashed()) {
                $record->restore();
            }

            return $this->successResult($operation, $record->fresh() ?? $record);
        }

        $updated = $this->updateRecord($entityType, $record, $payload);

        return $this->successResult($operation, $updated);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createRecord(string $entityType, int $userId, string $clientUuid, array $payload): Model
    {
        return match ($entityType) {
            'catatan' => $this->createCatatan($userId, $clientUuid, $payload),
            'keuangan' => Keuangan::query()->create([
                'user_id' => $userId,
                'sync_uuid' => $clientUuid,
                ...$this->validatedKeuanganPayload($payload),
            ]),
            'todolist' => $this->saveTodolist(null, $userId, $clientUuid, $payload),
            'jadwal' => $this->saveJadwal(null, $userId, $clientUuid, $payload),
            'reminder' => $this->saveReminder(null, $userId, $clientUuid, $payload),
            default => abort(422, 'Entity sync tidak valid.'),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateRecord(string $entityType, Model $record, array $payload): Model
    {
        return match ($entityType) {
            'catatan' => $this->updateCatatan($record, $payload),
            'keuangan' => $this->updateKeuangan($record, $payload),
            'todolist' => $this->saveTodolist($record, (int) $record->user_id, (string) $record->sync_uuid, $payload),
            'jadwal' => $this->saveJadwal($record, (int) $record->user_id, (string) $record->sync_uuid, $payload),
            'reminder' => $this->saveReminder($record, (int) $record->user_id, (string) $record->sync_uuid, $payload),
            default => abort(422, 'Entity sync tidak valid.'),
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createCatatan(int $userId, string $clientUuid, array $payload): Catatan
    {
        $validated = $this->validatePayload('catatan', $payload);

        return Catatan::query()->create([
            'user_id' => $userId,
            'sync_uuid' => $clientUuid,
            'judul' => trim((string) $validated['judul']),
            'isi' => (string) $validated['isi'],
            'preview_isi' => Catatan::makePreviewIsi((string) $validated['isi']),
            'show_preview' => (bool) ($validated['show_preview'] ?? false),
            'tanggal' => $validated['tanggal'],
            'status_sampah' => (bool) ($validated['status_sampah'] ?? false),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateCatatan(Model $record, array $payload): Model
    {
        $validated = $this->validatePayload('catatan', $payload);
        $record->update([
            'judul' => trim((string) $validated['judul']),
            'isi' => (string) $validated['isi'],
            'preview_isi' => Catatan::makePreviewIsi((string) $validated['isi']),
            'show_preview' => (bool) ($validated['show_preview'] ?? false),
            'tanggal' => $validated['tanggal'],
            'status_sampah' => (bool) ($validated['status_sampah'] ?? false),
        ]);

        return $record->fresh() ?? $record;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function updateKeuangan(Model $record, array $payload): Model
    {
        $record->update($this->validatedKeuanganPayload($payload));

        return $record->fresh() ?? $record;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveTodolist(?Model $record, int $userId, string $clientUuid, array $payload): Todolist
    {
        $validated = $this->validatePayload('todolist', $payload);
        $todolist = $record instanceof Todolist
            ? $record
            : new Todolist(['user_id' => $userId, 'sync_uuid' => $clientUuid]);

        $todolist->fill([
            'user_id' => $userId,
            'sync_uuid' => $clientUuid,
            'nama_item' => trim((string) $validated['nama_item']),
            'status' => (bool) ($validated['status'] ?? false),
        ]);
        $todolist->save();

        $this->todolistReminderService->sync(
            $todolist,
            $userId,
            (bool) ($validated['reminder_enabled'] ?? false),
            $validated['reminder_date'] ?? null,
            $validated['reminder_time'] ?? null
        );

        return $todolist->fresh(['reminders']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveJadwal(?Model $record, int $userId, string $clientUuid, array $payload): Jadwal
    {
        $validated = $this->validatePayload('jadwal', $payload);
        $clock = app(WorkspaceClock::class);
        $owner = User::query()->with('profile')->find($userId);
        $startAt = $clock->parseInputToWallClock((string) $validated['start_at'], $owner);
        $endAt = $clock->parseInputToWallClock((string) $validated['end_at'], $owner);
        $jadwal = $record instanceof Jadwal
            ? $record
            : new Jadwal(['user_id' => $userId, 'sync_uuid' => $clientUuid]);

        $jadwal->fill([
            'user_id' => $userId,
            'sync_uuid' => $clientUuid,
            'matkul_id_list' => $record instanceof Jadwal ? $record->matkul_id_list : null,
            'jenis' => $this->typeToJenis((string) $validated['type']),
            'tanggal_mulai' => $startAt->toDateString(),
            'tanggal_selesai' => $endAt->toDateString(),
            'semester' => $record instanceof Jadwal ? $record->semester : null,
            'catatan_tambahan' => $this->nullableText($validated['notes'] ?? null),
            'title' => trim((string) $validated['title']),
            'location' => $this->nullableText($validated['location'] ?? null),
            'start_time' => $startAt->format('H:i:s'),
            'end_time' => $endAt->format('H:i:s'),
            'is_completed' => (bool) ($validated['completed'] ?? false),
        ]);
        $jadwal->save();
        $fresh = $jadwal->fresh() ?? $jadwal;

        return $fresh;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function saveReminder(?Model $record, int $userId, string $clientUuid, array $payload): Reminder
    {
        $validated = $this->validatePayload('reminder', $payload);
        $input = $payload;
        $built = $this->reminderPayloadService->build($userId, $validated, $input, $record instanceof Reminder ? $record : null);
        $built['sync_uuid'] = $clientUuid;
        if ($record instanceof Reminder) {
            $record->update($built);
            $reminder = $record;
        } else {
            $reminder = Reminder::query()->create($built);
        }

        return $reminder->fresh(['todolist', 'tugas', 'jadwal', 'kegiatan']);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validatedKeuanganPayload(array $payload): array
    {
        $validated = $this->validatePayload('keuangan', $payload);

        return [
            'jenis' => $validated['jenis'],
            'kategori' => trim((string) $validated['kategori']),
            'deskripsi' => $this->nullableText($validated['deskripsi'] ?? null),
            'nominal' => $validated['nominal'],
            'tanggal' => $validated['tanggal'],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function validatePayload(string $entityType, array $payload): array
    {
        $rules = match ($entityType) {
            'catatan' => [
                'judul' => ['required', 'string', 'max:180'],
                'isi' => WorkspacePayloadLimits::catatanIsiRules(),
                'tanggal' => ['required', 'date'],
                'show_preview' => ['nullable', 'boolean'],
                'status_sampah' => ['nullable', 'boolean'],
            ],
            'keuangan' => [
                'jenis' => ['required', 'in:pemasukan,pengeluaran'],
                'kategori' => WorkspacePayloadLimits::keuanganKategoriRules(),
                'deskripsi' => WorkspacePayloadLimits::mysqlTextRules(),
                'nominal' => WorkspacePayloadLimits::keuanganNominalRules(),
                'tanggal' => ['required', 'date'],
            ],
            'todolist' => [
                'nama_item' => ['required', 'string', 'max:150'],
                'status' => ['nullable', 'boolean'],
                'reminder_enabled' => ['nullable', 'boolean'],
                'reminder_date' => ['nullable', 'date'],
                'reminder_time' => ['nullable', 'date_format:H:i'],
            ],
            'jadwal' => [
                'title' => ['required', 'string', 'max:180'],
                'type' => ['required', 'string', 'in:kuliah,tugas,ujian,rapat,personal'],
                'start_at' => ['required', 'date', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31 23:59:59'],
                'end_at' => ['required', 'date', 'after:start_at', 'before_or_equal:2100-12-31 23:59:59'],
                'location' => ['nullable', 'string', 'max:180'],
                'notes' => WorkspacePayloadLimits::mysqlTextRules(),
                'completed' => ['nullable', 'boolean'],
            ],
            'reminder' => [
                'reminder_target' => ['required', Rule::in(['todolist', 'tugas', 'jadwal', 'kegiatan'])],
                'todolist_id' => ['nullable', 'integer', 'exists:todolists,id'],
                'tugas_id' => ['nullable', 'integer', 'exists:tugas,id'],
                'jadwal_id' => ['nullable', 'integer', 'exists:jadwals,id'],
                'kegiatan_id' => ['nullable', 'integer', 'exists:kegiatans,id'],
                'waktu_reminder' => ['required', 'date'],
                'aktif' => ['nullable', 'boolean'],
            ],
            default => abort(422, 'Entity sync tidak valid.'),
        };

        $validator = Validator::make($payload, $rules);

        if ($entityType === 'jadwal') {
            $validator->after(function ($validator) use ($payload): void {
                if ($validator->errors()->hasAny(['start_at', 'end_at'])) {
                    return;
                }

                $startAt = Carbon::parse((string) $payload['start_at'])->startOfDay();
                $endAt = Carbon::parse((string) $payload['end_at'])->startOfDay();

                if ($startAt->diffInDays($endAt) > KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS) {
                    $validator->errors()->add(
                        'end_at',
                        'Rentang tanggal jadwal maksimal '.KuliahScheduleService::MAX_SCHEDULE_SPAN_DAYS.' hari.'
                    );
                }
            });
        }

        return $validator->validate();
    }

    private function findTargetRecord(string $entityType, int $userId, array $operation): ?Model
    {
        $query = $this->baseEntityQuery($entityType, $userId);

        if (! empty($operation['server_id'])) {
            return (clone $query)->where('id', $operation['server_id'])->first();
        }

        if (! empty($operation['client_uuid'])) {
            return (clone $query)->where('sync_uuid', $operation['client_uuid'])->first();
        }

        return null;
    }

    private function findByClientUuid(string $entityType, int $userId, string $clientUuid): ?Model
    {
        return $this->baseEntityQuery($entityType, $userId)
            ->where('sync_uuid', $clientUuid)
            ->first();
    }

    private function baseEntityQuery(string $entityType, int $userId)
    {
        $class = $this->models[$entityType] ?? null;
        if (! $class) {
            abort(422, 'Entity sync tidak valid.');
        }

        return $class::query()
            ->withTrashed()
            ->where('user_id', $userId)
            ->lockForUpdate();
    }

    private function changedRows(string $entityType, int $userId, SyncPullCursor $cursor, int $limit): Collection
    {
        $class = $this->models[$entityType];
        $query = $class::query()->withTrashed()->where('user_id', $userId);
        if ($entityType === 'todolist') {
            $query->with('reminders');
        } elseif ($entityType === 'reminder') {
            $query->with(['todolist', 'tugas', 'jadwal', 'kegiatan']);
        }

        $cursor->apply($query, $entityType);
        $rows = $query->when($limit, fn ($q) => $q->limit($limit + 1))->get();
        if ($entityType !== 'catatan') {
            return $rows;
        }

        // Both streams use the original note ID and the same keyset. Bound
        // each indexed scan before merging so the limit applies to both.
        $deleted = CatatanDeletion::where('user_id', $userId);
        $cursor->apply($deleted, $entityType);
        $purges = $deleted->when($limit, fn ($q) => $q->limit($limit + 1))->get();
        if ($purges->isEmpty()) {
            return $rows;
        }

        return $rows->toBase()->concat($purges)->keyBy('id')
            ->sortBy([['updated_at', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function serializeCollection(string $entityType, iterable $rows, ?int $userId = null): array
    {
        $matkulPreloaded = false;
        $resolvedUserId = $userId ?? (int) request()->user()->id;
        if ($entityType === 'jadwal') {
            $this->kuliahScheduleService->appendMatkulDetailsForUser($rows, $resolvedUserId);
            $matkulPreloaded = true;
        }

        $owner = in_array($entityType, ['jadwal', 'todolist', 'reminder'], true)
            ? User::query()->with('profile')->find($resolvedUserId)
            : null;

        return collect($rows)
            ->map(function (Model $row) use ($entityType, $matkulPreloaded, $owner): array {
                if ($owner !== null && ! ($row instanceof CatatanDeletion) && ! $row->relationLoaded('user')) {
                    $row->setRelation('user', $owner);
                }

                return $this->serializeRecord($entityType, $row, $matkulPreloaded);
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRecord(string $entityType, Model $record, bool $matkulPreloaded = false): array
    {
        if ($record instanceof CatatanDeletion) {
            return $record->syncRecord();
        }

        if (in_array($entityType, ['jadwal', 'todolist', 'reminder'], true) && ! $record->relationLoaded('user')) {
            $record->loadMissing('user.profile');
        }

        if (! $matkulPreloaded && $entityType === 'jadwal' && $record instanceof Jadwal) {
            $this->kuliahScheduleService->appendMatkulDetailsForUser([$record], (int) $record->user_id);
        }

        return match ($entityType) {
            'catatan' => (new CatatanResource($record))->resolve(),
            'todolist' => (new TodolistResource($record->loadMissing('reminders')))->resolve(),
            'jadwal' => (new JadwalResource($record))->resolve(),
            'keuangan' => (new KeuanganResource($record))->resolve(),
            'reminder' => (new ReminderItemResource($record->loadMissing(['todolist', 'tugas', 'jadwal', 'kegiatan'])))->resolve(),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $operation
     * @return array<string, mixed>
     */
    private function successResult(array $operation, Model $record): array
    {
        return [
            'operation_id' => $operation['operation_id'],
            'entity_type' => $operation['entity_type'],
            'status' => 'synced',
            'server_id' => (int) $record->id,
            'client_uuid' => (string) $record->sync_uuid,
            'server_version' => (int) ($record->server_version ?? 1),
            'record' => $this->serializeRecord((string) $operation['entity_type'], $record),
        ];
    }

    /**
     * @param  array<string, mixed>  $operation
     * @param  array<string, list<string>>|null  $fields
     * @return array<string, mixed>
     */
    private function failedResult(
        array $operation,
        string $message,
        string $status = 'failed',
        bool $retryable = true,
        string $code = 'sync_failed',
        ?array $fields = null,
    ): array {
        $error = [
            'code' => $code,
            'message' => $message,
        ];
        if ($fields !== null && $fields !== []) {
            $error['fields'] = $fields;
        }

        return [
            'operation_id' => $operation['operation_id'],
            'entity_type' => $operation['entity_type'],
            'status' => $status,
            'retryable' => $retryable,
            'error' => $error,
        ];
    }

    private function replay(SyncOperation $receipt, array $operation): array
    {
        if ($response = $receipt->response_json) {
            return $response;
        }
        if ($receipt->entity_type === 'catatan') {
            $deleted = CatatanDeletion::where('user_id', $receipt->user_id)->findOrFail($receipt->entity_id);

            return $this->successResult($operation, $deleted);
        }

        return ['operation_id' => $operation['operation_id'], 'entity_type' => $receipt->entity_type, 'status' => 'synced'];
    }

    private function existingCreate(array $operation, Model $existing): array
    {
        // Same operation ID is a replay. A new operation ID with the same
        // draft UUID can represent an edit made after a lost acknowledgement.
        if ($existing instanceof Catatan) {
            $payload = $this->validatePayload('catatan', $operation['payload'] ?? []);
            if ($existing->trashed() || $existing->judul !== trim($payload['judul'])
                || $existing->isi !== $payload['isi'] || $existing->tanggal->toDateString() !== $payload['tanggal']
                || $existing->status_sampah !== (bool) ($payload['status_sampah'] ?? false)
                || $existing->show_preview !== (bool) ($payload['show_preview'] ?? false)) {
                return $this->conflict($operation, $existing);
            }
        }

        return $this->successResult($operation, $existing);
    }

    private function conflict(array $operation, Model $record): array
    {
        $result = $this->successResult($operation, $record);
        $result['status'] = 'conflict';
        $result['server_record'] = $result['record'];
        unset($result['record']);
        $result['error'] = ['message' => 'Record sudah berubah di server.'];

        return $result;
    }

    private function typeToJenis(string $type): string
    {
        return match (strtolower(trim($type))) {
            'kuliah' => 'kuliah',
            'tugas' => 'tugas',
            'ujian' => 'ujian',
            'rapat' => 'rapat',
            default => 'personal',
        };
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));

        return $text === '' ? null : $text;
    }
}
