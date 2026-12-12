<?php

use App\Actions\Catatan\BulkForceDeleteCatatanAction;
use App\Actions\Catatan\DeleteCatatanAction;
use App\Http\Controllers\Api\AuthController;
use App\Models\Catatan;
use App\Models\Todolist;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->withToken($this->owner->createToken('sync', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken);
    $this->note = [
        'operation_id' => (string) Str::uuid(),
        'client_uuid' => (string) Str::uuid(),
        'entity_type' => 'catatan',
        'action' => 'create',
        'payload' => ['judul' => 'Offline', 'isi' => 'Initial body', 'tanggal' => '2026-12-12'],
    ];
});

test('a lost create acknowledgement can be replayed but a different edit is never acknowledged as saved', function () {
    $send = fn ($op) => $this->postJson(route('api.v1.sync.push'), ['operations' => [$op]])->assertOk()->json('data.operations.0');
    $first = $send($this->note);
    expect($first['status'])->toBe('synced');
    expect($send($this->note))->toEqual($first);
    $retry = [...$this->note, 'operation_id' => (string) Str::uuid()];
    expect($send($retry)['status'])->toBe('synced');
    $retry['operation_id'] = (string) Str::uuid();
    $retry['payload']['isi'] = 'New local edit';
    $conflict = $send($retry);
    expect($conflict['status'])->toBe('conflict')
        ->and($conflict['server_record']['isi'])->toBe('Initial body')
        ->and(Catatan::count())->toBe(1);
});

test('a note receipt can be replayed without storing the body in clear text', function () {
    $push = fn () => $this->postJson(route('api.v1.sync.push'), ['operations' => [$this->note]])->assertOk()->json('data.operations.0');
    $first = $push();
    expect($first['record']['isi'])->toBe('Initial body');
    expect(DB::table('sync_operations')->value('response_json'))->not->toContain('Initial body');
    expect($push())->toEqual($first);
});

test('legacy receipt protection is repeatable and preserves the original acknowledgement', function () {
    $push = fn () => $this->postJson(route('api.v1.sync.push'), ['operations' => [$this->note]])->assertOk()->json('data.operations.0');
    $first = $push();
    $receipt = DB::table('sync_operations')->where('operation_uuid', $this->note['operation_id']);
    $receipt->update(['response_json' => json_encode($first, JSON_THROW_ON_ERROR)]);
    Catatan::findOrFail($first['server_id'])->update(['isi' => 'Different body']);
    expect($push())->toEqual($first);
    $this->artisan('sync:protect-note-receipts')->assertSuccessful();
    $protected = $receipt->value('response_json');
    expect($protected)->not->toContain('Initial body');
    $this->artisan('sync:protect-note-receipts')->assertSuccessful();
    expect($receipt->value('response_json'))->toBe($protected);
    expect($push())->toEqual($first);
});

test('permanent note deletion reaches offline clients and invalidates stale receipts', function (string $mode) {
    $this->travelTo(now()->startOfSecond());
    $push = fn ($op) => $this->postJson(route('api.v1.sync.push'), ['operations' => [$op]])->assertOk()->json('data.operations.0');
    $first = $push($this->note);
    $cursor = $this->getJson(route('api.v1.sync.pull'))->assertOk()->json('data.cursor');
    $record = Catatan::findOrFail($first['server_id']);
    $this->travel(2)->seconds();
    $record->update(['status_sampah' => true]);
    $version = $record->server_version;
    $other = Catatan::create(['user_id' => User::factory()->create()->id, ...$this->note['payload']]);
    app(DeleteCatatanAction::class)($other);
    match ($mode) {
        'single' => app(DeleteCatatanAction::class)($record),
        'bulk' => app(BulkForceDeleteCatatanAction::class)(collect([$record])),
        'api' => $this->deleteJson('/api/v1/catatan/'.$record->id.'/force-delete')->assertOk(),
    };
    expect(Catatan::withTrashed()->find($record->id))->toBeNull();
    $rows = $this->getJson(route('api.v1.sync.pull', ['cursor' => $cursor]))->assertOk()->json('data.entities.catatan');
    expect($rows)->toHaveCount(1);
    expect($rows[0]['sync_uuid'])->toBe($record->sync_uuid)
        ->and($rows[0]['server_version'])->toBeGreaterThan($version)
        ->and($rows[0]['deleted_at'])->not->toBeNull()
        ->and($rows[0]['purged'])->toBeTrue()
        ->and(json_encode($rows))->not->toContain('Initial body');
    expect($push($this->note)['record']['purged'])->toBeTrue();
    expect($push([...$this->note, 'operation_id' => (string) Str::uuid()])['status'])->toBe('conflict');
    expect(Catatan::withTrashed()->count())->toBe(0);
})->with(['single', 'bulk', 'api']);

