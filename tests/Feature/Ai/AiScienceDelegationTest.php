<?php

namespace Tests\Feature\Ai;

use App\Models\AiChatRun;
use App\Models\AiChatRunStep;
use App\Models\User;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\DTOs\LlmToolCall;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\ScienceContractStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AiScienceDelegationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ai_coding_delegation_enabled' => true]);
    }

    private function enableTier0(): void
    {
        config([
            'ai_science.tier0.enabled' => true,
            'ai_science.tier2.enabled' => false,
        ]);
    }

    private function tier0Call(array $overrides = []): LlmToolCall
    {
        return new LlmToolCall('science', AiScienceDelegation::TOOL_NAME, array_merge([
            'problem' => 'Compute 1 + 2 * 3 in J.',
            'expression' => '1 + 2 * 3',
        ], $overrides));
    }

    private function client(array $responses): object
    {
        $client = new class($responses) implements LlmClientInterface
        {
            public array $requests = [];

            public function __construct(private array $responses) {}

            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                $this->requests[] = compact('messages', 'tools', 'systemInstruction', 'options');
                $response = array_shift($this->responses) ?? throw new \LogicException('Unexpected inference');
                if ($response instanceof \Throwable) {
                    throw $response;
                }

                return is_callable($response) ? $response() : $response;
            }
        };
        $this->app->instance(LlmClientInterface::class, $client);

        return $client;
    }

    private function clientScriptPlan(): LlmResponse
    {
        return new LlmResponse(json_encode([
            'status' => 'ready',
            'model' => 'Client test model',
            'assumptions' => [],
            'units' => ['dimensionless'],
            'program' => [
                'source' => 'function compute(i){return {values:{value:i.x+1},checks:[{name:"positive",passed:true}]}}',
                'inputs' => ['x' => 2],
                'checks' => ['positive'],
            ],
        ]));
    }

    private function codingCall(int $id): LlmResponse
    {
        return new LlmResponse(null, [new LlmToolCall('code', 'delegate_code_generation', [
            'language' => 'html', 'runtime' => 'browser', 'files' => ['calculator.html'],
            'requirements' => ['Implement a scientific calculator from the scientific contract.'],
            'acceptance_criteria' => ['Reference inputs reproduce the computed solution.'],
            'science_step_id' => $id,
        ])]);
    }

    public function test_science_agent_is_isolated_and_solver_result_is_available_to_main(): void
    {
        $this->enableTier0();
        $client = $this->client([
            new LlmResponse(null, [$this->tier0Call(['expression' => 'R * 300 K', 'target_unit' => 'kJ/mol'])]),
            new LlmResponse('Computed molar thermal energy with server expression evaluation.'),
        ]);
        $result = app(AiAgentOrchestrator::class)->handle(User::factory()->create(), 'Compute R * 300 K in kJ/mol.');
        $this->assertSame('completed', $result['run']->status);
        $this->assertCount(2, $client->requests);
        $step = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail();
        $this->assertSame('completed', $step->status);
        $this->assertSame('server_evaluated_expression', $step->private_payload['result']['verification']['status']);
        $this->assertSame('server_executed', $step->private_payload['model_verification']);
        $toolMessage = $client->requests[1]['messages'][2];
        $this->assertSame('tool', $toolMessage->role);
        $this->assertSame('tier0_expression', $toolMessage->toolResult['result']['tier']);
        $this->assertSame($step->id, $toolMessage->toolResult['result']['science_step_id']);
    }

    public function test_same_turn_scientific_calculator_gets_backend_contract_not_main_copy(): void
    {
        $this->enableTier0();
        $client = $this->client([
            new LlmResponse(null, [$this->tier0Call([
                'problem' => 'Compute 1 + 2 * 3.',
                'expression' => '1 + 2 * 3',
                'software_request' => 'Make a scientific calculator',
            ])]),
            fn () => $this->codingCall(AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail()->id),
            new LlmResponse("```html\n<html><body>Calculator</body></html>\n```"),
        ]);
        app(AiAgentOrchestrator::class)->handle(User::factory()->create(), 'Make a scientific calculator for 1 + 2 * 3.');
        $payload = $client->requests[2]['messages'][0]->content;
        $this->assertStringContainsString('science_contract', $payload);
        $this->assertStringContainsString('reference_result', $payload);
        $this->assertStringContainsString('1 + 2 * 3', $payload);
        $this->assertStringContainsString('[SCIENTIFIC CONTRACT]', $client->requests[2]['systemInstruction']);
        $this->assertSame([], $client->requests[2]['tools']);
        $coder = AiChatRunStep::where('tool_name', 'delegate_code_generation')->firstOrFail();
        $this->assertEquals(7, $coder->private_payload['science_contract']['reference_result']['values']['value']);
    }

    public function test_cross_user_scientific_contract_is_rejected_without_coder_inference(): void
    {
        $this->enableTier0();
        $this->client([
            new LlmResponse(null, [$this->tier0Call()]),
            new LlmResponse('Computed result.'),
        ]);
        app(AiAgentOrchestrator::class)->handle(User::factory()->create(), 'Compute 1 + 2 * 3.');
        $id = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail()->id;
        $client = $this->client([$this->codingCall($id), new LlmResponse('Scientific reference unavailable on this branch.')]);
        app(AiAgentOrchestrator::class)->handle(User::factory()->create(), 'Build calculator.');
        $this->assertCount(2, $client->requests);
        $step = AiChatRunStep::where('tool_name', 'delegate_code_generation')->firstOrFail();
        $this->assertSame('failed', $step->status);
        $this->assertArrayHasKey('science_step_id', $step->private_payload['errors']);
    }

    public function test_follow_up_calculator_resolves_only_the_owned_ancestor_contract(): void
    {
        $this->enableTier0();
        $this->client([
            new LlmResponse(null, [$this->tier0Call()]),
            new LlmResponse('Computed result.'),
        ]);
        $user = User::factory()->create();
        $first = app(AiAgentOrchestrator::class)->handle($user, 'Compute 1 + 2 * 3.');
        $id = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail()->id;
        $client = $this->client([$this->codingCall($id), new LlmResponse("```html\n<html>Calculator</html>\n```")]);
        app(AiAgentOrchestrator::class)->handle($user, 'Turn the result into a calculator.', $first['session']->id);
        $this->assertCount(2, $client->requests);
        $this->assertStringContainsString('Scientific contract step IDs available on this branch: '.$id, $client->requests[0]['systemInstruction']);
        $envelope = json_decode(str_replace(['<delegated_coding_request>', '</delegated_coding_request>'], '',
            $client->requests[1]['messages'][0]->content), true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame($id, $envelope['science_contract']['step_id']);
        $this->assertEquals(7, $envelope['science_contract']['reference_result']['values']['value']);
    }

    public function test_edit_does_not_inherit_a_scientific_contract_from_the_discarded_sibling(): void
    {
        $this->enableTier0();
        $this->client([
            new LlmResponse(null, [$this->tier0Call()]),
            new LlmResponse('Computed result.'),
        ]);
        $user = User::factory()->create();
        $first = app(AiAgentOrchestrator::class)->handle($user, 'Compute 1 + 2 * 3.');
        $id = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail()->id;
        $client = $this->client([$this->codingCall($id), new LlmResponse('Contract unavailable on this branch.')]);
        app(AiAgentOrchestrator::class)->edit($user, $first['user_message']->id, 'Build a different calculator.');
        $this->assertCount(2, $client->requests);
        $this->assertStringNotContainsString('Scientific contract step IDs available', $client->requests[0]['systemInstruction']);
        $this->assertSame('failed', AiChatRunStep::where('tool_name', 'delegate_code_generation')->firstOrFail()->status);
    }

    public function test_cancellation_during_planning_never_publishes_a_solver_result(): void
    {
        config([
            'ai_science.tier0.enabled' => false,
            'ai_science.tier2.enabled' => false,
            'services.ai_science_browser_enabled' => true,
            'services.ai_science_dynamic_enabled' => true,
            'services.ai_queue_connection' => 'database',
        ]);
        Queue::fake();
        $client = $this->client([
            new LlmResponse(null, [new LlmToolCall('science', AiScienceDelegation::TOOL_NAME, ['problem' => 'Solve equations.'])]),
            function () {
                app(AiRunStateManager::class)->fail(AiChatRun::query()->where('status', 'running')->firstOrFail(), 'user_cancelled', false);

                return $this->clientScriptPlan();
            },
        ]);
        $orchestrator = app(AiAgentOrchestrator::class);
        $turn = $orchestrator->enqueue(User::factory()->create(), 'Solve equations.', requestId: (string) Str::uuid(), scienceClient: true);
        $outcome = $orchestrator->processRun($turn['run']->id);
        $this->assertNull($outcome);
        $this->assertCount(2, $client->requests);
        $step = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail();
        $this->assertSame('failed', $step->status);
        $this->assertArrayHasKey('science_request', $step->private_payload);
        $this->assertArrayNotHasKey('result', $step->private_payload);
        $this->assertDatabaseMissing('ai_chat_messages', ['role' => 'assistant']);
        $this->assertDatabaseHas('ai_chat_runs', ['status' => 'failed', 'error_code' => 'user_cancelled']);
    }

    public function test_provider_timeout_retains_only_encrypted_request_not_partial_science(): void
    {
        config([
            'ai_science.tier0.enabled' => false,
            'ai_science.tier2.enabled' => false,
            'services.ai_science_browser_enabled' => true,
            'services.ai_science_dynamic_enabled' => true,
            'services.ai_queue_connection' => 'database',
        ]);
        Queue::fake();
        $this->client([
            new LlmResponse(null, [new LlmToolCall('science', AiScienceDelegation::TOOL_NAME, ['problem' => 'PRIVATE_SCIENCE_MARKER'])]),
            AiProviderException::timeout(),
        ]);
        $orchestrator = app(AiAgentOrchestrator::class);
        $turn = $orchestrator->enqueue(User::factory()->create(), 'Solve equations.', requestId: (string) Str::uuid(), scienceClient: true);
        try {
            $orchestrator->processRun($turn['run']->id);
            $this->fail('Expected timeout.');
        } catch (AiProviderException $exception) {
            $this->assertSame('provider_timeout', $exception->errorCode);
        }
        $step = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail();
        $this->assertSame('PRIVATE_SCIENCE_MARKER', $step->private_payload['science_request']['problem']);
        $this->assertStringNotContainsString('PRIVATE_SCIENCE_MARKER', $step->getRawOriginal('private_payload'));
        $this->assertStringNotContainsString('PRIVATE_SCIENCE_MARKER', json_encode($step->public_metadata));
        $this->assertArrayNotHasKey('result', $step->private_payload);
        $this->assertDatabaseHas('ai_chat_runs', ['status' => 'failed', 'retryable' => true]);
    }

    public function test_clarification_and_unverified_payloads_cannot_be_used_as_computed_contracts(): void
    {
        $this->enableTier0();
        $this->client([
            new LlmResponse(null, [$this->tier0Call()]),
            new LlmResponse('Computed result.'),
        ]);
        app(AiAgentOrchestrator::class)->handle(User::factory()->create(), 'Compute 1 + 2 * 3.');
        $step = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->firstOrFail();
        $payload = $step->private_payload;
        $payload['result']['verification']['status'] = 'unverified';
        $step->update(['private_payload' => $payload]);
        $this->expectException(ValidationException::class);
        app(ScienceContractStore::class)->resolve($step->id, collect([$step->id => $step]));
    }

    public function test_client_script_science_step_is_not_usable_as_contract(): void
    {
        $step = new AiChatRunStep;
        $step->forceFill([
            'id' => 888,
            'tool_name' => AiScienceDelegation::TOOL_NAME,
            'status' => 'completed',
            'public_metadata' => ['execution_mode' => 'client_script'],
            'private_payload' => [
                'status' => 'client_computed',
                'model' => 'Client test model',
                'execution_mode' => 'client_script',
                'result' => [
                    'status' => 'client_computed',
                    'values' => ['bmi' => 22.86],
                    'verification' => ['status' => 'client_reported_only'],
                ],
            ],
        ]);
        $this->assertFalse(app(ScienceContractStore::class)->isUsable($step));
        $this->expectException(ValidationException::class);
        app(ScienceContractStore::class)->resolve(888, collect([888 => $step]));
    }

    public function test_follow_up_output_binding_uses_only_user_history_from_its_branch(): void
    {
        $this->enableTier0();
        $call = fn () => new LlmResponse(null, [$this->tier0Call([
            'problem' => 'Compute energy value.',
            'expression' => '1 + 2',
            'output_names' => ['x'],
        ])]);
        $this->client([$call(), new LlmResponse('x=3.')]);
        $owner = User::factory()->create();
        $first = app(AiAgentOrchestrator::class)->handle($owner, 'Compute 1 + 2 and return x.');
        $client = $this->client([$call(), new LlmResponse('Refined result.')]);
        app(AiAgentOrchestrator::class)->handle($owner, 'Recompute with the same output.', $first['session']->id);
        $this->assertCount(2, $client->requests);
        $step = AiChatRunStep::where('tool_name', AiScienceDelegation::TOOL_NAME)->latest('id')->firstOrFail();
        $this->assertSame(['x'], $step->private_payload['science_request']['output_names']);
        $this->assertEquals(3, $step->private_payload['result']['values']['x']);

        $intruder = $this->client([$call(), new LlmResponse('Output names are not supplied in this task.')]);
        app(AiAgentOrchestrator::class)->handle(User::factory()->create(), 'Compute a result.');
        $this->assertCount(2, $intruder->requests);
        $result = $intruder->requests[1]['messages'][2]->toolResult['result'];
        $this->assertSame('invalid_arguments', $result['status']);
        $this->assertArrayHasKey('output_names.0', $result['errors']);
    }
}
