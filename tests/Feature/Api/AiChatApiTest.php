<?php

use App\Http\Controllers\Api\AuthController;
use App\Jobs\ProcessAiChatRun;
use App\Models\AiChatRun;
use App\Models\User;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\AiReplyPreview;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\Providers\MockLlmClient;
use Illuminate\Support\Facades\Auth;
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
    config(['services.ai_science_kernel_enabled' => false, 'services.ai_science_browser_enabled' => true,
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

    $preview(null);
    Auth::forgetGuards();
    $this->withToken($ownerToken)->getJson($url)->assertAccepted()->assertJsonMissingPath('partial_reply');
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
    $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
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
