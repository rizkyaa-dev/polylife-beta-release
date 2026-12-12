<?php

use App\Actions\Catatan\DeleteCatatanAction;
use App\Http\Controllers\Api\AuthController;
use App\Models\Catatan;
use App\Models\CatatanDeletion;
use App\Models\Keuangan;
use App\Models\SyncOperation;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->withToken($this->owner->createToken('sync', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken);
    $this->fields = ['judul' => 'Draft', 'isi' => 'Offline edit', 'tanggal' => now()->toDateString()];
});

test('the final cursor never skips a write made between entity scans', function (int $limit) {
    $this->travelTo(now()->startOfSecond());
    $seed = fn () => Catatan::create(['user_id' => $this->owner->id, ...$this->fields]);
    $first = $seed();
    $seed();
    $late = null;
    $armed = true;
    DB::listen(function (QueryExecuted $event) use (&$armed, &$late, $seed) {
        if (! $armed || ! str_contains($event->sql, 'catatan_deletions') || ! str_starts_with($event->sql, 'select')) {
            return;
        }
        $armed = false;
        $this->travel(1)->seconds();
        $late = $seed();
        $this->travel(1)->seconds();
        Keuangan::create(['user_id' => $this->owner->id, 'jenis' => 'pengeluaran',
            'kategori' => 'Test', 'nominal' => 10, 'tanggal' => now()->toDateString()]);
    });
    $pull = fn ($cursor) => $this->getJson(route('api.v1.sync.pull', [
        'limit' => $limit, 'cursor' => $cursor, 'replay_boundary' => 1,
    ]))->assertOk()->json('data');
    $page = $pull(null);
    expect($late)->not->toBeNull()
        ->and($page['entities']['catatan'][0]['id'])->toBe($first->id);
    for ($i = 0; $page['has_more'] && $i < 5; $i++) {
        $page = $pull($page['cursor']);
    }
    expect($page['has_more'])->toBeFalse();
    $next = $pull($page['cursor']);
    $notes = $next['entities']['catatan'];
    for ($i = 0; $next['has_more'] && $i < 5; $i++) {
        $next = $pull($next['cursor']);
        array_push($notes, ...$next['entities']['catatan']);
    }
    expect(array_column($notes, 'id'))->toContain($late->id);
})->with([200, 1]);

test('purging a note is versioned, removes old receipt bodies and replays only a tombstone', function () {
    $push = fn ($op) => $this->postJson(route('api.v1.sync.push'), ['operations' => [$op]])->assertOk()->json('data.operations.0');
    $create = ['operation_id' => (string) Str::uuid(), 'entity_type' => 'catatan',
        'client_uuid' => (string) Str::uuid(), 'action' => 'create', 'payload' => $this->fields];
    $saved = $push($create);
    $note = Catatan::findOrFail($saved['server_id']);
    $note->update(['status_sampah' => true]);
    $purge = ['operation_id' => (string) Str::uuid(), 'entity_type' => 'catatan', 'client_uuid' => $note->sync_uuid,
        'server_id' => $note->id, 'action' => 'purge', 'base_server_version' => $saved['server_version']];
    expect($push($purge)['status'])->toBe('conflict');
    $purge['base_server_version'] = $note->server_version;
    $result = $push($purge);
    expect($result['status'])->toBe('synced')
        ->and($result['record']['purged'])->toBeTrue()
        ->and($result['record'])->not->toHaveKey('isi')
        ->and(Catatan::withTrashed()->find($note->id))->toBeNull()
        ->and(CatatanDeletion::count())->toBe(1)
        ->and(SyncOperation::where('operation_uuid', $create['operation_id'])->firstOrFail()->response_json)->toBeNull()
        ->and($push($create)['record'])->toEqual($result['record'])
        ->and($push($purge))->toEqual($result);
    $retry = $push([...$purge, 'operation_id' => (string) Str::uuid()]);
    expect($retry['record'])->toEqual($result['record']);
});

test('a conflict lookup returns only the owned current row or its tombstone without moving the cursor', function () {
    $note = Catatan::create(['user_id' => $this->owner->id, ...$this->fields]);
    $other = Catatan::create(['user_id' => User::factory()->create()->id, ...$this->fields]);
    $lookup = fn ($uuid) => $this->getJson(route('api.v1.sync.pull', ['lookup_type' => 'catatan', 'lookup_uuid' => $uuid]));
    $lookup($other->sync_uuid)->assertNotFound();
    $lookup($note->sync_uuid)->assertOk()->assertJsonPath('data.record.isi', $this->fields['isi'])->assertJsonMissingPath('data.cursor');
    app(DeleteCatatanAction::class)($note);
    $lookup($note->sync_uuid)->assertOk()->assertJsonPath('data.record.purged', true)->assertJsonMissingPath('data.record.isi');
});

test('a purge cannot act as an update on a different entity or delete another owners note', function () {
    $other = Catatan::create(['user_id' => User::factory()->create()->id, ...$this->fields]);
    $op = ['operation_id' => (string) Str::uuid(), 'client_uuid' => $other->sync_uuid, 'entity_type' => 'catatan', 'action' => 'purge'];
    $this->postJson(route('api.v1.sync.push'), ['operations' => [$op]])->assertOk()->assertJsonPath('data.operations.0.status', 'not_found');
    $op['entity_type'] = 'keuangan';
    $this->postJson(route('api.v1.sync.push'), ['operations' => [$op]])->assertUnprocessable();
    expect($other->fresh())->not->toBeNull();
});
