<?php

namespace Tests\Feature\Ai;

use App\Models\AiChatRunStep;
use App\Models\AiScienceExecution;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\DTOs\LlmToolCall;
use App\Services\Ai\Eco\EcoContextAssembler;
use App\Services\Ai\Eco\EcoContextPolicy;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Science\ScienceContractStore;
use App\Services\Ai\Science\ScienceExecutionBroker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiClientComputationTest extends TestCase
{
    use RefreshDatabase;

    private function scenario(bool $enabled = true, string $kernelStatus = 'unsupported', string $clientStatus = 'ready', bool $localOnly = false, bool $browser = true, ResponseMode $responseMode = ResponseMode::Default, string $prompt = 'Compute reactor volume with D=0.08 m, L=6 m.'): array
    {
        Queue::fake();
        config(['services.ai_science_browser_enabled' => true, 'services.ai_science_dynamic_enabled' => $enabled,
            'ai_science.tier0.enabled' => false, 'ai_science.tier1.enabled' => false, 'ai_science.tier2.enabled' => false,
            'services.ai_science_capability_telemetry_enabled' => true, 'services.ai_queue_connection' => 'database']);
        $user = User::factory()->create(['account_status' => 'active', 'role' => 'user', 'email_verified_at' => now()]);
        UserAiAssistant::create(['user_id' => $user->id, 'assistant_name' => 'Test', 'personality_tone' => 'friendly_peer', 'thinking_effort' => 'low']);
        $client = new class($enabled, $kernelStatus, $clientStatus, $localOnly) implements LlmClientInterface
        {
            public array $requests = [];

            public array $resumeResponses = [];

            public function __construct(private bool $enabled, private string $kernelStatus, private string $clientStatus, private bool $localOnly) {}

            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                $this->requests[] = compact('messages', 'tools', 'systemInstruction');
                $call = count($this->requests);
                $respond = fn ($content, $calls = []) => new LlmResponse($content, $calls, usage: new LlmTokenUsage(100, 10, 110));
                if ($call === 1) {
                    return $respond(null, [new LlmToolCall('local1', 'delegate_science_problem', ['problem' => 'Compute reactor volume with D=0.08 m, L=6 m.'])]);
                }
                if ($call === 2 && ! $this->localOnly) {
                    return $respond(json_encode(['status' => $this->kernelStatus, 'model' => 'No registered geometry solver', 'assumptions' => [], 'units' => [],
                        ...($this->kernelStatus === 'needs_clarification' ? ['question' => 'Please supply length.'] : ['capability_gaps' => ['unsupported_domain']])]));
                }
                if ($call === ($this->localOnly ? 2 : 3) && $this->enabled && ($this->localOnly || $this->kernelStatus === 'unsupported')) {
                    return $respond(json_encode(['status' => $this->clientStatus, 'task_label' => 'Menghitung volume tabung', 'model' => 'Cylinder geometry only; not a reactor simulation.', 'assumptions' => [], 'units' => ['m3'],
                        ...($this->clientStatus === 'ready' ? ['program' => ['source' => 'function compute(i){const V=Math.PI*i.D*i.D*i.L/4;return {values:{V},checks:[{name:"positive volume",passed:V>0}]}}',
                            'inputs' => ['D' => .08, 'L' => 6], 'checks' => ['positive volume']]] : ['question' => 'Please supply transport data.'])]));
                }

                return array_shift($this->resumeResponses) ?? $respond('Result is client-reported and not independently verified.');
            }
        };
        $this->app->instance(LlmClientInterface::class, $client);
        $orchestrator = app(AiAgentOrchestrator::class);
        $turn = $orchestrator->enqueue($user, $prompt, requestId: (string) Str::uuid(), scienceClient: $browser, responseMode: $responseMode);
        $processed = $orchestrator->processRun($turn['run']->id);

        return compact('user', 'client', 'orchestrator', 'turn', 'processed');
    }

    public function test_mobile_claim_is_owned_and_a_native_result_resumes_without_server_replay(): void
    {
        $s = $this->scenario(localOnly: true);
        $ticket = AiScienceExecution::firstOrFail();
        $path = '/api/v1/ai/science/'.$ticket->id;
        $ability = \App\Http\Controllers\Api\AuthController::MOBILE_API_ABILITY;
        $id = (string) Str::uuid();
        $this->withToken(User::factory()->create()->createToken('other', [$ability], now()->addDay())->plainTextToken)
            ->postJson($path.'/claim', ['client_id' => $id])->assertNotFound();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $this->withToken($s['user']->createToken('test', [$ability], now()->addDay())->plainTextToken);
        $this->getJson('/api/v1/ai/runs/'.$ticket->run_id)->assertAccepted()
            ->assertJsonPath('science_execution.id', $ticket->id);
        $claim = $this->postJson($path.'/claim', ['client_id' => $id])->assertOk()
            ->assertJsonMissingPath('submit_url')->assertJsonPath('program.version', 'client-js-1')->json();
        $this->postJson($path.'/submit', [
            'attempt' => $claim['attempt'], 'token' => $claim['token'],
            'result' => ['values' => ['V' => .03], 'checks' => [['name' => 'positive', 'passed' => true]]],
        ])->assertAccepted();
        app(ScienceExecutionBroker::class)->execute($ticket->id);
        $result = $ticket->fresh()->private_payload['result'];
        $this->assertSame('quickjs-native', $result['execution']['reported_runner']);
        $this->assertSame('client_reported_only', $result['result']['verification']['status']);
        $s['orchestrator']->processRun($ticket->run_id);
        $this->getJson('/api/v1/ai/runs/'.$ticket->run_id)->assertJsonPath('status', 'success');
    }

    public function test_local_only_mode_skips_registered_planning_and_server_replay(): void
    {
        $s = $this->scenario(localOnly: true);
        $this->assertSame('awaiting_science', $s['processed']['phase']);
        $this->assertCount(2, $s['client']->requests);
        $this->assertSame(220, $s['turn']['run']->fresh()->total_tokens);
        $this->assertStringContainsString('isolated client-computation', $s['client']->requests[1]['systemInstruction']);
        $ticket = AiScienceExecution::firstOrFail();
        $this->assertSame('server_tiers_disabled', $ticket->private_payload['plan']['routing_reason']);
        $this->assertArrayNotHasKey('kernel_fallback', $ticket->private_payload['plan']);
        $broker = app(ScienceExecutionBroker::class);
        $claim = $broker->claim($ticket, (string) Str::uuid());
        $this->assertTrue($claim['auto_execute']);
        $broker->submit($ticket, ['attempt' => $claim['attempt'], 'token' => $claim['token'],
            'result' => ['values' => ['V' => .03], 'checks' => [['name' => 'positive volume', 'passed' => true]]]]);
        $broker->execute($ticket->id);
        $this->assertSame('client_computed', $ticket->fresh()->private_payload['result']['status']);
        $s['orchestrator']->processRun($s['turn']['run']->id);
        $this->assertCount(3, $s['client']->requests);
        $run = $s['turn']['run']->fresh();
        $this->assertSame(330, $run->total_tokens);
        $this->assertSame('complete', $run->tokenUsageStatus());
        $this->assertSame(110, AiChatRunStep::findOrFail($ticket->step_id)->public_metadata['tokens']['total']);
        $this->assertDatabaseCount('ai_science_capability_gaps', 0);
    }

    public function test_local_only_mode_without_browser_never_falls_back_to_server(): void
    {
        $s = $this->scenario(localOnly: true, browser: false);
        $this->assertSame('completed', $s['processed']['run']->status);
        $this->assertCount(2, $s['client']->requests);
        $this->assertDatabaseCount('ai_science_executions', 0);
        $history = $s['client']->requests[1]['messages'];
        $this->assertSame('unsupported', $history[count($history) - 1]->toolResult['result']['status']);
    }

    public function test_zero_click_policy_is_rendered_and_can_be_revoked_before_claim(): void
    {
        $s = $this->scenario(localOnly: true);
        $this->actingAs($s['user'])->get(route('ai.workspace', ['session' => $s['turn']['session']->id]))
            ->assertOk()->assertSee('data-science-client-auto-execute="true"', false);
        config(['services.ai_science_client_auto_execute' => false]);
        $claim = app(ScienceExecutionBroker::class)->claim(AiScienceExecution::firstOrFail(), (string) Str::uuid());
        $this->assertFalse($claim['auto_execute']);
    }

    public static function clientFailureReasons(): array
    {
        return array_map(fn (string $reason): array => [$reason], ['cancelled', 'timeout', 'unavailable', 'execution_failed', 'syntax_error', 'invalid_input']);
    }

    #[DataProvider('clientFailureReasons')]
    public function test_local_only_failure_resumes_without_any_kernel_fallback(string $reason): void
    {
        $s = $this->scenario(localOnly: true);
        $ticket = AiScienceExecution::firstOrFail();
        $broker = app(ScienceExecutionBroker::class);
        $claim = $broker->claim($ticket, (string) Str::uuid());
        $broker->submit($ticket, ['attempt' => $claim['attempt'], 'token' => $claim['token'], 'failure' => $reason]);
        $broker->execute($ticket->id);
        $result = $ticket->fresh()->private_payload['result'];
        $this->assertSame('unsupported', $result['status']);
        $this->assertNull($result['result']);
        $this->assertNull($result['execution']['authoritative_runner']);
        $this->assertSame('client_failed', AiChatRunStep::findOrFail($ticket->step_id)->public_metadata['execution_phase']);
        $this->assertSame('failed', AiChatRunStep::findOrFail($ticket->step_id)->status);
        $s['orchestrator']->processRun($s['turn']['run']->id);
        $this->assertCount(3, $s['client']->requests);
        $this->assertSame('completed', $s['turn']['run']->fresh()->status);
        $response = $this->actingAs($s['user'])->getJson(route('ai.runs.show', ['run' => $s['turn']['run']->id]));
        $response->assertOk()->assertJsonPath('run.steps.1.status', 'failed')
            ->assertJsonPath('run.steps.1.client_computation.failure_code', $reason);
        $this->assertNotEmpty($response->json('run.steps.1.client_computation.failure_message'));
        $this->get(route('ai.workspace', ['session' => $s['turn']['session']->id]))
            ->assertOk()->assertSee('1 gagal')->assertSee('data-status="failed"', false);

    }

    public function test_client_script_resumes_once_without_server_execution_or_trust_promotion(): void
    {
        $s = $this->scenario(localOnly: true);
        $this->assertSame('awaiting_science', $s['processed']['phase']);
        $broker = app(ScienceExecutionBroker::class);
        $ticket = AiScienceExecution::firstOrFail();
        $claim = $broker->claim($ticket, (string) Str::uuid());
        $this->assertSame('client_script', $claim['execution_mode']);
        $this->actingAs($s['user'])->getJson(route('ai.runs.show', ['run' => $s['turn']['run']->id]))
            ->assertStatus(202)->assertJsonPath('steps.1.label', 'Skrip 1 · Menghitung volume tabung · menjalankan');
        $this->assertArrayNotHasKey('cache_scope', $claim);
        $this->assertStringContainsString('function compute', $claim['program']['source']);
        $body = ['attempt' => $claim['attempt'], 'token' => $claim['token'], 'result' => ['values' => ['V' => .030159289474462014],
            'checks' => [['name' => 'positive volume', 'passed' => true]], 'verification' => 'physically_verified']];
        $broker->submit($ticket, $body);
        $broker->submit($ticket, $body);
        $broker->execute($ticket->id);
        $result = $ticket->fresh()->private_payload['result'];
        $this->assertSame('client_computed', $result['status']);
        $this->assertNull($result['execution']['authoritative_runner']);
        $this->assertSame('client_reported_only', $result['result']['verification']['status']);
        $this->assertSame('unverified', $result['model_verification']);
        $completed = $s['orchestrator']->processRun($s['turn']['run']->id);
        $this->assertSame('completed', $completed['run']->status);
        $this->assertCount(3, $s['client']->requests);
        $this->actingAs($s['user'])->get(route('ai.workspace', ['session' => $s['turn']['session']->id]))
            ->assertOk()->assertSee('Skrip dan hasil lokal')->assertSee('function compute')
            ->assertSee('Skrip 1 · Menghitung volume tabung · belum terverifikasi')->assertSee('1 skrip')
            ->assertDontSee('@if')->assertDontSee('@endif')
            ->assertSee('Maksud perhitungan:')->assertSee('Cylinder geometry only; not a reactor simulation.');
        $page = $this->get(route('ai.workspace', ['session' => $s['turn']['session']->id]));
        $this->assertMatchesRegularExpression('/<p class="ai-client-computation-description">.*Cylinder geometry.*<\/p>\s*<pre>function compute/s', $page->getContent());

        $this->getJson(route('ai.runs.show', ['run' => $s['turn']['run']->id]))
            ->assertOk()->assertJsonPath('run.steps.1.label', 'Skrip 1 · Menghitung volume tabung · belum terverifikasi');
        $history = $s['client']->requests[2]['messages'];
        $tool = $history[count($history) - 1]->toolResult['result'];
        $this->assertArrayNotHasKey('program', $tool);
        $this->assertSame('client_reported_only', $tool['result']['verification']['status']);
        $this->assertDatabaseCount('ai_science_capability_gaps', 0);
        $step = AiChatRunStep::where('tool_name', 'delegate_science_problem')->firstOrFail();
        $this->assertSame('client_script', $step->public_metadata['execution_mode']);
        $this->assertFalse(app(ScienceContractStore::class)->isUsable($step));
        $this->assertArrayNotHasKey('science_step_id', $step->private_payload['result']);
        $this->expectException(ValidationException::class);
        app(ScienceContractStore::class)->resolve($step->id, collect([$step->id => $step]));
    }

    public function test_disabled_dynamic_mode_does_not_make_an_extra_inference_call(): void
    {
        $s = $this->scenario(enabled: false, localOnly: true);
        $this->assertSame('completed', $s['processed']['run']->status);
        $this->assertCount(2, $s['client']->requests);
        $this->assertDatabaseCount('ai_science_executions', 0);
    }

    public function test_dynamic_planner_can_request_clarification_without_executing(): void
    {
        $s = $this->scenario(enabled: true, clientStatus: 'needs_clarification', localOnly: true);
        $this->assertCount(3, $s['client']->requests);
        $this->assertSame('completed', $s['processed']['run']->status);
        $this->assertDatabaseCount('ai_science_executions', 0);
    }

    public function test_lost_client_lease_resumes_with_no_numerical_result(): void
    {
        $s = $this->scenario(localOnly: true);
        $ticket = AiScienceExecution::firstOrFail();
        $this->travelTo($ticket->lease_expires_at->addSecond());
        app(ScienceExecutionBroker::class)->execute($ticket->id);
        $result = $ticket->fresh()->private_payload['result'];
        $this->assertSame('unsupported', $result['status']);
        $this->assertNull($result['result']);
        $this->assertSame('unavailable', $result['execution']['client_failure']);
        $this->assertSame('completed', $s['orchestrator']->processRun($s['turn']['run']->id)['run']->status);
    }

    public function test_eco_resume_preserves_evidence_without_repeating_the_original_problem(): void
    {
        $s = $this->scenario(localOnly: true, responseMode: ResponseMode::Eco);
        $ticket = AiScienceExecution::firstOrFail();
        $plannerEnvelope = json_decode($s['client']->requests[1]['messages'][0]->content, true);
        $this->assertSame('Compute reactor volume with D=0.08 m, L=6 m.', $plannerEnvelope['request']['original_problem']);
        $broker = app(ScienceExecutionBroker::class);
        $claim = $broker->claim($ticket, (string) Str::uuid());
        $values = ['V' => .03];
        $broker->submit($ticket, ['attempt' => $claim['attempt'], 'token' => $claim['token'],
            'result' => ['values' => $values, 'checks' => [['name' => 'positive volume', 'passed' => true]]]]);
        $broker->execute($ticket->id);
        $s['orchestrator']->processRun($s['turn']['run']->id);
        $history = $s['client']->requests[2]['messages'];
        $result = $history[count($history) - 1]->toolResult['result'];
        $this->assertArrayNotHasKey('science_request', $result);
        $this->assertSame($values, $result['result']['values']);
        $this->assertSame('client_reported_only', $result['result']['verification']['status']);
        $this->assertMatchesRegularExpression(
            '/^Compute reactor volume with D=0\.08 m, L=6 m\.\n\n\[Waktu saat ini: \d{2}:\d{2} [^\]]+\]$/',
            collect($history)->firstWhere('role', 'user')->content
        );
        $run = $s['turn']['run']->fresh(['userMessage', 'assistantMessage', 'branch']);
        $assembler = app(EcoContextAssembler::class);
        $policy = EcoContextPolicy::fromArray($run->context_policy);
        foreach ([true, false] as $includeOriginal) {
            $lineage = collect($includeOriginal ? [$run->userMessage, $run->assistantMessage] : [$run->assistantMessage]);
            $context = $assembler->assemble($lineage, $run->branch, 'Use the volume result', '', [], $policy);
            $evidence = json_decode(substr($context['history'][0]->content, strlen('<conversation_evidence>'), -strlen('</conversation_evidence>')), true);
            $fact = $evidence['tool_facts'][0]['result'];
            $this->assertSame(! $includeOriginal, array_key_exists('science_request', $fact));
            $this->assertSame($values, $fact['result']['values']);
        }

    }

    public static function scienceModes(): array
    {
        return ['Default' => [ResponseMode::Default], 'Eco' => [ResponseMode::Eco]];
    }

    #[DataProvider('scienceModes')]
    public function test_completed_science_answers_from_the_receipt_even_if_the_model_attempts_python(ResponseMode $mode): void
    {
        $s = $this->scenario(localOnly: true, responseMode: $mode, prompt: 'Tulis dan jalankan skrip untuk menghitung volume tabung D=0.08 m, L=6 m. Tampilkan volumenya.');
        $ticket = AiScienceExecution::firstOrFail();
        $broker = app(ScienceExecutionBroker::class);
        $claim = $broker->claim($ticket, (string) Str::uuid());
        $broker->submit($ticket, ['attempt' => $claim['attempt'], 'token' => $claim['token'],
            'result' => ['values' => ['V' => .030159], 'checks' => [['name' => 'positive volume', 'passed' => true]]]]);
        $broker->execute($ticket->id);

        $answer = 'Volume yang dilaporkan browser adalah 0,030159 m³.';
        $s['client']->resumeResponses = [
            new LlmResponse(null, [new LlmToolCall('unexpected-code', 'delegate_code_generation', [
                'language' => 'python', 'runtime' => 'cli', 'files' => ['volume.py'],
                'requirements' => ['Print the volume'], 'acceptance_criteria' => ['Runs from the CLI'],
            ])]),
            new LlmResponse("```python\nprint(0.030159)\n```"),
            new LlmResponse($answer),
        ];
        $result = $s['orchestrator']->processRun($s['turn']['run']->id);
        $this->assertSame($answer, $result['reply']);
        $this->assertSame($answer, $result['assistant_message']->content);
        $this->assertDatabaseCount('ai_science_executions', 1);
        $this->assertDatabaseMissing('ai_chat_run_steps', ['tool_name' => 'delegate_code_generation', 'status' => 'completed']);
        foreach (array_slice($s['client']->requests, 2) as $request) {
            $this->assertNotContains('delegate_code_generation', array_column($request['tools'], 'name'));
            $this->assertContains('delegate_science_problem', array_column($request['tools'], 'name'));
            $evidence = collect($request['messages'])->first(fn ($m) => ($m->toolResult['tool_name'] ?? null) === 'delegate_science_problem');
            $this->assertSame(.030159, $evidence->toolResult['result']['result']['values']['V']);
        }
    }

    public static function partialScienceStages(): array
    {
        return [
            'Default, two scripts' => [ResponseMode::Default, 2], 'Eco, two scripts' => [ResponseMode::Eco, 2],
            'Default, three scripts' => [ResponseMode::Default, 3], 'Eco, three scripts' => [ResponseMode::Eco, 3],
        ];
    }

    #[DataProvider('partialScienceStages')]
    public function test_partial_science_can_continue_without_forcing_a_count_or_renewing_deadline(ResponseMode $mode, int $stageCount): void
    {
        // Small arithmetic isolates continuation; this does not assert that a real planner should split it.
        Queue::fake();
        config(['services.ai_science_browser_enabled' => true,
            'services.ai_science_dynamic_enabled' => true, 'services.ai_queue_connection' => 'database']);
        $user = User::factory()->create(['account_status' => 'active', 'role' => 'user', 'email_verified_at' => now()]);
        $client = new class($stageCount) implements LlmClientInterface
        {
            public array $requests = [];

            public function __construct(private int $stageCount) {}

            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                $this->requests[] = compact('messages', 'tools', 'systemInstruction');

                return match (count($this->requests)) {
                    1 => new LlmResponse(null, [new LlmToolCall('first', 'delegate_science_problem', ['problem' => 'Complete the original task.', 'output_names' => []])]),
                    2 => new LlmResponse(json_encode(['status' => 'ready', 'task_label' => 'Menghitung rerata data', 'model' => 'Mean of supplied observations.',
                        'assumptions' => [], 'units' => ['dimensionless'], 'coverage' => 'partial',
                        'partial_scope' => ['completed_tasks' => ['Compute mean'], 'deferred_tasks' => ['Square the computed mean'], 'outputs' => ['mean'], 'reason' => 'Separate checked intermediate for the next stage.'],
                        'program' => ['source' => 'function compute(i){const m=(i.a+i.b)/2;return {values:{mean:m},checks:[{name:"bounds",passed:m>=i.a&&m<=i.b}]}}', 'inputs' => ['a' => 2, 'b' => 4], 'checks' => ['bounds']]])),
                    3 => new LlmResponse(null, [new LlmToolCall('second', 'delegate_science_problem', ['problem' => 'Only square the previously computed mean.',
                        'context' => 'Prior mean=3, dimensionless; bounds check passed; client-reported only, not independently verified.', 'output_names' => []])]),
                    4 => new LlmResponse(json_encode(['status' => 'ready', 'task_label' => 'Menghitung kuadrat rerata', 'model' => 'Square the supplied prior mean; do not recompute its source stage.',
                        ...($this->stageCount === 3 ? ['coverage' => 'partial', 'partial_scope' => [
                            'completed_tasks' => ['Square the mean'], 'deferred_tasks' => ['Add one'], 'outputs' => ['squared_mean'], 'reason' => 'The last stage uses the reported square.',
                        ]] : []),
                        'assumptions' => [], 'units' => ['dimensionless'], 'program' => ['source' => 'function compute(i){const x=i.mean*i.mean;return {values:{squared_mean:x},checks:[{name:"nonnegative",passed:x>=0}]}}',
                            'inputs' => ['mean' => 3], 'checks' => ['nonnegative']]])),
                    5 => $this->stageCount === 2 ? new LlmResponse('Rerata 3 dan kuadratnya 9; hasil klien belum terverifikasi independen.')
                        : new LlmResponse(null, [new LlmToolCall('third', 'delegate_science_problem', ['problem' => 'Add one to the reported square.',
                            'context' => 'Prior squared_mean=9, dimensionless, client-reported only.', 'output_names' => []])]),
                    6 => new LlmResponse(json_encode(['status' => 'ready', 'task_label' => 'Menambahkan satu', 'model' => 'Add one to the reported square.',
                        'assumptions' => [], 'units' => ['dimensionless'], 'program' => ['source' => 'function compute(i){const y=i.square+1;return {values:{total:y},checks:[{name:"inverse",passed:y-1===i.square}]}}',
                            'inputs' => ['square' => 9], 'checks' => ['inverse']]])),
                    7 => new LlmResponse('Rerata 3, kuadrat 9, ditambah satu menjadi 10 menurut hasil klien.'),
                    default => throw new \LogicException('Unexpected planning round.'),
                };
            }
        };
        $this->app->instance(LlmClientInterface::class, $client);
        $orchestrator = app(AiAgentOrchestrator::class);
        $original = 'Hitung rerata data 2 dan 4, lalu kuadratkan reratanya.';
        $stages = ['mean' => 3, 'squared_mean' => 9];
        if ($stageCount === 3) {
            $original .= ' Tambahkan satu ke hasil kuadrat itu.';
            $stages['total'] = 10;
        }
        $turn = $orchestrator->enqueue($user, $original, requestId: (string) Str::uuid(), scienceClient: true, responseMode: $mode);
        $orchestrator->processRun($turn['run']->id);
        $broker = app(ScienceExecutionBroker::class);
        $deadline = null;
        foreach ($stages as $key => $value) {
            $ticket = AiScienceExecution::where('run_id', $turn['run']->id)->latest('id')->firstOrFail();
            if ($deadline !== null) {
                $this->assertEqualsWithDelta(0, $deadline->diffInSeconds($ticket->deadline_at, false), 1);
            }
            $deadline = $ticket->deadline_at;
            $claim = $broker->claim($ticket, (string) Str::uuid());
            $broker->submit($ticket, ['attempt' => $claim['attempt'], 'token' => $claim['token'],
                'result' => ['values' => [$key => $value], 'checks' => [['name' => 'stage check', 'passed' => true]]]]);
            $broker->execute($ticket->id);
            $orchestrator->processRun($turn['run']->id);
        }
        $this->assertCount(2 * $stageCount + 1, $client->requests);
        $this->assertSame('completed', $turn['run']->fresh()->status);
        $this->assertDatabaseCount('ai_science_executions', $stageCount);
        foreach (range(2, 2 * $stageCount, 2) as $index) {
            $tools = array_column($client->requests[$index]['tools'], 'name');
            $this->assertContains('delegate_science_problem', $tools);
            $this->assertNotContains('delegate_code_generation', $tools);
        }
        foreach (range(1, 2 * $stageCount - 1, 2) as $index) {
            $envelope = json_decode($client->requests[$index]['messages'][0]->content, true);
            $this->assertSame($original, $envelope['request']['original_problem']);
            $this->assertSame([], $client->requests[$index]['tools']);
            $this->assertStringContainsString('[SCIENCE TASK OWNERSHIP]', $client->requests[$index]['systemInstruction']);
        }
        $second = json_decode($client->requests[3]['messages'][0]->content, true)['request'];
        $this->assertSame('Only square the previously computed mean.', $second['problem']);
        $this->assertStringContainsString('client-reported only', $second['context']);
        $this->assertStringContainsString('3', $second['context']);
    }

    public function test_tier2_unreachable_falls_back_to_client_script_when_browser_available(): void
    {
        Queue::fake();
        \Illuminate\Support\Facades\Http::fake([
            'http://science-sandbox:8090/execute' => fn () => throw new \Illuminate\Http\Client\ConnectionException('Connection refused'),
        ]);
        config([
            'services.ai_science_browser_enabled' => true,
            'services.ai_science_dynamic_enabled' => true,
            'ai_science.tier0.enabled' => false,
            'ai_science.tier1.enabled' => false,
            'ai_science.tier2.enabled' => true,
            'ai_science.tier2.url' => 'http://science-sandbox:8090',
            'ai_science.tier2.token' => 'test-secret',
            'ai_science.routing.fallback_to_client_script' => true,
            'services.ai_queue_connection' => 'database',
        ]);

        $user = User::factory()->create(['account_status' => 'active', 'role' => 'user', 'email_verified_at' => now()]);
        UserAiAssistant::create(['user_id' => $user->id, 'assistant_name' => 'Test', 'personality_tone' => 'friendly_peer', 'thinking_effort' => 'low']);

        $client = new class implements LlmClientInterface
        {
            public array $requests = [];

            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                $this->requests[] = compact('messages', 'tools', 'systemInstruction');
                if (count($this->requests) === 1) {
                    return new LlmResponse(null, [new LlmToolCall('t2_call', 'delegate_science_problem', [
                        'problem' => 'Compute 2 + 2.',
                        'python_code' => 'result = {"values": {"value": 4}}',
                    ])], usage: new LlmTokenUsage(50, 10, 60));
                }

                return new LlmResponse(json_encode([
                    'status' => 'ready',
                    'task_label' => 'Menghitung penjumlahan',
                    'model' => 'Simple arithmetic fallback.',
                    'assumptions' => [],
                    'units' => [],
                    'program' => [
                        'source' => 'function compute(i){return {values:{value:2+2},checks:[{name:"ok",passed:true}]}}',
                        'inputs' => [],
                        'checks' => ['ok'],
                    ],
                ]), usage: new LlmTokenUsage(80, 20, 100));
            }
        };
        $this->app->instance(LlmClientInterface::class, $client);

        $orchestrator = app(AiAgentOrchestrator::class);
        $turn = $orchestrator->enqueue($user, 'Hitung 2 + 2.', requestId: (string) Str::uuid(), scienceClient: true, responseMode: ResponseMode::Eco);
        $processed = $orchestrator->processRun($turn['run']->id);

        $this->assertSame('awaiting_science', $processed['phase']);
        $this->assertCount(2, $client->requests);
        $ticket = AiScienceExecution::firstOrFail();
        $this->assertSame('tier2_sandbox_unreachable', $ticket->private_payload['plan']['routing_reason']);
        $this->assertSame('client_script', $ticket->private_payload['plan']['execution_mode']);
    }
}
