<?php

namespace Tests\Unit\Ai;

use App\Jobs\ProcessAiChatRun;
use App\Jobs\RefreshEcoConversationMemory;
use App\Models\User;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\AiRunDispatcher;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Providers\MockLlmClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use SimpleXMLElement;
use Tests\TestCase;

class AiRunDispatcherTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_routes_heavy_effort_to_the_configured_heavy_queue(): void
    {
        Queue::fake();
        config()->set('services.ai_queue_connection', null);
        config()->set('queue.default', 'database');

        app(AiRunDispatcher::class)->dispatch(42);

        Queue::assertPushedOn('ai-heavy', ProcessAiChatRun::class, function (ProcessAiChatRun $job): bool {
            return $job->runId === 42 && $job->connection === 'database';
        });
    }

    public function test_it_routes_low_effort_to_the_fast_queue(): void
    {
        Queue::fake();

        app(AiRunDispatcher::class)->dispatch(43, ThinkingEffort::Low);

        Queue::assertPushedOn('ai-fast', ProcessAiChatRun::class, fn (ProcessAiChatRun $job): bool => $job->runId === 43);
    }

    public function test_eco_and_entitlement_clamped_runs_dispatch_and_redispatch_to_fast_queue(): void
    {
        Queue::fake();
        config([
            'services.ai_queue_connection' => 'database',
            'services.ai_redispatch_after_seconds' => 30,
            'services.ai_worker_start_timeout_seconds' => 300,
        ]);

        $ecoUser = \App\Models\User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
        \App\Models\UserAiAssistant::create(['user_id' => $ecoUser->id, 'assistant_name' => 'Eco', 'thinking_effort' => 'max']);
        $turn = app(\App\Services\Ai\AiAgentOrchestrator::class)->enqueue($ecoUser, 'Halo Eco', responseMode: ResponseMode::Eco);
        Queue::assertPushedOn('ai-fast', ProcessAiChatRun::class, fn (ProcessAiChatRun $job): bool => $job->runId === $turn['run']->id);

        $turn['run']->update([
            'started_at' => now()->subSeconds(60),
            'last_dispatched_at' => now()->subSeconds(60),
        ]);
        $this->assertSame(1, app(AiRunDispatcher::class)->redispatchOrphaned());
        $this->assertCount(2, Queue::pushed(ProcessAiChatRun::class, fn (ProcessAiChatRun $job): bool => $job->runId === $turn['run']->id && $job->queue === 'ai-fast'));

        config(['ai_subscription.enforced' => true]);
        $this->seed(\Database\Seeders\AiSubscriptionPlanSeeder::class);
        $freeUser = \App\Models\User::factory()->create(['account_status' => 'active', 'email_verified_at' => now()]);
        \App\Models\UserAiAssistant::create(['user_id' => $freeUser->id, 'assistant_name' => 'Free', 'thinking_effort' => 'high']);
        $session = \App\Models\AiChatSession::create(['user_id' => $freeUser->id, 'title' => 'Free']);
        $branch = $session->branches()->create();
        $message = $session->messages()->create([
            'branch_id' => $branch->id, 'role' => 'user', 'content' => 'Halo', 'status' => 'pending',
        ]);
        $freeRun = \App\Models\AiChatRun::create([
            'session_id' => $session->id, 'branch_id' => $branch->id, 'user_message_id' => $message->id,
            'status' => 'running', 'response_mode' => ResponseMode::Default->value, 'started_at' => now(),
        ]);

        $this->assertSame(ThinkingEffort::Low, app(AiRunDispatcher::class)->effortForRun($freeRun, $freeUser));
        app(AiRunDispatcher::class)->dispatch($freeRun->id, app(AiRunDispatcher::class)->effortForRun($freeRun, $freeUser));
        Queue::assertPushedOn('ai-fast', ProcessAiChatRun::class, fn (ProcessAiChatRun $job): bool => $job->runId === $freeRun->id);
    }

    public function test_local_development_uses_durable_queue_when_no_ai_connection_is_configured(): void
    {
        Queue::fake();
        config()->set('services.ai_queue_connection', null);
        $previousEnvironment = app()->environment();
        app()->detectEnvironment(fn (): string => 'local');

        try {
            app(AiRunDispatcher::class)->dispatch(44, ThinkingEffort::Low);
        } finally {
            app()->detectEnvironment(fn (): string => $previousEnvironment);
        }

        Queue::assertPushedOn('ai-fast', ProcessAiChatRun::class, function (ProcessAiChatRun $job): bool {
            return $job->runId === 44 && $job->connection === 'database';
        });
    }

    public function test_it_rejects_an_unknown_queue_connection(): void
    {
        config()->set('services.ai_queue_connection', 'missing');

        $this->expectException(InvalidArgumentException::class);

        app(AiRunDispatcher::class)->dispatch(42);
    }

    public function test_local_ai_rejects_explicit_deferred_execution(): void
    {
        config()->set('services.ai_queue_connection', 'deferred');
        $previousEnvironment = app()->environment();
        app()->detectEnvironment(fn (): string => 'local');
        try {
            $this->expectException(InvalidArgumentException::class);
            app(AiRunDispatcher::class)->connection();
        } finally {
            app()->detectEnvironment(fn (): string => $previousEnvironment);
        }
    }

    public function test_testing_environment_pins_ai_queue_connection_to_sync(): void
    {
        $this->assertSame('sync', config('services.ai_queue_connection'));
        $this->assertSame('sync', app(AiRunDispatcher::class)->connection());

        $xml = new SimpleXMLElement((string) file_get_contents(base_path('phpunit.xml')));
        $nodes = $xml->xpath('//php/env[@name="AI_QUEUE_CONNECTION"]');

        $this->assertIsArray($nodes);
        $this->assertNotEmpty($nodes);
        $this->assertSame('sync', (string) ($nodes[0]['value'] ?? ''));
        $this->assertSame('true', (string) ($nodes[0]['force'] ?? ''));

        $serverNodes = $xml->xpath('//php/server[@name="AI_QUEUE_CONNECTION"]');
        $this->assertIsArray($serverNodes);
        $this->assertNotEmpty($serverNodes);
        $this->assertSame('sync', (string) ($serverNodes[0]['value'] ?? ''));
    }

    public function test_eco_memory_refresh_dispatches_via_canonical_ai_queue_connection(): void
    {
        Queue::fake();
        config(['ai_eco.enabled' => true, 'services.ai_queue_connection' => '  database  ']);

        $user = User::factory()->create([
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]);

        $client = new MockLlmClient;
        $client->queueResponse(new LlmResponse('Ringkasan eco.'));
        $this->app->instance(LlmClientInterface::class, $client);

        app(AiAgentOrchestrator::class)->handle($user, 'Halo Eco', responseMode: ResponseMode::Eco);

        Queue::assertPushedOn(
            (string) config('services.ai_fast_queue', 'ai-fast'),
            RefreshEcoConversationMemory::class,
            fn (RefreshEcoConversationMemory $job): bool => $job->connection === 'database'
        );
    }
}
