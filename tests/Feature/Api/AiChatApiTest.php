<?php

use App\Http\Controllers\Api\AuthController;
use App\Jobs\ProcessAiChatRun;
use App\Models\AiChatRun;
use App\Models\AiChatRunStep;
use App\Models\User;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\AiReplyPreview;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\Providers\MockLlmClient;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function aiMobileToken(User $user): string
{
    return $user->createToken('flutter-ai-test', [AuthController::MOBILE_API_ABILITY], now()->addDay())->plainTextToken;
}

test('mobile ai endpoints require a valid mobile token', function () {
    $this->getJson('/api/v1/ai/sessions')->assertUnauthorized();
    $this->getJson('/api/v1/ai/sessions/1')->assertUnauthorized();
    $this->postJson('/api/v1/ai/chat')->assertUnauthorized();
    $this->getJson('/api/v1/ai/runs/1')->assertUnauthorized();
    $this->getJson('/api/v1/ai/runs/1/events')->assertUnauthorized();

    $token = User::factory()->create()->createToken('other', ['other'], now()->addDay())->plainTextToken;
    $this->withToken($token)->getJson('/api/v1/ai/sessions')->assertUnauthorized();
});

test('a mobile turn is queued once and its reply is available in the session history', function () {
    Queue::fake();
    $client = new MockLlmClient;
    $client->queueResponse(new LlmResponse(content: 'Halo dari PolyBot.', toolCalls: []));
    $this->app->instance(LlmClientInterface::class, $client);

    $user = User::factory()->create();
    $this->withToken(aiMobileToken($user));
    $accountEntitlement = fn () => $this->getJson('/api/v1/ai/entitlement')
        ->assertOk()
        ->assertJsonPath('entitlement.plan_code', 'free')
        ->json('entitlement');

    $this->getJson('/api/v1/ai/sessions')->assertOk()->assertExactJson([
        'sessions' => [],
        'entitlement' => $accountEntitlement(),
    ]);

    $payload = ['message' => 'Halo PolyBot', 'request_id' => (string) Str::uuid()];
    $accepted = $this->postJson('/api/v1/ai/chat', $payload)->assertAccepted()->assertJsonPath('status', 'accepted');
    $runId = $accepted->json('run_id');
    $sessionId = $accepted->json('session_id');

    $this->postJson('/api/v1/ai/chat', $payload)->assertAccepted()->assertJsonPath('run_id', $runId);
    Queue::assertPushed(ProcessAiChatRun::class, 1);

    $this->getJson('/api/v1/ai/runs/'.$runId)->assertAccepted()->assertExactJson([
        'status' => 'running', 'run_id' => $runId,
    ]);

    (new ProcessAiChatRun($runId))->handle(app(AiAgentOrchestrator::class));

    $events = $this->get('/api/v1/ai/runs/'.$runId.'/events?include=process')
        ->assertOk()->assertHeader('X-Accel-Buffering', 'no')->streamedContent();
    expect($events)->toStartWith('data: ')->toEndWith("\n\n");
    $event = json_decode(substr($events, 6), true, flags: JSON_THROW_ON_ERROR);
    expect($event['reply'])->toBe('Halo dari PolyBot.')
        ->and($event['status'])->toBe('success')
        ->and($event)->toHaveKey('process')->not->toHaveKey('reply_html');

    $this->getJson('/api/v1/ai/runs/'.$runId)->assertOk()->assertExactJson([
        'status' => 'success', 'run_id' => $runId, 'reply' => 'Halo dari PolyBot.',
        'entitlement' => $accountEntitlement(),
    ]);
    $this->getJson('/api/v1/ai/sessions')->assertOk()
        ->assertJsonPath('sessions.0.id', $sessionId)
        ->assertJsonPath('entitlement', $accountEntitlement());
    $this->getJson('/api/v1/ai/sessions/'.$sessionId)->assertOk()->assertExactJson([
        'messages' => [
            ['role' => 'user', 'content' => 'Halo PolyBot'],
            ['role' => 'assistant', 'content' => 'Halo dari PolyBot.'],
        ],
    ]);

    Auth::forgetGuards();
    $this->withToken(aiMobileToken(User::factory()->create()));
    $this->getJson('/api/v1/ai/sessions')->assertOk()->assertExactJson([
        'sessions' => [],
        'entitlement' => $accountEntitlement(),
    ]);
    $this->getJson('/api/v1/ai/sessions/'.$sessionId)->assertNotFound();
    $this->getJson('/api/v1/ai/runs/'.$runId)->assertNotFound();
    $this->postJson('/api/v1/ai/chat', [
        ...$payload, 'request_id' => (string) Str::uuid(), 'session_id' => $sessionId,
    ])->assertUnprocessable()->assertJsonValidationErrors('session_id');
    Queue::assertPushed(ProcessAiChatRun::class, 1);
});