test('limited pulls advance across tied timestamps independently for every entity', function (int $replay) {
    $this->travelTo(now()->startOfSecond());
    $owner = ['user_id' => $this->owner->id];
    $ids = [];
    foreach (range(1, 5) as $i) {
        $ids['catatan'][] = Catatan::create([...$owner, ...$this->note['payload']])->id;
        if ($i < 4) {
            $ids['todolist'][] = Todolist::create([...$owner, 'nama_item' => "Task $i", 'status' => false])->id;
        }
    }
    $this->travel(2)->seconds();
    $ids['catatan'][] = Catatan::create([...$owner, ...$this->note['payload']])->id;
    $cursor = null;
    $actual = ['catatan' => [], 'todolist' => []];
    for ($page = 0; $page < 5; $page++) {
        $data = $this->getJson(route('api.v1.sync.pull', [
            'limit' => 2, 'cursor' => $cursor, 'replay_boundary' => $replay,
        ]))->assertOk()->json('data');
        $cursor = $data['cursor'];
        foreach (array_keys($actual) as $type) {
            expect(count($data['entities'][$type]))->toBeLessThanOrEqual(2);
            array_push($actual[$type], ...array_column($data['entities'][$type], 'id'));
        }
        if (! $data['has_more']) {
            break;
        }
    }
    expect($data['has_more'])->toBeFalse()->and($actual)->toBe($ids)
        ->and($cursor)->toBe(now()->toIso8601String());
})->with([0, 1]);

test('live notes and purges share one page budget with no duplicate IDs', function () {
    $this->travelTo(now()->startOfSecond());
    $notes = collect(range(1, 4))->map(fn () => Catatan::create(['user_id' => $this->owner->id, ...$this->note['payload']]));
    app(BulkForceDeleteCatatanAction::class)(collect([$notes[0], $notes[2]]));
    $load = fn ($cursor) => $this->getJson(route('api.v1.sync.pull', ['cursor' => $cursor, 'limit' => 2]))->assertOk()->json('data');
    $page = $load(null);
    $last = $load($page['cursor']);
    expect($page['has_more'])->toBeTrue()->and($last['has_more'])->toBeFalse();
    $rows = [...$page['entities']['catatan'], ...$last['entities']['catatan']];
    expect(array_column($rows, 'id'))->toBe($notes->pluck('id')->all())
        ->and(array_map(fn ($row) => $row['purged'] ?? false, $rows))->toBe([true, false, true, false]);
});

test('malformed pagination input cannot restart an initial pull', function () {
    foreach (['page1.not-a-page', ['unexpected']] as $cursor) {
        $this->getJson(route('api.v1.sync.pull', ['cursor' => $cursor, 'limit' => 2]))->assertUnprocessable();
    }
});

test('completed tasks keep their due date but silence the reminder through sync and restore it on reopen', function () {
    $payload = ['nama_item' => 'Offline', 'status' => true, 'reminder_enabled' => true,
        'reminder_date' => now()->addDay()->toDateString(), 'reminder_time' => '11:15'];
    $op = [...$this->note, 'entity_type' => 'todolist', 'payload' => $payload];
    $send = fn ($op) => $this->postJson(route('api.v1.sync.push'), ['operations' => [$op]])->assertOk()->json('data.operations.0.record');
    $done = $send($op);
    expect($done['reminder_enabled'])->toBeFalse()->and($done['reminder_at'])->not->toBeNull();
    $open = $send([...$op, 'operation_id' => (string) Str::uuid(), 'action' => 'update',
        'payload' => [...$payload, 'status' => false]]);
    expect($open['reminder_enabled'])->toBeTrue()->and($open['reminder_at'])->toBe($done['reminder_at']);
});
