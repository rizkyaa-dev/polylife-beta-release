<?php

namespace App\Services\Ai\Orchestration;

use App\Models\AiChatMessage;
use App\Models\AiChatRunStep;
use App\Models\AiChatSession;
use App\Models\User;
use App\Services\Ai\ActionProposalExecutor;
use App\Services\Ai\Actions\AiWriteActionRegistry;
use App\Services\Ai\AiCodeGenerationAgent;
use App\Services\Ai\AiCodingDelegation;
use App\Services\Ai\AiCodingInstructionRouter;
use App\Services\Ai\AiCodingPromptBuilder;
use App\Services\Ai\AiInferencePolicy;
use App\Services\Ai\AiToolRegistry;
use App\Services\Ai\Design\AiDesignArtifactEvaluator;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmToolCall;
use App\Services\Ai\Eco\EcoContextTools;
use App\Services\Ai\Eco\EcoToolSelector;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiActionException;
use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\Client\ClientComputationAgent;
use App\Services\Ai\Science\Contracts\ScienceExecutionTier;
use App\Services\Ai\Science\Routing\ScienceTierRouter;
use App\Services\Ai\Science\ScienceContractStore;
use App\Services\Ai\Science\ScienceExecutionBroker;
use App\Services\Ai\Science\ScienceTaskPolicy;
use App\Services\Ai\Science\Tier0\Tier0ExpressionRunner;
use App\Services\Ai\Science\Tier2\ScienceSandboxClient;
use App\Services\Ai\ToolActivityPresenter;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class AiToolCallDispatcher
{
    public function __construct(
        private readonly AiToolRegistry $toolRegistry,
        private readonly AiWriteActionRegistry $writeActions,
        private readonly ToolActivityPresenter $toolActivityPresenter,
        private readonly AiInferencePolicy $inferencePolicy,
        private readonly AiCodingInstructionRouter $codingInstructionRouter,
        private readonly AiCodingDelegation $codingDelegation,
        private readonly AiCodeGenerationAgent $codeGenerationAgent,
        private readonly AiDesignArtifactEvaluator $designEvaluator,
        private readonly AiScienceDelegation $scienceDelegation,
        private readonly ScienceContractStore $scienceContracts,
        private readonly ScienceExecutionBroker $scienceBroker,
        private readonly ClientComputationAgent $clientComputation,
        private readonly ScienceTierRouter $scienceRouter,
        private readonly Tier0ExpressionRunner $tier0Runner,
        private readonly ScienceSandboxClient $tier2Sandbox,
        private readonly EcoContextTools $ecoContextTools,
        private readonly EcoToolSelector $ecoTools,
        private readonly AiRunRuntime $runtime,
    ) {}

    public function dispatch(AiTurnState $state, LlmToolCall $call, int $roundToolCalls): AiToolCallOutcome
    {
        $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);

        $toolStep = $this->runtime->startStep(
            $state->run->id,
            $state->nextStepSequence(),
            'tool_call',
            $this->toolActivityPresenter->label($call->name),
            $call->name
        );
        $toolStartedAt = microtime(true);
        $invocationKey = $this->toolInvocationKey($call->name, $call->arguments);

        $outcome = $this->executeCall($state, $toolStep, $call, $invocationKey, $roundToolCalls);
        if ($outcome->kind !== AiToolCallOutcome::KIND_TOOL_RESULT) {
            return $outcome;
        }

        $this->recordToolStepAndHistory($state, $toolStep, $call, $outcome->toolResult ?? [], $toolStartedAt);

        return $outcome;
    }

    private function executeCall(
        AiTurnState $state,
        AiChatRunStep $toolStep,
        LlmToolCall $call,
        string $invocationKey,
        int $roundToolCalls
    ): AiToolCallOutcome {
        if ($call->argumentError !== null) {
            return AiToolCallOutcome::toolResult([
                'status' => 'invalid_arguments',
                'message' => $call->argumentError,
            ]);
        }

        if ($state->ecoPolicy !== null && in_array($call->name, [EcoToolSelector::DISCOVER, EcoToolSelector::RECALL], true)) {
            return AiToolCallOutcome::toolResult($this->handleEcoContextTool($state, $call, $invocationKey, $roundToolCalls));
        }

        if ($call->name === AiCodingDelegation::TOOL_NAME) {
            return $this->handleCodingDelegation($state, $toolStep, $call, $roundToolCalls);
        }

        if ($call->name === AiScienceDelegation::TOOL_NAME) {
            return $this->handleScienceDelegation($state, $toolStep, $call, $invocationKey, $roundToolCalls);
        }

        if (array_key_exists($invocationKey, $state->toolResultsByInvocation)) {
            return AiToolCallOutcome::toolResult([
                'status' => 'duplicate_tool_call',
                'message' => 'Tool dengan argumen identik sudah dijalankan pada respons ini. Gunakan hasil sebelumnya dan lanjutkan ke jawaban.',
                'previous_result' => $state->toolResultsByInvocation[$invocationKey],
            ]);
        }

        return AiToolCallOutcome::toolResult($this->handleWorkspaceTool($state, $call, $invocationKey));
    }

    /** @return array<string, mixed> */
    private function handleEcoContextTool(
        AiTurnState $state,
        LlmToolCall $call,
        string $invocationKey,
        int $roundToolCalls
    ): array {
        if (array_key_exists($invocationKey, $state->toolResultsByInvocation)) {
            return $state->toolResultsByInvocation[$invocationKey];
        }

        try {
            if ($call->name === EcoToolSelector::DISCOVER) {
                $additional = $this->ecoContextTools->discover($call->arguments);
                $state->tools = $this->ecoTools->merge($state->tools, $additional);
                $result = ['status' => 'tools_available', 'tool_names' => array_column($additional, 'name')];
            } else {
                $result = $this->ecoContextTools->recall($state->user, $state->session, $state->parentId, $call->arguments, $state->ecoPolicy);
                foreach ($result['messages'] as $source) {
                    if ($source['artifact']) {
                        $state->sourceArtifacts->put($source['message_id'], (new AiChatMessage)->forceFill([
                            'id' => $source['message_id'],
                            'content' => $source['content'],
                        ]));
                    }
                }
            }

            $state->toolResultsByInvocation[$invocationKey] = $result;
            // One preparation round does not consume a workspace/science reasoning round.
            // Tool-count limits and the original deadline still apply.
            if ($roundToolCalls === 1) {
                $state->ecoContextRoundCredit = 1;
            }

            return $result;
        } catch (ValidationException $exception) {
            return ['status' => 'invalid_arguments', 'errors' => $exception->errors()];
        }
    }

    private function handleCodingDelegation(
        AiTurnState $state,
        AiChatRunStep $toolStep,
        LlmToolCall $call,
        int $roundToolCalls
    ): AiToolCallOutcome {
        if (! $state->codingDelegationEnabled) {
            return AiToolCallOutcome::toolResult([
                'status' => 'action_rejected',
                'message' => $state->isCompactEco
                    ? 'Agen coding tidak aktif pada Mode Eco. Tulis atau revisi kode secara langsung pada jawaban Anda tanpa memanggil delegate_code_generation.'
                    : 'Agen coding sedang dinonaktifkan. Tulis atau revisi kode secara langsung pada jawaban Anda tanpa memanggil delegate_code_generation.',
            ]);
        }

        if ($state->scienceAnswerOnly) {
            return AiToolCallOutcome::toolResult([
                'status' => 'invalid_arguments',
                'message' => ScienceTaskPolicy::ANSWER_INSTRUCTION,
            ]);
        }

        try {
            if ($roundToolCalls !== 1) {
                throw ValidationException::withMessages(['delegation' => 'Selesaikan tool workspace terlebih dahulu; delegasi harus dipanggil sendiri.']);
            }

            $brief = $this->codingDelegation->brief($call->arguments, $state->userPrompt, $this->codingInstructionRouter);
            $scienceId = $call->arguments['science_step_id'] ?? null;
            $scienceContract = $scienceId === null ? null : $this->scienceContracts->resolve((int) $scienceId, $state->availableScience);
            $sourceId = $call->arguments['source_message_id'] ?? null;
            $source = $sourceId === null ? null : $state->sourceArtifacts->get($sourceId);

            if ($sourceId !== null && $source === null && $state->ecoPolicy !== null) {
                // A science checkpoint can outlive the initial artifact window.
                $source = $this->ecoContextTools->artifact($state->user, $state->session, $state->parentId, (int) $sourceId, $state->ecoPolicy);
            }
            if ($sourceId !== null && $source === null) {
                throw ValidationException::withMessages(['source_message_id' => 'Artefak tidak tersedia pada cabang ini.']);
            }
            if ($source !== null && mb_strlen($source->content) > 120000) {
                throw ValidationException::withMessages(['source_message_id' => 'Artefak terlalu besar untuk revisi dalam satu turn. Minta pengguna membatasi bagian yang direvisi.']);
            }

            // Promote only validated coding work; anchor to run start so repeated delegations cannot renew indefinitely.
            $coderEffort = $state->thinkingEffort->clampTo(ThinkingEffort::codingCap());
            $codingRunTimeout = $this->inferencePolicy->runTimeoutSeconds($state->thinkingEffort, true);
            $state->deadlineAt = $state->runStartedAt + $codingRunTimeout;
            $this->runtime->heartbeat($state->run, $state->deadlineAt);

            // Stream silently when run streaming is enabled so long coding calls keep the connection alive
            // and honor mid-generation cancellation/deadline checks without leaking unvalidated code previews.
            $coderKeepAliveObserver = $state->run->stream_reply
                ? static function (?string $text): void {}
                : null;

            $coderOptions = $this->runtime->observedOptions(
                $this->runtime->requestOptions($coderEffort, $state->deadlineAt, max(0, (int) config('services.ai_coding_output_tokens', 16384)), true),
                $state->run,
                $toolStep,
                $state->expectedAttempt,
                $coderKeepAliveObserver
            );

            // Retain the validated brief privately even when generation fails.
            $toolStep->update([
                'public_metadata' => [
                    'outcome' => 'started',
                    'language' => $brief->language,
                    'runtime' => $brief->runtime,
                    'prompt_version' => AiCodingPromptBuilder::VERSION,
                ],
                'private_payload' => [
                    'coding_brief' => $brief->toArray(),
                    'source_message_id' => $sourceId,
                    'science_contract' => $scienceContract,
                    'execution_policy' => [
                        'thinking_effort' => $coderEffort->value,
                        'requested_thinking_effort' => $state->thinkingEffort->value,
                        'request_timeout_seconds' => $coderOptions->timeoutSeconds,
                        'run_timeout_seconds' => $codingRunTimeout,
                    ],
                ],
            ]);

            $generated = $this->runtime->performModelCall(
                $toolStep,
                fn () => $this->codeGenerationAgent->generate(
                    $state->userPrompt,
                    $brief,
                    $this->codingInstructionRouter->forLanguage($brief->language),
                    $coderOptions,
                    $source?->content,
                    $scienceContract
                )
            );
            $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);

            $toolStep->update([
                'public_metadata' => array_merge($toolStep->fresh()->public_metadata ?? [], [
                    'outcome' => 'completed',
                    'language' => $brief->language,
                    'runtime' => $brief->runtime,
                    'prompt_version' => AiCodingPromptBuilder::VERSION,
                ]),
                'private_payload' => array_merge($toolStep->private_payload, [
                    'design_review' => $this->designEvaluator->evaluate((string) $generated->content),
                ]),
            ]);

            return AiToolCallOutcome::completedReply((string) $generated->content, $generated->reasoningContent);
        } catch (ValidationException $exception) {
            return AiToolCallOutcome::toolResult([
                'status' => 'invalid_arguments',
                'message' => 'Perbaiki brief delegasi sebelum mencoba kembali.',
                'errors' => $exception->errors(),
            ]);
        }
    }

    private function handleScienceDelegation(
        AiTurnState $state,
        AiChatRunStep $toolStep,
        LlmToolCall $call,
        string $invocationKey,
        int $roundToolCalls
    ): AiToolCallOutcome {
        // Persist science evidence rules with the checkpoint before any browser suspension.
        $state->attachScienceEvidence($this->scienceDelegation);

        if (array_key_exists($invocationKey, $state->toolResultsByInvocation)) {
            return AiToolCallOutcome::toolResult($state->toolResultsByInvocation[$invocationKey]);
        }

        try {
            $scienceRequest = $this->scienceDelegation->request(
                $call->arguments,
                $state->userPrompt,
                $state->userLineageContents()
            );
            if ($roundToolCalls !== 1) {
                throw ValidationException::withMessages(['delegation' => 'Scientific delegation must be called alone after collecting required facts.']);
            }

            if ($state->scienceAnswerOnly === null) {
                $state->scienceAnswerOnly = ! isset($scienceRequest['software_request']);
                if ($state->scienceAnswerOnly) {
                    $state->tools = array_values(array_filter(
                        $state->tools,
                        fn (array $tool): bool => $tool['name'] !== AiCodingDelegation::TOOL_NAME
                    ));
                }
            }

            $specialistThinkingEffort = $state->specialistThinkingEffort();
            $state->deadlineAt = max(
                $state->deadlineAt,
                $state->runStartedAt + $this->inferencePolicy->scienceRunTimeoutSeconds($specialistThinkingEffort)
            );
            $this->runtime->heartbeat($state->run, $state->deadlineAt);
            $toolStep->update(['private_payload' => ['science_request' => $scienceRequest]]);

            $scienceOptions = $this->runtime->observedOptions(
                $this->runtime->requestOptions($specialistThinkingEffort, $state->deadlineAt, 8192, true),
                $state->run,
                $toolStep,
                $state->expectedAttempt
            );

            $selectedTier = $this->scienceRouter->select(
                $scienceRequest,
                hasClientRunner: (bool) $state->run->science_client,
                clientSupportsPyodide: false,
            );

            $result = match ($selectedTier) {
                ScienceExecutionTier::Tier0Expression => $this->tier0Runner->evaluate(
                    expression: (string) $scienceRequest['expression'],
                    variables: is_array($scienceRequest['variables'] ?? null) ? $scienceRequest['variables'] : [],
                    targetUnit: isset($scienceRequest['target_unit']) ? (string) $scienceRequest['target_unit'] : null,
                    outputKey: ($scienceRequest['output_names'][0] ?? null) ?: 'value',
                )->toToolPayload(),
                ScienceExecutionTier::Tier2Sandbox => $this->tier2Sandbox->execute([
                    'code' => (string) ($scienceRequest['python_code'] ?? ''),
                    'inputs' => is_array($scienceRequest['variables'] ?? null) ? $scienceRequest['variables'] : [],
                ])->toToolPayload(),
                ScienceExecutionTier::ClientScript => $this->runtime->performModelCall(
                    $toolStep,
                    fn () => $this->clientComputation->planLocal($scienceRequest, $scienceOptions)
                ),
                ScienceExecutionTier::Tier1Pyodide, ScienceExecutionTier::Unsupported => [
                    'status' => 'unsupported',
                    'result' => null,
                    'model_verification' => 'unverified',
                    'model' => $this->tier2Sandbox->isEnabled() && trim((string) ($scienceRequest['python_code'] ?? '')) === ''
                        ? 'No compatible execution tier matched this brief. Supply python_code for the Tier 2 sandbox'.($this->tier0Runner->isEnabled() ? ' or expression for fast Tier 0 evaluation.' : '.')
                        : 'No compatible scientific execution tier is enabled for this request; no server fallback is permitted.',
                ],
            };
            $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);

            $canFallbackToClient = (bool) config('ai_science.routing.fallback_to_client_script', true)
                && (bool) $state->run->science_client
                && (bool) config('services.ai_science_browser_enabled', false)
                && (bool) config('services.ai_science_dynamic_enabled', false);

            $tier2Error = strtolower((string) ($result['error'] ?? ''));
            $tier2Exec = is_array($result['execution'] ?? null) ? $result['execution'] : [];
            $tier2FallbackReason = match (true) {
                str_contains($tier2Error, 'unreachable') => 'tier2_sandbox_unreachable',
                (bool) ($tier2Exec['sandbox_busy'] ?? false)
                    || in_array((int) ($tier2Exec['http_status'] ?? 0), [429, 503], true) => 'tier2_sandbox_busy',
                ($tier2Exec['sandbox_status'] ?? null) === 'timeout' => 'tier2_sandbox_timeout',
                default => null,
            };

            if ($selectedTier === ScienceExecutionTier::Tier2Sandbox
                && ($result['status'] ?? null) === 'unsupported'
                && $tier2FallbackReason !== null
                && $canFallbackToClient) {
                $fallbackPlan = $this->runtime->performModelCall(
                    $toolStep,
                    fn () => $this->clientComputation->plan($scienceRequest, [
                        'status' => 'unsupported',
                        'model' => 'Tier 2 Python scientific sandbox is temporarily unavailable. Prepare the requested computation directly for the isolated client JavaScript sandbox, or clarify/refuse if unsuitable.',
                        'capability_gaps' => [$tier2FallbackReason],
                    ], $scienceOptions)
                );
                $fallbackPlan['routing_reason'] = $tier2FallbackReason;
                $result = $fallbackPlan;
                $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);
            }

            if ($state->run->science_client && $result['status'] === 'ready') {
                $this->scienceBroker->suspend(
                    $state->run,
                    $toolStep,
                    $result,
                    $state->toCheckpointPayload($invocationKey, $call->id),
                    $state->deadlineAt
                );

                return AiToolCallOutcome::awaitingScience();
            }

            $toolStep->update([
                'status' => ($result['status'] ?? null) === 'computed' ? 'completed' : $toolStep->status,
                'private_payload' => array_merge($toolStep->private_payload ?? [], $result),
            ]);
            if ($this->scienceContracts->isUsable($toolStep->fresh())) {
                $result['science_step_id'] = $toolStep->id;
                $toolStep->update(['private_payload' => array_merge($toolStep->private_payload ?? [], ['science_step_id' => $toolStep->id])]);
                $state->availableScience->put($toolStep->id, $toolStep->fresh());
            } else {
                unset($result['science_step_id']);
            }
            $state->toolResultsByInvocation[$invocationKey] = $result;

            return AiToolCallOutcome::toolResult($result);
        } catch (ValidationException $exception) {
            return AiToolCallOutcome::toolResult([
                'status' => 'invalid_arguments',
                'errors' => $exception->errors(),
                'message' => 'Scientific model or inputs were invalid; no verified result is available.',
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function handleWorkspaceTool(AiTurnState $state, LlmToolCall $call, string $invocationKey): array
    {
        $tool = $this->toolRegistry->find($call->name);
        if (! $tool) {
            $result = ['error' => "Tool '{$call->name}' tidak dikenali."];
        } else {
            try {
                if ($tool->isMutating()) {
                    $proposalData = $tool->execute($state->user, $call->arguments);
                    $proposalData['payload'] = $this->writeActions->validatePayload(
                        $call->name,
                        (array) ($proposalData['payload'] ?? []),
                        $state->user
                    );
                    $prepared = $this->prepareSignedProposal($state->user, $state->session, $proposalData);
                    $state->proposals[] = $prepared['response'];
                    $state->proposalRows[] = $prepared['row'];

                    $result = [
                        'status' => 'proposal_created',
                        'message' => "Proposal aksi {$call->name} berhasil dibuat dan membutuhkan konfirmasi pengguna.",
                        'summary' => $prepared['response']['summary'],
                    ];
                } else {
                    $result = $tool->execute($state->user, $call->arguments);
                }
            } catch (ValidationException|InvalidFormatException $exception) {
                $result = [
                    'status' => 'invalid_arguments',
                    'message' => 'Argumen tool tidak valid. Perbaiki data sebelum mencoba kembali.',
                    'errors' => $exception instanceof ValidationException ? $exception->errors() : [],
                ];
            } catch (AiActionException $exception) {
                $result = [
                    'status' => 'action_rejected',
                    'message' => $exception->getMessage(),
                ];
            } catch (Throwable $exception) {
                report($exception);
                $result = $this->toolExecutionFailure($call->name);
            }
        }

        $state->toolResultsByInvocation[$invocationKey] = $result;

        return $result;
    }

    /** @param  array<string, mixed>  $result */
    private function recordToolStepAndHistory(
        AiTurnState $state,
        AiChatRunStep $toolStep,
        LlmToolCall $call,
        array $result,
        float $toolStartedAt
    ): void {
        $toolFailed = array_key_exists('error', $result)
            || in_array($result['status'] ?? null, ['invalid_arguments', 'action_rejected', 'tool_execution_failed'], true);

        $toolStep->update([
            'status' => $toolFailed ? 'failed' : 'completed',
            'duration_ms' => $this->runtime->elapsedMilliseconds($toolStartedAt),
            'public_metadata' => array_merge($toolStep->fresh()->public_metadata ?? [], [
                'outcome' => $toolFailed ? 'failed' : 'completed',
            ]),
            'private_payload' => $call->name === AiScienceDelegation::TOOL_NAME
                ? array_merge($toolStep->private_payload ?? [], $result)
                : $result,
        ]);
        $this->runtime->heartbeat($state->run, $state->deadlineAt);

        $state->messageHistory[] = new LlmMessage(
            role: 'tool',
            content: null,
            toolCalls: [],
            toolResult: [
                'call_id' => $call->id,
                'tool_name' => $call->name,
                'result' => $call->name === AiScienceDelegation::TOOL_NAME
                    ? $this->scienceDelegation->toolResult($result, $state->ecoPolicy !== null)
                    : $result,
            ]
        );
    }

    /** @param  array<string, mixed>  $arguments */
    private function toolInvocationKey(string $toolName, array $arguments): string
    {
        $canonicalArguments = ActionProposalExecutor::canonicalizePayload($arguments);

        return hash('sha256', $toolName."\0".json_encode($canonicalArguments, JSON_THROW_ON_ERROR));
    }

    /** @return array{status: string, message: string, tool_name: string} */
    private function toolExecutionFailure(string $toolName): array
    {
        return [
            'status' => 'tool_execution_failed',
            'message' => 'Data workspace belum dapat dimuat. Jangan mengarang hasil; lanjutkan dengan informasi yang tersedia.',
            'tool_name' => $toolName,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{response: array<string, mixed>, row: array<string, mixed>}
     */
    private function prepareSignedProposal(User $user, AiChatSession $session, array $data): array
    {
        $actionId = 'act_'.Str::lower(Str::random(16));
        $expiresAt = now()->addMinutes(15);
        $payloadJson = $data['payload'] ?? [];
        $toolName = $data['tool_name'] ?? 'unknown';

        $canonicalPayload = ActionProposalExecutor::canonicalizePayload($payloadJson);
        $signature = hash_hmac(
            'sha256',
            $actionId.'|'.$user->id.'|'.$toolName.'|'.json_encode($canonicalPayload),
            (string) config('app.key')
        );

        $row = [
            'action_id' => $actionId,
            'session_id' => $session->id,
            'user_id' => $user->id,
            'tool_name' => $toolName,
            'summary' => $data['summary'] ?? 'Usulan perubahan data',
            'payload_json' => $payloadJson,
            'signature' => $signature,
            'status' => 'pending',
            'expires_at' => $expiresAt,
        ];

        return [
            'response' => [
                'action_id' => $actionId,
                'tool_name' => $toolName,
                'summary' => $row['summary'],
                'payload' => $payloadJson,
                'signature' => $signature,
                'expires_at' => $expiresAt->toIso8601String(),
            ],
            'row' => $row,
        ];
    }
}