test('mobile opts into supported local scripts only', function () {
    Queue::fake();
    config(['services.ai_science_browser_enabled' => true,
        'services.ai_science_dynamic_enabled' => true, 'services.ai_science_client_auto_execute' => true]);
    $this->withToken(aiMobileToken(User::factory()->create()));
    $id = $this->postJson('/api/v1/ai/chat', [
        'message' => '12 + 7', 'request_id' => (string) Str::uuid(), 'science_runtime' => 'client-js-1',
    ])->assertAccepted()->json('run_id');
    expect(AiChatRun::findOrFail($id)->science_client)->toBeTrue();
});

test('mobile ai rejects requests without a uuid or claiming browser computation', function () {
    Queue::fake();
    $this->withToken(aiMobileToken(User::factory()->create()));

    $this->postJson('/api/v1/ai/chat', ['message' => 'Halo'])
        ->assertUnprocessable()->assertJsonValidationErrors('request_id');
    $this->postJson('/api/v1/ai/chat', [
        'message' => 'Halo', 'request_id' => (string) Str::uuid(), 'science_client' => true,
    ])->assertUnprocessable()->assertJsonValidationErrors('science_client');

    Queue::assertNothingPushed();
});

test('a running mobile stream returns a transient preview only to its owner', function () {
    Queue::fake();
    $owner = User::factory()->create();
    $ownerToken = aiMobileToken($owner);
    $accepted = $this->withToken($ownerToken)->postJson('/api/v1/ai/chat', [
        'message' => 'Halo', 'request_id' => (string) Str::uuid(), 'stream_reply' => true,
    ])->assertAccepted();
    $run = AiChatRun::query()->findOrFail($accepted->json('run_id'));
    expect($run->stream_reply)->toBeTrue();

    $preview = AiReplyPreview::observer($run, $run->attempts);
    $preview("Ini jawaban.\n```php\nBelum lolos validasi.");

    $url = '/api/v1/ai/runs/'.$run->id;
    $this->getJson($url)->assertAccepted()->assertJsonPath('partial_reply', "Ini jawaban.\n");
    Auth::forgetGuards();
    $this->withToken(aiMobileToken(User::factory()->create()))->getJson($url)->assertNotFound();
    $this->getJson($url.'/events')->assertNotFound();

    $preview(null);
    Auth::forgetGuards();
    $this->withToken($ownerToken)->getJson($url)->assertAccepted()->assertJsonMissingPath('partial_reply');
});

