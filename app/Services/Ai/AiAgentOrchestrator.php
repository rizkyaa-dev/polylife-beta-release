<?php

namespace App\Services\Ai;

use App\Jobs\RefreshEcoConversationMemory;
use App\Models\AiActionProposal;
use App\Models\AiChatBranch;
use App\Models\AiChatMessage;
use App\Models\AiChatRun;
use App\Models\AiChatRunStep;
use App\Models\AiChatSession;
use App\Models\AiScienceExecution;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\Actions\AiWriteActionRegistry;
use App\Services\Ai\Design\AiDesignArtifactEvaluator;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Eco\EcoContextAssembler;
use App\Services\Ai\Eco\EcoContextPolicy;
use App\Services\Ai\Eco\EcoContextTools;
use App\Services\Ai\Eco\EcoToolSelector;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiEcoUnavailableException;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Exceptions\AiRunCancelledException;
use App\Services\Ai\Science\AiScienceAgent;
use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\Client\ClientComputationAgent;
use App\Services\Ai\Science\Client\ScienceCapabilityTelemetry;
use App\Services\Ai\Science\ScienceCheckpoint;
use App\Services\Ai\Science\ScienceContractStore;
use App\Services\Ai\Science\ScienceExecutionBroker;
use App\Services\Ai\Science\ScienceTaskPolicy;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiAgentOrchestrator
{
    private const MAX_TOOL_ROUNDS = 4;

    public function __construct(
        private readonly LlmInference $llmClient,
        private readonly AiToolRegistry $toolRegistry,
        private readonly AiWriteActionRegistry $writeActions,
        private readonly AiSystemInstructionBuilder $instructionBuilder,
        private readonly AiConversationBranchService $branchService,
        private readonly ConversationContextAssembler $contextAssembler,
        private readonly ToolActivityPresenter $toolActivityPresenter,
        private readonly AiToolSelectionService $toolSelection,
        private readonly AiInferencePolicy $inferencePolicy,
        private readonly AiRunStateManager $runStateManager,
        private readonly AiRunDispatcher $runDispatcher,
        private readonly AiCodingInstructionRouter $codingInstructionRouter,
        private readonly AiCodingDelegation $codingDelegation,
        private readonly AiCodeGenerationAgent $codeGenerationAgent,
        private readonly AiDesignArtifactEvaluator $designEvaluator,
        private readonly AiScienceAgent $scienceAgent,
        private readonly AiScienceDelegation $scienceDelegation,
        private readonly ScienceContractStore $scienceContracts,
        private readonly ScienceExecutionBroker $scienceBroker,
        private readonly ClientComputationAgent $clientComputation,
        private readonly ScienceCapabilityTelemetry $scienceTelemetry,
        private readonly AiTokenAccounting $tokenAccounting,
        private readonly EcoContextAssembler $ecoContext,
        private readonly EcoToolSelector $ecoTools,
        private readonly EcoContextTools $ecoContextTools
    ) {}

    /**
     * @return array{
     *     session: AiChatSession,
     *     reply: string,
     *     proposals: list<array<string, mixed>>
     * }
     */
    public function handle(User $user, string $userPrompt, ?int $sessionId = null, ResponseMode $responseMode = ResponseMode::Default): array
    {
        $turn = $this->branchService->beginTurn($user, $userPrompt, $sessionId, responseMode: $responseMode);

        return $this->runTurn($user, $userPrompt, $turn);
    }

    /** @return array{session: AiChatSession, branch: AiChatBranch, user_message: AiChatMessage, run: AiChatRun} */
    public function enqueue(User $user, string $userPrompt, ?int $sessionId = null, ?string $requestId = null, bool $scienceClient = false, ResponseMode $responseMode = ResponseMode::Default, bool $streamReply = false): array
    {
        $turn = $this->branchService->beginTurn($user, $userPrompt, $sessionId, requestId: $requestId, scienceClient: $scienceClient, responseMode: $responseMode, streamReply: $streamReply);
        if ($turn['is_new'] ?? true) {
            $this->dispatchTurn($turn['run'], $user);
        }

        return $turn;
    }

    /**
     * @return array<string, mixed>
     */
    public function edit(User $user, int $messageId, string $userPrompt, ResponseMode $responseMode = ResponseMode::Default): array
    {
        $message = AiChatMessage::query()
            ->whereKey($messageId)
            ->whereHas('session', fn ($query) => $query->where('user_id', $user->id))
            ->firstOrFail();
        $turn = $this->branchService->beginTurn($user, $userPrompt, $message->session_id, $message->id, responseMode: $responseMode);

        return $this->runTurn($user, $userPrompt, $turn);
    }

    /** @return array{session: AiChatSession, branch: AiChatBranch, user_message: AiChatMessage, run: AiChatRun} */
    public function enqueueEdit(User $user, int $messageId, string $userPrompt, ?string $requestId = null, bool $scienceClient = false, ResponseMode $responseMode = ResponseMode::Default): array
    {
        $message = AiChatMessage::query()
            ->whereKey($messageId)
            ->whereHas('session', fn ($query) => $query->where('user_id', $user->id))
            ->firstOrFail();
        $turn = $this->branchService->beginTurn($user, $userPrompt, $message->session_id, $message->id, $requestId, $scienceClient, $responseMode);
        if ($turn['is_new'] ?? true) {
            $this->dispatchTurn($turn['run'], $user);
        }

        return $turn;
    }

    /** @return array<string, mixed>|null */
    public function processRun(int $runId, ?callable $onClaim = null, ?string $claimToken = null): ?array
    {
        $resume = null;
        $run = DB::transaction(function () use ($runId, &$resume, $claimToken): ?AiChatRun {
            $run = AiRunLock::find($runId);
            if (! $run || $run->status !== 'running') {
                return null;
            }
            if ($run->science_execution_id) {
                $execution = AiScienceExecution::query()->where('run_id', $run->id)->lockForUpdate()->find($run->science_execution_id);
                if (! $execution || $execution->status !== 'ready') {
                    return null;
                }
                if ($execution->deadline_at->lessThanOrEqualTo(now())) {
                    $this->runStateManager->fail($run, 'science_execution_expired', true);

                    return null;
                }
                $resume = $execution;
                $execution->update(['status' => 'resuming', 'lease_expires_at' => $execution->deadline_at->copy()->addSeconds(30)]);
            } elseif ($run->heartbeat_at !== null) {
                return null;
            }
            $run->update([
                'attempts' => $run->attempts + 1,
                'claim_token' => $claimToken,
                'heartbeat_at' => now(),
                'lease_expires_at' => now()->addMinutes(6),
                'error_code' => null,
                'retryable' => false,
            ]);

            return $run;
        });
        if (! $run) {
            return null;
        }
        if ($onClaim !== null) {
            $onClaim($run->attempts);
        }

        $run->load(['session.user', 'branch', 'userMessage']);
        if (! $run->session || ! $run->session->user || ! $run->branch || ! $run->userMessage) {
            throw new \RuntimeException('Run AI tidak memiliki relasi percakapan yang lengkap.');
        }

        try {
            return $this->runTurn($run->session->user, $run->userMessage->content, [
                'session' => $run->session,
                'branch' => $run->branch,
                'user_message' => $run->userMessage,
                'run' => $run,
                'parent_id' => $run->userMessage->parent_message_id,
            ], $resume);
        } catch (AiRunCancelledException) {
            return null;
        }
    }

    /**
     * @param  array{session: AiChatSession, branch: AiChatBranch, user_message: AiChatMessage, run: AiChatRun, parent_id: ?int}  $turn
     * @return array<string, mixed>
     */
    private function runTurn(User $user, string $userPrompt, array $turn, ?AiScienceExecution $resume = null): array
    {
        $session = $turn['session'];
        $branch = $turn['branch'];
        $userMessage = $turn['user_message'];
        $run = $turn['run'];
        $expectedAttempt = (int) $run->attempts;
        $startedAt = microtime(true);
        $run->update(['heartbeat_at' => now(), 'lease_expires_at' => now()->addMinutes(6)]);

        $assistant = UserAiAssistant::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'assistant_name' => 'PolyBot',
                'personality_tone' => 'friendly_peer',
            ]
        );

        $ecoPolicy = EcoContextPolicy::fromArray($run->context_policy);
        $isExplicitEco = $run->response_mode === ResponseMode::Eco->value;
        // Default runs admitted before the promotion have no compact context policy.
        if ($ecoPolicy === null && ($isExplicitEco || $run->context_policy !== null)) {
            Log::warning('ai.eco.policy_unsupported', ['run_id' => $run->id, 'request_id' => $run->request_id]);
            $this->runStateManager->fail($run, $isExplicitEco ? 'eco_unavailable' : 'run_failed', false, $this->elapsedMilliseconds($startedAt), $expectedAttempt);
            throw new AiEcoUnavailableException('persisted_policy_unavailable');
        }
        $isCompactEco = $ecoPolicy !== null && $ecoPolicy->instructionProfile === EcoContextPolicy::COMPACT_INSTRUCTIONS;
        if ($ecoPolicy === null) {
            $systemInstruction = $this->instructionBuilder->build($user, $assistant).$this->codingDelegation->instruction().$this->scienceDelegation->instruction();
        } else {
            $delegationInstructions = $isCompactEco
                ? $this->codingDelegation->compactEcoInstruction().$this->scienceDelegation->compactEcoInstruction()
                : $this->codingDelegation->ecoInstruction().$this->scienceDelegation->ecoInstruction();
            $systemInstruction = $this->instructionBuilder->buildEco(
                $user,
                $assistant,
                $delegationInstructions,
                compact: $isCompactEco,
            );
        }
        $minimumOutputTokens = 0;
        $thinkingEffort = app(\App\Services\Ai\Subscription\AiEntitlementGuard::class)
            ->clampThinkingEffort($user, $assistant->thinking_effort ?? ThinkingEffort::High);
        $rootThinkingEffort = $this->effectiveRootEffort($thinkingEffort, $isCompactEco);
        $runStartedAt = hrtime(true) / 1_000_000_000;
        $deadlineAt = $runStartedAt + $this->inferencePolicy->runTimeoutSeconds($thinkingEffort);
        $run->update(['lease_expires_at' => now()->addSeconds($this->inferencePolicy->runTimeoutSeconds($thinkingEffort) + 30)]);

        $lineage = $this->branchService->recentLineage($session, $turn['parent_id']);
        $availableScience = $this->scienceContracts->ancestors($lineage);
        $ecoScienceEvidenceLoaded = false;
        if ($availableScience->isNotEmpty()) {
            $systemInstruction .= "\nScientific contract step IDs available on this branch: ".implode(', ', $availableScience->keys()->all()).'. Use science_step_id when implementing a calculator from one of these results.';
            if ($ecoPolicy !== null) {
                $systemInstruction .= $this->scienceDelegation->ecoEvidenceInstruction();
                $ecoScienceEvidenceLoaded = true;
            }
        }
        $sourceArtifacts = $lineage->filter(fn (AiChatMessage $message) => $message->role === 'assistant'
            && $message->status === 'completed' && (str_contains($message->content, '```') || str_contains($message->content, '~~~')))->keyBy('id');
        if ($sourceArtifacts->isNotEmpty()) {
            $systemInstruction .= "\nArtefak pada cabang ini (ID pesan asisten, urutan lama ke baru): ".implode(', ', $sourceArtifacts->keys()->all());
        }
        $contextMetadata = null;
        if ($ecoPolicy === null) {
            $messageHistory = $this->contextAssembler->assemble($lineage, $branch);
            $messageHistory[] = new LlmMessage(role: 'user', content: $userPrompt);
            $tools = [...$this->toolSelection->declarations($userPrompt, $messageHistory), $this->codingDelegation->declaration(), $this->scienceDelegation->declaration()];
        } elseif ($resume === null) {
            $recentUsers = $lineage->where('status', 'completed')->where('role', 'user')->take(-2)
                ->map(fn ($message) => new LlmMessage('user', $message->content))->values()->all();
            $tools = $this->ecoTools->declarations($userPrompt, $recentUsers, compact: $isCompactEco);
            $prepared = $this->ecoContext->assemble($lineage, $branch, $userPrompt, $systemInstruction, $tools, $ecoPolicy);
            $messageHistory = [...$prepared['history'], new LlmMessage('user', $userPrompt)];
            $contextMetadata = [...$prepared['metadata'],
                'mode' => $run->response_mode,
                'instruction_profile' => $ecoPolicy->instructionProfile,
                'science_evidence_loaded' => $ecoScienceEvidenceLoaded,
            ];
            Log::info('ai.eco.context_prepared', ['run_id' => $run->id, 'request_id' => $run->request_id, ...$contextMetadata]);
        } else {
            // Resume exclusively from the checkpoint; never re-plan a suspended tool sequence.
            $messageHistory = [];
            $tools = [];
        }
        $proposals = [];
        $proposalRows = [];
        $toolResultsByInvocation = [];

        $iterations = 0;
        $ecoContextRoundCredit = 0;
        $finalReply = '';
        $finalReasoningContent = null;
        $stepSequence = 0;
        $totalToolCalls = 0;
        $delegationBoundaryEnforced = false;
        $scienceAnswerOnly = null;

        if ($resume !== null) {
            $saved = ScienceCheckpoint::decode($resume->private_payload['checkpoint']);
            $messageHistory = $saved['history'];
            $systemInstruction = $saved['system_instruction'];
            $tools = $saved['tools'];
            // The admitted tool set also preserves the contract of older in-flight runs.
            $scienceAnswerOnly = ! in_array(AiCodingDelegation::TOOL_NAME, array_column($tools, 'name'), true);
            $thinkingEffort = ThinkingEffort::from($saved['thinking_effort']);
            $rootThinkingEffort = $this->effectiveRootEffort($thinkingEffort, $isCompactEco);
            $iterations = $saved['iterations'];
            $ecoContextRoundCredit = $ecoPolicy === null ? 0 : min(1, max(0, (int) ($saved['eco_context_round_credit'] ?? 0)));
            $ecoScienceEvidenceLoaded = $ecoPolicy !== null && ($saved['eco_science_evidence_loaded'] ?? false) === true;
            $stepSequence = $saved['step_sequence'];
            $totalToolCalls = $saved['total_tool_calls'];
            $toolResultsByInvocation = $saved['invocation_results'];
            $proposals = $saved['proposals'];
            $proposalRows = $saved['proposal_rows'];
            $delegationBoundaryEnforced = $saved['boundary_enforced'];
            $remaining = (float) now()->diffInMilliseconds($resume->deadline_at, false) / 1000;
            $deadlineAt = hrtime(true) / 1_000_000_000 + $remaining;
            $runStartedAt = $deadlineAt - $saved['run_budget_seconds'];
            $startedAt = (float) $saved['processing_started_at'];
            $result = $resume->private_payload['result'];
            $toolResultsByInvocation[$saved['pending_invocation_key']] = $result;
            $messageHistory[] = new LlmMessage('tool', toolResult: [
                'call_id' => $saved['pending_call_id'], 'tool_name' => AiScienceDelegation::TOOL_NAME,
                'result' => $this->scienceDelegation->toolResult($result, $ecoPolicy !== null)]);
            $resumedStep = AiChatRunStep::query()->findOrFail($resume->step_id);
            if ($this->scienceContracts->isUsable($resumedStep)) {
                $availableScience->put($resume->step_id, $resumedStep);
            }
            $this->heartbeat($run, $deadlineAt);
        }

        $replyObserver = $run->stream_reply ? AiReplyPreview::observer($run, $expectedAttempt) : null;

        try {
            while ($iterations < self::MAX_TOOL_ROUNDS + $ecoContextRoundCredit) {
                $iterations++;
                $reasoningStep = $this->startStep(
                    $run->id,
                    ++$stepSequence,
                    'reasoning_summary',
                    $iterations === 1 ? 'Memahami permintaan dan konteks' : 'Menilai hasil alat bantu'
                );
                if ($contextMetadata !== null && $iterations === 1) {
                    $reasoningStep->update(['public_metadata' => ['context' => $contextMetadata]]);
                }
                $response = $this->performModelCall(
                    $reasoningStep,
                    fn () => $this->llmClient->chat(
                        $messageHistory,
                        $tools,
                        $systemInstruction,
                        $this->observedOptions($this->requestOptions($rootThinkingEffort, $deadlineAt, $minimumOutputTokens), $run, $reasoningStep, $expectedAttempt, $replyObserver)
                    )
                );
                $this->ensureRunIsActive($run, $expectedAttempt);
                if ($response->isTruncated()) {
                    throw AiProviderException::truncated();
                }

                if (! $response->hasToolCalls()) {
                    if ($this->codingDelegation->containsImplementation($response->content, $scienceAnswerOnly === true)) {
                        if ($delegationBoundaryEnforced || $iterations >= self::MAX_TOOL_ROUNDS + $ecoContextRoundCredit) {
                            throw AiProviderException::invalidCodingResponse();
                        }
                        // Discard bypassed source code; never feed it back as authoritative context.
                        $delegationBoundaryEnforced = true;
                        if ($scienceAnswerOnly) {
                            $systemInstruction .= "\n".ScienceTaskPolicy::ANSWER_INSTRUCTION;
                        } else {
                            $tools = [$this->codingDelegation->declaration()];
                            $systemInstruction .= "\nImplementasi Anda tidak diterima: gunakan delegate_code_generation dengan brief lengkap untuk permintaan ini. Jangan keluarkan source code sendiri.";
                        }

                        $replyObserver?->__invoke(null);

                        continue;
                    }
                    $finalReply = (string) ($response->content ?? 'Maaf, saya tidak memiliki jawaban saat ini.');
                    $finalReasoningContent = $response->reasoningContent;
                    break;
                }

                $roundToolCalls = count($response->toolCalls);
                $maxPerRound = max(1, (int) config('services.ai_max_tool_calls_per_response', 8));
                $maxPerRun = max($maxPerRound, (int) config('services.ai_max_tool_calls_per_run', 16));
                if ($roundToolCalls > $maxPerRound || $totalToolCalls + $roundToolCalls > $maxPerRun) {
                    throw AiProviderException::toolCallLimitExceeded();
                }
                $totalToolCalls += $roundToolCalls;

                $messageHistory[] = new LlmMessage(
                    role: 'assistant',
                    content: $response->content,
                    toolCalls: $response->toolCalls,
                    reasoningContent: $response->reasoningContent
                );

                foreach ($response->toolCalls as $call) {
                    $this->ensureRunIsActive($run, $expectedAttempt);
                    $toolStep = $this->startStep(
                        $run->id,
                        ++$stepSequence,
                        'tool_call',
                        $this->toolActivityPresenter->label($call->name),
                        $call->name
                    );
                    $toolStartedAt = microtime(true);
                    $invocationKey = $this->toolInvocationKey($call->name, $call->arguments);

                    if ($call->argumentError !== null) {
                        $result = [
                            'status' => 'invalid_arguments',
                            'message' => $call->argumentError,
                        ];
                    } elseif ($ecoPolicy !== null && in_array($call->name, [EcoToolSelector::DISCOVER, EcoToolSelector::RECALL], true)) {
                        if (array_key_exists($invocationKey, $toolResultsByInvocation)) {
                            $result = $toolResultsByInvocation[$invocationKey];
                        } else {
                            try {
                                if ($call->name === EcoToolSelector::DISCOVER) {
                                    $additional = $this->ecoContextTools->discover($call->arguments);
                                    $tools = $this->ecoTools->merge($tools, $additional);
                                    $result = ['status' => 'tools_available', 'tool_names' => array_column($additional, 'name')];
                                } else {
                                    $result = $this->ecoContextTools->recall($user, $session, $turn['parent_id'], $call->arguments, $ecoPolicy);
                                    foreach ($result['messages'] as $source) {
                                        if ($source['artifact']) {
                                            $sourceArtifacts->put($source['message_id'], (new AiChatMessage)->forceFill([
                                                'id' => $source['message_id'], 'content' => $source['content'],
                                            ]));
                                        }
                                    }
                                }
                                $toolResultsByInvocation[$invocationKey] = $result;
                                // One preparation round does not consume a workspace/science
                                // reasoning round. Tool-count limits and the original deadline still apply.
                                if ($roundToolCalls === 1) {
                                    $ecoContextRoundCredit = 1;
                                }
                            } catch (ValidationException $exception) {
                                $result = ['status' => 'invalid_arguments', 'errors' => $exception->errors()];
                            }
                        }
                    } elseif ($call->name === AiCodingDelegation::TOOL_NAME && $scienceAnswerOnly) {
                        $result = ['status' => 'invalid_arguments', 'message' => ScienceTaskPolicy::ANSWER_INSTRUCTION];
                    } elseif ($call->name === AiCodingDelegation::TOOL_NAME) {
                        try {
                            if ($roundToolCalls !== 1) {
                                throw ValidationException::withMessages(['delegation' => 'Selesaikan tool workspace terlebih dahulu; delegasi harus dipanggil sendiri.']);
                            }
                            $brief = $this->codingDelegation->brief($call->arguments, $userPrompt, $this->codingInstructionRouter);
                            $scienceId = $call->arguments['science_step_id'] ?? null;
                            $scienceContract = $scienceId === null ? null : $this->scienceContracts->resolve((int) $scienceId, $availableScience);
                            $sourceId = $call->arguments['source_message_id'] ?? null;
                            $source = $sourceId === null ? null : $sourceArtifacts->get($sourceId);
                            if ($sourceId !== null && $source === null && $ecoPolicy !== null) {
                                // A science checkpoint can outlive the initial artifact window.
                                $source = $this->ecoContextTools->artifact($user, $session, $turn['parent_id'], (int) $sourceId, $ecoPolicy);
                            }
                            if ($sourceId !== null && $source === null) {
                                throw ValidationException::withMessages(['source_message_id' => 'Artefak tidak tersedia pada cabang ini.']);
                            }
                            if ($source !== null && mb_strlen($source->content) > 120000) {
                                throw ValidationException::withMessages(['source_message_id' => 'Artefak terlalu besar untuk revisi dalam satu turn. Minta pengguna membatasi bagian yang direvisi.']);
                            }
                            // Promote only validated coding work; anchor to run start so
                            // repeated delegations cannot renew the deadline indefinitely.
                            $deadlineAt = $runStartedAt + $this->inferencePolicy->runTimeoutSeconds($thinkingEffort, true);
                            $this->heartbeat($run, $deadlineAt);
                            // Retain the validated brief privately even when generation fails.
                            $coderOptions = $this->observedOptions($this->requestOptions($thinkingEffort, $deadlineAt, max(0, (int) config('services.ai_coding_output_tokens', 16384)), true), $run, $toolStep, $expectedAttempt);
                            $toolStep->update([
                                'public_metadata' => ['outcome' => 'started', 'language' => $brief->language, 'runtime' => $brief->runtime, 'prompt_version' => AiCodingPromptBuilder::VERSION],
                                'private_payload' => [
                                    'coding_brief' => $brief->toArray(), 'source_message_id' => $sourceId, 'science_contract' => $scienceContract,
                                    'execution_policy' => ['thinking_effort' => $thinkingEffort->value, 'request_timeout_seconds' => $coderOptions->timeoutSeconds, 'run_timeout_seconds' => $this->inferencePolicy->runTimeoutSeconds($thinkingEffort, true)],
                                ],
                            ]);
                            $generated = $this->performModelCall($toolStep, function () use ($userPrompt, $brief, $source, $coderOptions, $scienceContract) {
                                $generated = $this->codeGenerationAgent->generate(
                                    $userPrompt, $brief, $this->codingInstructionRouter->forLanguage($brief->language),
                                    $coderOptions,
                                    $source?->content, $scienceContract
                                );

                                return $generated;
                            });
                            $this->ensureRunIsActive($run, $expectedAttempt);
                            $publicMeta = array_merge($toolStep->fresh()->public_metadata ?? [], [
                                'outcome' => 'completed',
                                'language' => $brief->language,
                                'runtime' => $brief->runtime,
                                'prompt_version' => AiCodingPromptBuilder::VERSION,
                            ]);
                            $toolStep->update([
                                'public_metadata' => $publicMeta,
                                'private_payload' => array_merge($toolStep->private_payload, [
                                    'design_review' => $this->designEvaluator->evaluate((string) $generated->content),
                                ]),
                            ]);
                            $finalReply = (string) $generated->content;
                            $finalReasoningContent = $generated->reasoningContent;
                            break 2;
                        } catch (ValidationException $exception) {
                            $result = ['status' => 'invalid_arguments', 'message' => 'Perbaiki brief delegasi sebelum mencoba kembali.', 'errors' => $exception->errors()];
                        }
                    } elseif ($call->name === AiScienceDelegation::TOOL_NAME) {
                        if ($ecoPolicy !== null && ! $ecoScienceEvidenceLoaded) {
                            // Persist these rules with the checkpoint before browser suspension.
                            $systemInstruction .= $this->scienceDelegation->ecoEvidenceInstruction();
                            $ecoScienceEvidenceLoaded = true;
                        }
                        if (array_key_exists($invocationKey, $toolResultsByInvocation)) {
                            $result = $toolResultsByInvocation[$invocationKey];
                        } else {
                            try {
                                $scienceRequest = $this->scienceDelegation->request($call->arguments, $userPrompt,
                                    $lineage->where('role', 'user')->where('status', 'completed')->pluck('content')->values()->all());
                                if ($roundToolCalls !== 1) {
                                    throw ValidationException::withMessages(['delegation' => 'Scientific delegation must be called alone after collecting required facts.']);
                                }
                                if ($scienceAnswerOnly === null) {
                                    $scienceAnswerOnly = ! isset($scienceRequest['software_request']);
                                    if ($scienceAnswerOnly) {
                                        $tools = array_values(array_filter($tools, fn (array $tool) => $tool['name'] !== AiCodingDelegation::TOOL_NAME));
                                    }
                                }
                                $deadlineAt = max($deadlineAt, $runStartedAt + $this->inferencePolicy->scienceRunTimeoutSeconds($thinkingEffort));
                                $this->heartbeat($run, $deadlineAt);
                                $toolStep->update(['private_payload' => ['science_request' => $scienceRequest]]);
                                $scienceOptions = $this->observedOptions($this->requestOptions($thinkingEffort, $deadlineAt, 8192, true), $run, $toolStep, $expectedAttempt);
                                $kernelEnabled = (bool) config('services.ai_science_kernel_enabled', true);
                                if (! $kernelEnabled) {
                                    $result = $run->science_client && config('services.ai_science_dynamic_enabled', false)
                                        ? $this->performModelCall($toolStep, fn () => $this->clientComputation->planLocal($scienceRequest, $scienceOptions))
                                        : ['status' => 'unsupported', 'result' => null, 'model_verification' => 'unverified',
                                            'model' => 'Server computation is disabled. An available browser client and enabled local computation are required; no server fallback is permitted.'];
                                } else {
                                    $result = $this->performModelCall($toolStep, fn () => $run->science_client
                                    ? $this->scienceAgent->plan($scienceRequest, $scienceOptions)
                                    : $this->scienceAgent->solve($scienceRequest, $scienceOptions));
                                }
                                $this->ensureRunIsActive($run, $expectedAttempt);
                                if ($kernelEnabled && $result['status'] === 'unsupported') {
                                    $this->scienceTelemetry->record('unsupported', $result['capability_gaps'] ?? []);
                                    if ($run->science_client && config('services.ai_science_dynamic_enabled', false)) {
                                        $result = $this->performModelCall($toolStep,
                                            fn () => $this->clientComputation->plan($scienceRequest, $result, $scienceOptions));
                                        $this->ensureRunIsActive($run, $expectedAttempt);
                                        $this->scienceTelemetry->record($result['status'] === 'ready' ? 'prepared' : 'failure', $result['kernel_fallback']['capability_gaps'] ?? []);
                                    }
                                }
                                if ($run->science_client && $result['status'] === 'ready') {
                                    $this->scienceBroker->suspend($run, $toolStep, $result, [
                                        'history' => $messageHistory, 'system_instruction' => $systemInstruction, 'tools' => $tools,
                                        'thinking_effort' => $thinkingEffort->value, 'iterations' => $iterations,
                                        'step_sequence' => $stepSequence, 'total_tool_calls' => $totalToolCalls,
                                        'invocation_results' => $toolResultsByInvocation, 'proposals' => $proposals,
                                        'proposal_rows' => $proposalRows, 'boundary_enforced' => $delegationBoundaryEnforced,
                                        'run_budget_seconds' => $deadlineAt - $runStartedAt, 'processing_started_at' => $startedAt,
                                        'pending_invocation_key' => $invocationKey, 'pending_call_id' => $call->id,
                                        ...($ecoPolicy !== null ? [
                                            'eco_context_round_credit' => $ecoContextRoundCredit,
                                            'eco_science_evidence_loaded' => $ecoScienceEvidenceLoaded,
                                        ] : []),
                                    ], $deadlineAt);

                                    return $turn + ['phase' => 'awaiting_science'];
                                }
                                $toolStep->update(['private_payload' => array_merge($toolStep->private_payload ?? [], $result)]);
                                if ($this->scienceContracts->isUsable($toolStep->fresh())) {
                                    $result['science_step_id'] = $toolStep->id;
                                    $toolStep->update(['private_payload' => array_merge($toolStep->private_payload ?? [], ['science_step_id' => $toolStep->id])]);
                                    $availableScience->put($toolStep->id, $toolStep);
                                } else {
                                    unset($result['science_step_id']);
                                }
                                $toolResultsByInvocation[$invocationKey] = $result;
                            } catch (ValidationException $exception) {
                                $result = ['status' => 'invalid_arguments', 'errors' => $exception->errors(),
                                    'message' => 'Scientific model or inputs were invalid; no verified result is available.'];
                            }
                        }
                    } elseif (array_key_exists($invocationKey, $toolResultsByInvocation)) {
                        $result = [
                            'status' => 'duplicate_tool_call',
                            'message' => 'Tool dengan argumen identik sudah dijalankan pada respons ini. Gunakan hasil sebelumnya dan lanjutkan ke jawaban.',
                            'previous_result' => $toolResultsByInvocation[$invocationKey],
                        ];
                    } else {
                        $tool = $this->toolRegistry->find($call->name);
                        if (! $tool) {
                            $result = ['error' => "Tool '{$call->name}' tidak dikenali."];
                        } else {
                            try {
                                if ($tool->isMutating()) {
                                    $proposalData = $tool->execute($user, $call->arguments);
                                    $proposalData['payload'] = $this->writeActions->validatePayload(
                                        $call->name,
                                        (array) ($proposalData['payload'] ?? []),
                                        $user
                                    );
                                    $prepared = $this->prepareSignedProposal($user, $session, $proposalData);
                                    $proposals[] = $prepared['response'];
                                    $proposalRows[] = $prepared['row'];

                                    $result = [
                                        'status' => 'proposal_created',
                                        'message' => "Proposal aksi {$call->name} berhasil dibuat dan membutuhkan konfirmasi pengguna.",
                                        'summary' => $prepared['response']['summary'],
                                    ];
                                } else {
                                    $result = $tool->execute($user, $call->arguments);
                                }
                            } catch (ValidationException|InvalidFormatException $exception) {
                                $result = [
                                    'status' => 'invalid_arguments',
                                    'message' => 'Argumen tool tidak valid. Perbaiki data sebelum mencoba kembali.',
                                    'errors' => $exception instanceof ValidationException ? $exception->errors() : [],
                                ];
                            } catch (\App\Services\Ai\Exceptions\AiActionException $exception) {
                                $result = [
                                    'status' => 'action_rejected',
                                    'message' => $exception->getMessage(),
                                ];
                            } catch (Throwable $exception) {
                                report($exception);
                                $result = $this->toolExecutionFailure($call->name);
                            }
                        }

                        $toolResultsByInvocation[$invocationKey] = $result;
                    }

                    $toolFailed = array_key_exists('error', $result)
                        || in_array($result['status'] ?? null, ['invalid_arguments', 'action_rejected', 'tool_execution_failed'], true);
                    $toolStep->update([
                        'status' => $toolFailed ? 'failed' : 'completed',
                        'duration_ms' => $this->elapsedMilliseconds($toolStartedAt),
                        'public_metadata' => array_merge($toolStep->fresh()->public_metadata ?? [], ['outcome' => $toolFailed ? 'failed' : 'completed']),
                        'private_payload' => $call->name === AiScienceDelegation::TOOL_NAME
                            ? array_merge($toolStep->private_payload ?? [], $result) : $result,
                    ]);
                    $this->heartbeat($run, $deadlineAt);

                    $messageHistory[] = new LlmMessage(
                        role: 'tool',
                        content: null,
                        toolCalls: [],
                        toolResult: [
                            'call_id' => $call->id,
                            'tool_name' => $call->name,
                            'result' => $call->name === AiScienceDelegation::TOOL_NAME
                                ? $this->scienceDelegation->toolResult($result, $ecoPolicy !== null) : $result,
                        ]
                    );
                }
            }
            if ($finalReply === '') {
                $reasoningStep = $this->startStep(
                    $run->id,
                    ++$stepSequence,
                    'reasoning_summary',
                    'Menyusun jawaban dari hasil yang tersedia'
                );
                $finalResponse = $this->performModelCall(
                    $reasoningStep,
                    fn () => $this->llmClient->chat(
                        $messageHistory,
                        [],
                        $this->instructionBuilder->forFinalAnswer($systemInstruction),
                        $this->observedOptions($this->requestOptions($rootThinkingEffort, $deadlineAt, $minimumOutputTokens), $run, $reasoningStep, $expectedAttempt, $replyObserver)
                    )
                );
                $this->ensureRunIsActive($run, $expectedAttempt);
                if ($finalResponse->isTruncated()) {
                    throw AiProviderException::truncated();
                }

                if (! $finalResponse->hasToolCalls() && filled($finalResponse->content)) {
                    if ($this->codingDelegation->containsImplementation($finalResponse->content, $scienceAnswerOnly === true)) {
                        throw AiProviderException::invalidCodingResponse();
                    }
                    $finalReply = (string) $finalResponse->content;
                    $finalReasoningContent = $finalResponse->reasoningContent;
                } else {
                    $finalReply = 'Saya belum dapat menyelesaikan permintaan ini dari hasil yang tersedia. Silakan lengkapi detail yang diperlukan dan coba kembali.';
                }
            }

            $this->ensureRunIsActive($run, $expectedAttempt);
            $assistantMessage = DB::transaction(function () use ($userMessage, $session, $branch, $run, $proposalRows, $proposals, $finalReply, $finalReasoningContent, $startedAt, $expectedAttempt): AiChatMessage {
                $lockedRun = AiRunLock::find($run->id);
                if (! $lockedRun) {
                    throw new AiRunCancelledException;
                }
                if ($lockedRun->status !== 'running' || $lockedRun->attempts !== $expectedAttempt) {
                    throw new AiRunCancelledException;
                }
                $userMessage->update(['status' => 'completed', 'error_code' => null]);

                foreach ($proposalRows as $proposalRow) {
                    AiActionProposal::query()->create($proposalRow);
                }

                $assistantMessage = AiChatMessage::query()->create([
                    'session_id' => $session->id,
                    'parent_message_id' => $userMessage->id,
                    'branch_id' => $branch->id,
                    'revision_group_id' => (string) Str::uuid(),
                    'role' => 'assistant',
                    'content' => $finalReply,
                    'reasoning_content' => $finalReasoningContent,
                    'status' => 'completed',
                    'tool_calls_json' => ! empty($proposals) ? $proposals : null,
                ]);

                $branch->update(['head_message_id' => $assistantMessage->id]);
                $lockedRun->update([
                    'assistant_message_id' => $assistantMessage->id,
                    'status' => 'completed',
                    'duration_ms' => $this->elapsedMilliseconds($startedAt),
                    'completed_at' => now(),
                    'heartbeat_at' => now(),
                    'lease_expires_at' => null,
                ]);
                if ($lockedRun->science_execution_id) {
                    $execution = AiScienceExecution::query()->where('run_id', $run->id)->lockForUpdate()->find($lockedRun->science_execution_id);
                    if ($execution) {
                        $this->scienceBroker->settle($execution);
                    }
                }
                $session->forceFill([
                    'active_branch_id' => $branch->id,
                    'updated_at' => now(),
                ])->save();

                return $assistantMessage;
            }, 3);
        } catch (Throwable $exception) {
            $errorCode = $exception instanceof AiProviderException
                ? $exception->errorCode
                : 'run_failed';
            $retryable = $exception instanceof AiProviderException && $exception->retryable;
            $this->runStateManager->fail(
                $run,
                $errorCode,
                $retryable,
                $this->elapsedMilliseconds($startedAt),
                $expectedAttempt
            );

            throw $exception;
        } finally {
            $replyObserver?->__invoke(null);
        }

        $run->refresh()->load('steps');
        $this->logRunEfficiency($run, $ecoPolicy, $rootThinkingEffort, $thinkingEffort);

        if ($ecoPolicy !== null) {
            try {
                RefreshEcoConversationMemory::dispatch($run->id)
                    ->onConnection($this->runDispatcher->connection())
                    ->onQueue(config('services.ai_fast_queue', 'ai-fast'));
            } catch (Throwable $exception) {
                // Derived memory can be rebuilt from source on the next turn. The
                // completed primary run must remain recoverable if its queue is unavailable.
                report($exception);
                Log::warning('ai.eco.memory_refresh_unavailable', ['run_id' => $run->id]);
            }
        }

        return [
            'session' => $session,
            'branch' => $branch,
            'user_message' => $userMessage->fresh(),
            'assistant_message' => $assistantMessage,
            'run' => $run,
            'reply' => $finalReply,
            'proposals' => $proposals,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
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

    private function startStep(
        int $runId,
        int $sequence,
        string $kind,
        string $label,
        ?string $toolName = null
    ): AiChatRunStep {
        return AiChatRunStep::query()->create([
            'run_id' => $runId,
            'sequence' => $sequence,
            'kind' => $kind,
            'status' => 'running',
            'label' => $label,
            'tool_name' => $toolName,
        ]);
    }

    private function performModelCall(AiChatRunStep $step, callable $callback): mixed
    {
        $startedAt = microtime(true);
        try {
            $response = $callback();
            $publicMetadata = $step->fresh()->public_metadata ?? [];
            $step->update([
                'status' => 'completed',
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
                'public_metadata' => $publicMetadata,
            ]);

            return $response;
        } catch (Throwable $exception) {
            $step->update([
                'status' => 'failed',
                'duration_ms' => $this->elapsedMilliseconds($startedAt),
            ]);

            throw $exception;
        }
    }

    private function observedOptions(LlmRequestOptions $options, AiChatRun $run, AiChatRunStep $step, int $attempt, ?\Closure $replyObserver = null): LlmRequestOptions
    {
        if ($replyObserver !== null) {
            $options = $options->withReplyObserver($replyObserver);
        }

        $billingSnapshot = $run->usage_daily_key !== null && $run->session?->user_id !== null
            ? [
                'user_id' => (int) $run->session->user_id,
                'usage_daily_key' => $run->usage_daily_key,
                'usage_cycle_key' => $run->usage_cycle_key,
                'usage_window_keys' => is_array($run->usage_window_keys) ? $run->usage_window_keys : null,
            ]
            : null;

        return $options->withGuard(fn () => $this->ensureRunIsActive($run, $attempt))
            ->withUsageObserver(fn (?LlmTokenUsage $usage) => $this->tokenAccounting->record($run->id, $step->id, $attempt, $usage, $billingSnapshot));
    }

    private function requestOptions(
        ThinkingEffort $effort,
        float $deadlineAt,
        int $minimumOutputTokens = 0,
        bool $coding = false
    ): LlmRequestOptions {
        $requestDeadline = $deadlineAt - 5;
        $remaining = (int) floor($requestDeadline - hrtime(true) / 1_000_000_000);
        if ($remaining < 1) {
            throw AiProviderException::timeout();
        }

        $options = $this->inferencePolicy->requestOptions($effort, $remaining, $minimumOutputTokens, $coding);

        return $options->forAttempt($options->timeoutSeconds, $requestDeadline);
    }

    private function heartbeat(AiChatRun $run, float $deadlineAt): void
    {
        $remaining = max(5, (int) ceil($deadlineAt - hrtime(true) / 1_000_000_000));
        $run->update([
            'heartbeat_at' => now(),
            'lease_expires_at' => now()->addSeconds($remaining + 30),
        ]);
    }

    private function ensureRunIsActive(AiChatRun $run, ?int $expectedAttempt = null): void
    {
        $fresh = $run->fresh();
        if (! $fresh || $fresh->status !== 'running' || ($expectedAttempt !== null && $fresh->attempts !== $expectedAttempt)) {
            throw new AiRunCancelledException;
        }

        $run->setRawAttributes($fresh->getAttributes(), true);
    }

    private function elapsedMilliseconds(float $startedAt): int
    {
        return max(0, (int) round((microtime(true) - $startedAt) * 1000));
    }

    private function effectiveRootEffort(ThinkingEffort $effort, bool $isCompactEco): ThinkingEffort
    {
        if (! $isCompactEco) {
            return $effort;
        }

        $cap = ThinkingEffort::tryFrom((string) config('ai_eco.root_thinking_effort', ThinkingEffort::Low->value))
            ?? ThinkingEffort::Low;
        $rank = static fn (ThinkingEffort $level): int => match ($level) {
            ThinkingEffort::Off => 0,
            ThinkingEffort::Low => 1,
            ThinkingEffort::High => 2,
            ThinkingEffort::Max => 3,
        };

        return $rank($effort) <= $rank($cap) ? $effort : $cap;
    }

    private function logRunEfficiency(AiChatRun $run, ?EcoContextPolicy $ecoPolicy, ThinkingEffort $rootEffort, ThinkingEffort $specialistEffort): void
    {
        $cachedTokens = null;
        $reasoningTokens = null;
        foreach ($run->steps as $step) {
            $stepUsage = LlmTokenUsage::fromArray($step->public_metadata['tokens'] ?? null);
            if ($stepUsage === null) {
                continue;
            }
            if ($stepUsage->cachedTokens !== null) {
                $cachedTokens = ($cachedTokens ?? 0) + $stepUsage->cachedTokens;
            }
            if ($stepUsage->reasoningTokens !== null) {
                $reasoningTokens = ($reasoningTokens ?? 0) + $stepUsage->reasoningTokens;
            }
        }

        $promptTokens = (int) ($run->prompt_tokens ?? 0);
        $cacheHitRatio = ($cachedTokens !== null && $promptTokens > 0)
            ? round($cachedTokens / $promptTokens, 4)
            : null;

        Log::info('ai.run.efficiency', [
            'response_mode' => $run->response_mode ?? ResponseMode::Default->value,
            'instruction_profile' => $ecoPolicy?->instructionProfile,
            'root_thinking_effort' => $rootEffort->value,
            'specialist_thinking_effort' => $specialistEffort->value,
            'model_calls' => (int) ($run->model_calls ?? 0),
            'measured_model_calls' => (int) ($run->measured_model_calls ?? 0),
            'prompt_tokens' => $promptTokens,
            'cached_tokens' => $cachedTokens,
            'completion_tokens' => (int) ($run->completion_tokens ?? 0),
            'reasoning_tokens' => $reasoningTokens,
            'total_tokens' => (int) ($run->total_tokens ?? 0),
            'cache_hit_ratio' => $cacheHitRatio,
            'duration_ms' => (int) ($run->duration_ms ?? 0),
        ]);
    }

    private function dispatchTurn(AiChatRun $run, User $user): void
    {
        try {
            $effort = $user->aiAssistant()->first()?->thinking_effort;
            $this->runDispatcher->dispatch(
                $run->id,
                $effort instanceof ThinkingEffort
                    ? $effort
                    : ThinkingEffort::tryFrom((string) $effort) ?? ThinkingEffort::High
            );
        } catch (Throwable $exception) {
            $this->runStateManager->fail($run, 'queue_dispatch_failed', true);

            throw $exception;
        }
    }
}
