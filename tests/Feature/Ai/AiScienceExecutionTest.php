<?php

namespace Tests\Feature\Ai;

use App\Models\AiScienceExecution;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\DTOs\LlmToolCall;
use App\Services\Ai\Science\ScienceExecutionBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

class AiScienceExecutionTest extends TestCase
{
    use RefreshDatabase;

    private function pendingClientScript(): array
    {
        Queue::fake();
        config([
            'ai_science.tier0.enabled' => false,
            'ai_science.tier1.enabled' => false,
            'ai_science.tier2.enabled' => false,
            'services.ai_science_browser_enabled' => true,
            'services.ai_science_dynamic_enabled' => true,
            'services.ai_queue_connection' => 'database',
        ]);
        $user = User::factory()->create(['account_status' => 'active', 'role' => 'user', 'email_verified_at' => now()]);
        UserAiAssistant::create(['user_id' => $user->id, 'assistant_name' => 'Test', 'personality_tone' => 'friendly_peer', 'thinking_effort' => 'low']);
        $client = new class implements LlmClientInterface
        {
            public array $requests = [];

            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                $this->requests[] = compact('messages', 'tools', 'systemInstruction', 'options');

                return match (count($this->requests)) {
                    1 => new LlmResponse(null, [new LlmToolCall('sci1', 'delegate_science_problem', ['problem' => 'Hitung 2 + 2.'])]),
                    2 => new LlmResponse(json_encode([
                        'status' => 'ready',
                        'task_label' => 'Menghitung penjumlahan',
                        'model' => 'Simple arithmetic.',
                        'assumptions' => [],
                        'units' => ['dimensionless'],
                        'program' => [
                            'source' => 'function compute(i){return {values:{value:4},checks:[{name:"ok",passed:true}]};}',
                            'inputs' => [],
                            'checks' => ['ok'],
                        ],
                    ])),
                    3 => new LlmResponse('Hasilnya 4.'),
                    default => throw new \LogicException('Unexpected duplicate inference.'),
                };
            }
        };
        $this->app->instance(LlmClientInterface::class, $client);
        $orchestrator = app(AiAgentOrchestrator::class);
        $turn = $orchestrator->enqueue($user, 'Hitung 2 + 2.', requestId: (string) Str::uuid(), scienceClient: true);
        $result = $orchestrator->processRun($turn['run']->id);
        $this->assertSame('awaiting_science', $result['phase']);

        return [$user, $client, $turn['run']->fresh(), AiScienceExecution::firstOrFail()];
    }

    public function test_client_script_claim_submit_and_resume_completes_once(): void
    {
        [, $client, $run, $ticket] = $this->pendingClientScript();
        $broker = app(ScienceExecutionBroker::class);
        $claim = $broker->claim($ticket, (string) Str::uuid());
        $this->assertSame('client_script', $claim['execution_mode']);

        $broker->submit($ticket, [
            'attempt' => $claim['attempt'],
            'token' => $claim['token'],
            'result' => ['values' => ['value' => 4], 'checks' => [['name' => 'ok', 'passed' => true]]],
        ]);
        $broker->execute($ticket->id);
        $this->assertSame('client_computed', $ticket->fresh()->private_payload['result']['status']);

        $completed = app(AiAgentOrchestrator::class)->processRun($run->id);
        $this->assertSame('completed', $completed['run']->status);
        $this->assertCount(3, $client->requests);
    }

    public function test_pyodide_ticket_is_rejected_when_tier1_is_disabled(): void
    {
        [, , , $ticket] = $this->pendingClientScript();
        $payload = $ticket->private_payload;
        $payload['plan']['execution_mode'] = 'pyodide_script';
        $ticket->update(['private_payload' => $payload]);
        config(['ai_science.tier1.enabled' => false]);

        $this->expectException(ConflictHttpException::class);
        app(ScienceExecutionBroker::class)->claim($ticket, (string) Str::uuid());
    }

    public function test_unsupported_legacy_registered_ticket_cannot_be_claimed_or_replayed(): void
    {
        [, , , $ticket] = $this->pendingClientScript();
        $payload = $ticket->private_payload;
        unset($payload['plan']['execution_mode']);
        $ticket->update(['private_payload' => $payload]);

        try {
            app(ScienceExecutionBroker::class)->claim($ticket, (string) Str::uuid());
            $this->fail('Legacy ticket should be rejected.');
        } catch (ConflictHttpException) {
            // Expected.
        }

        $this->travel(81)->seconds();
        app(ScienceExecutionBroker::class)->execute($ticket->id);
        $result = $ticket->fresh()->private_payload['result'];
        $this->assertSame('unsupported', $result['status']);
        $this->assertSame('unsupported_mode', $result['execution']['client_failure']);
    }
}