test('web events send incremental text and finish with the same rendered message as polling', function () {
    Queue::fake();
    $client = new MockLlmClient;
    $client->queueResponse(new LlmResponse(content: 'Halo 🌏', toolCalls: []));
    $this->app->instance(LlmClientInterface::class, $client);
    $accepted = $this->actingAs(User::factory()->create())->postJson(route('ai.chat'), [
        'message' => 'Halo', 'request_id' => (string) Str::uuid(), 'stream_reply' => true,
    ])->assertAccepted()->assertJsonPath('stream_available', true);
    $run = AiChatRun::findOrFail($accepted->json('run_id'));
    AiReplyPreview::observer($run, $run->attempts)('Halo');
    // Advance the simulated worker after each preview read, in the same in-memory database.
    Illuminate\Support\Facades\Event::listen(Illuminate\Cache\Events\CacheHit::class, function ($event) use ($run) {
        if (!str_ends_with($event->key, ':reply-preview')) {
            return;
        }
        if ($event->value === 'Halo') {
            AiReplyPreview::observer($run, $run->attempts)('Halo 🌏');
        } else {
            Illuminate\Support\Facades\Cache::forget($event->key);
            (new ProcessAiChatRun($run->id))->handle(app(AiAgentOrchestrator::class));
        }
    });
    $response = $this->get(route('ai.runs.events', $run))->assertOk();
    $events = collect(explode("\n\n", trim($response->streamedContent())))
        ->map(fn ($line) => json_decode(substr($line, 6), true, flags: JSON_THROW_ON_ERROR));
    expect($events->first()['partial_reply'])->toBe('Halo')
        ->and($events[1]['delta'])->toBe(' 🌏')
        ->and($events->last()['status'])->toBe('success')
        ->and($events->last()['reply_html'])->toBe($this->getJson(route('ai.runs.show', $run))->json('reply_html'));
});

test('web chat can opt in and keeps streaming previews private and out of cache', function () {
    Queue::fake();
    $owner = User::factory()->create();
    $accepted = $this->actingAs($owner)->postJson(route('ai.chat'), [
        'message' => 'Halo', 'request_id' => (string) Str::uuid(), 'stream_reply' => true,
    ])->assertAccepted();
    $run = AiChatRun::query()->findOrFail($accepted->json('run_id'));
    expect($run->stream_reply)->toBeTrue();

    $preview = AiReplyPreview::observer($run, $run->attempts);
    $preview('Jawaban sedang ditulis');

    $url = route('ai.runs.show', $run->id);
    $response = $this->getJson($url)->assertAccepted()->assertJsonPath('partial_reply', 'Jawaban sedang ditulis');
    expect($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    $this->postJson(route('ai.runs.cancel', $run))->assertOk();
    $events = $this->get($url.'/events')->assertOk()->streamedContent();
    expect(json_decode(substr($events, 6), true)['status'])->toBe('cancelled');
    $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
    $this->getJson($url.'/events')->assertNotFound();
});

test('reply preview preserves inline backticks, hides fenced blocks by default, and streams fences when allowed', function () {
    Queue::fake();
    $owner = User::factory()->create();
    $accepted = $this->actingAs($owner)->postJson(route('ai.chat'), [
        'message' => 'Halo', 'request_id' => (string) Str::uuid(), 'stream_reply' => true,
    ])->assertAccepted();
    $run = AiChatRun::query()->findOrFail($accepted->json('run_id'));

    $preview = AiReplyPreview::observer($run, $run->attempts);
    $preview("Jalankan `php artisan test` sekarang.\n```php\necho 1;\n```");
    expect(AiReplyPreview::read($run))->toBe("Jalankan `php artisan test` sekarang.\n");

    $preview(null);
    $preview("Ringkasan:\n~~~html\n<p>hi</p>\n~~~");
    expect(AiReplyPreview::read($run))->toBe("Ringkasan:\n");

    $ecoPreview = AiReplyPreview::observer($run, $run->attempts, allowCodeFences: true);
    $ecoPreview("```html\n<p>Eco</p>\n```");
    expect(AiReplyPreview::read($run))->toBe("```html\n<p>Eco</p>\n```");
});

test('mobile run status and session history expose sanitized process steps only when opted in', function () {
    Queue::fake();
    $client = new MockLlmClient;
    $client->queueResponse(new LlmResponse(content: 'Jawaban pertama.', toolCalls: []));
    $client->queueResponse(new LlmResponse(content: 'Jawaban kedua.', toolCalls: []));
    $this->app->instance(LlmClientInterface::class, $client);

    $owner = User::factory()->create();
    $ownerToken = aiMobileToken($owner);
    $this->withToken($ownerToken);

    $accepted = $this->postJson('/api/v1/ai/chat', [
        'message' => 'Hitung volume tabung',
        'request_id' => (string) Str::uuid(),
    ])->assertAccepted();
    $runId = $accepted->json('run_id');
    $sessionId = $accepted->json('session_id');

    $run = AiChatRun::query()->findOrFail($runId);
    AiChatRunStep::query()->create([
        'run_id' => $run->id,
        'sequence' => 1,
        'kind' => 'reasoning_summary',
        'status' => 'completed',
        'label' => 'Memahami permintaan dan konteks',
        'duration_ms' => 320,
        'private_payload' => ['secret_token' => 'RAHASIA_INTERNAL'],
    ]);
    AiChatRunStep::query()->create([
        'run_id' => $run->id,
        'sequence' => 2,
        'kind' => 'tool_call',
        'status' => 'completed',
        'label' => 'Menghitung lokal',
        'tool_name' => 'delegate_science_problem',
        'duration_ms' => 145,
        'public_metadata' => [
            'execution_mode' => 'client_script',
            'computation_title' => 'Volume Tabung',
        ],
        'private_payload' => [
            'execution_mode' => 'client_script',
            'status' => 'client_computed',
            'client_program' => [
                'source' => 'function compute() { return { values: { V: 12 } }; }',
                'inputs' => ['r' => 2],
                'hash' => 'sha256-secret',
            ],
            'execution' => ['client_failure' => null],
        ],
    ]);

    // Default run status without ?include=process keeps exact existing payload.
    $this->getJson('/api/v1/ai/runs/'.$runId)
        ->assertAccepted()
        ->assertExactJson(['status' => 'running', 'run_id' => $runId]);

    // Opt-in while queued reports phase=queued and sanitized steps without private_payload.
    $queuedProcess = $this->getJson('/api/v1/ai/runs/'.$runId.'?include=process')
        ->assertAccepted()
        ->assertJsonPath('process.phase', 'queued')
        ->assertJsonPath('process.duration_ms', null)
        ->assertJsonPath('process.steps.0', [
            'kind' => 'reasoning_summary',
            'status' => 'completed',
            'label' => 'Memahami permintaan dan konteks',
            'execution_mode' => null,
            'duration_ms' => 320,
        ])
        ->assertJsonPath('process.steps.1', [
            'kind' => 'tool_call',
            'status' => 'completed',
            'label' => 'Skrip 1 · Volume Tabung · belum terverifikasi',
            'execution_mode' => 'client_script',
            'duration_ms' => 145,
        ]);
    expect($queuedProcess->getContent())
        ->not->toContain('private_payload')
        ->not->toContain('RAHASIA_INTERNAL')
        ->not->toContain('function compute');

    // Once worker heartbeat is set, phase switches to processing.
    $run->update(['heartbeat_at' => now()]);
    $this->getJson('/api/v1/ai/runs/'.$runId.'?include=process')
        ->assertAccepted()
        ->assertJsonPath('process.phase', 'processing');

    // Complete turn 1 cleanly via ProcessAiChatRun, then add a client_script step to verify completed sanitized steps.
    $run->steps()->delete();
    $run->update(['heartbeat_at' => null]);
    (new ProcessAiChatRun($runId))->handle(app(AiAgentOrchestrator::class));
    AiChatRunStep::query()->create([
        'run_id' => $run->id,
        'sequence' => 2,
        'kind' => 'tool_call',
        'status' => 'completed',
        'label' => 'Menghitung lokal',
        'tool_name' => 'delegate_science_problem',
        'duration_ms' => 145,
        'public_metadata' => [
            'execution_mode' => 'client_script',
            'computation_title' => 'Volume Tabung',
        ],
        'private_payload' => [
            'execution_mode' => 'client_script',
            'status' => 'client_computed',
            'client_program' => [
                'source' => 'function compute() { return { values: { V: 12 } }; }',
                'inputs' => ['r' => 2],
                'hash' => 'sha256-secret',
            ],
            'execution' => ['client_failure' => null],
        ],
    ]);

    $completedDefault = $this->getJson('/api/v1/ai/runs/'.$runId)->assertOk();
    $completedDefault->assertJsonMissingPath('process');

    $completedWithProcess = $this->getJson('/api/v1/ai/runs/'.$runId.'?include=process')
        ->assertOk()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('process.phase', 'completed')
        ->assertJsonCount(2, 'process.steps')
        ->assertJsonPath('process.steps.1.label', 'Skrip 1 · Volume Tabung · belum terverifikasi');
    expect($completedWithProcess->json('process.duration_ms'))->toBeInt();
    expect($completedWithProcess->getContent())
        ->not->toContain('private_payload')
        ->not->toContain('RAHASIA_INTERNAL')
        ->not->toContain('function compute');

    $secondAccepted = $this->postJson('/api/v1/ai/chat', [
        'message' => 'Lanjutkan',
        'session_id' => $sessionId,
        'request_id' => (string) Str::uuid(),
    ])->assertAccepted();
    (new ProcessAiChatRun($secondAccepted->json('run_id')))->handle(app(AiAgentOrchestrator::class));

    // Default session show excludes process entirely.
    $this->getJson('/api/v1/ai/sessions/'.$sessionId)
        ->assertOk()
        ->assertExactJson([
            'messages' => [
                ['role' => 'user', 'content' => 'Hitung volume tabung'],
                ['role' => 'assistant', 'content' => 'Jawaban pertama.'],
                ['role' => 'user', 'content' => 'Lanjutkan'],
                ['role' => 'assistant', 'content' => 'Jawaban kedua.'],
            ],
        ]);

    // Opt-in session show eager-loads run.steps (no N+1) and attaches process only to assistant messages with steps.
    DB::enableQueryLog();
    DB::flushQueryLog();
    $sessionWithProcess = $this->getJson('/api/v1/ai/sessions/'.$sessionId.'?include=process')
        ->assertOk()
        ->assertJsonMissingPath('messages.0.process')
        ->assertJsonPath('messages.1.process.phase', 'completed')
        ->assertJsonCount(2, 'messages.1.process.steps')
        ->assertJsonPath('messages.1.process.steps.1.label', 'Skrip 1 · Volume Tabung · belum terverifikasi')
        ->assertJsonMissingPath('messages.2.process')
        ->assertJsonPath('messages.3.process.phase', 'completed')
        ->assertJsonCount(1, 'messages.3.process.steps');
    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(7);
    expect($sessionWithProcess->getContent())
        ->not->toContain('private_payload')
        ->not->toContain('RAHASIA_INTERNAL')
        ->not->toContain('function compute');

    // Assistant message without run steps omits 'process' even with ?include=process, and failed client_script uses presenter status/label.
    AiChatRun::query()->findOrFail($secondAccepted->json('run_id'))->steps()->delete();
    $run->steps()->where('sequence', 2)->firstOrFail()->update([
        'private_payload' => [
            'execution_mode' => 'client_script',
            'status' => 'client_failed',
            'client_program' => ['source' => 'bad()', 'inputs' => [], 'hash' => 'h'],
            'execution' => ['client_failure' => 'syntax_error'],
        ],
    ]);
    $this->getJson('/api/v1/ai/sessions/'.$sessionId.'?include=process')
        ->assertOk()
        ->assertJsonPath('messages.1.process.steps.1.status', 'failed')
        ->assertJsonPath('messages.1.process.steps.1.label', 'Skrip 1 · Volume Tabung · gagal')
        ->assertJsonMissingPath('messages.3.process');

    // Other users cannot inspect someone else's run or session process steps.
    Auth::forgetGuards();
    $otherToken = aiMobileToken(User::factory()->create());
    $this->withToken($otherToken)->getJson('/api/v1/ai/runs/'.$runId.'?include=process')->assertNotFound();
    $this->withToken($otherToken)->getJson('/api/v1/ai/sessions/'.$sessionId.'?include=process')->assertNotFound();
});
