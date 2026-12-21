<?php

namespace App\Services\Ai;

use App\Jobs\RefreshEcoConversationMemory;
use App\Models\AiActionProposal;
use App\Models\AiChatBranch;
use App\Models\AiChatMessage;
use App\Models\AiChatRun;
use App\Models\AiChatSession;
use App\Models\AiScienceExecution;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiProviderException;
use App\Services\Ai\Exceptions\AiRunCancelledException;
use App\Services\Ai\Orchestration\AiRunRuntime;
use App\Services\Ai\Orchestration\AiToolCallDispatcher;
use App\Services\Ai\Orchestration\AiToolCallOutcome;
use App\Services\Ai\Orchestration\AiTurnPreparer;
use App\Services\Ai\Orchestration\AiTurnState;
use App\Services\Ai\Science\ScienceExecutionBroker;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AiAgentOrchestrator
{
    private const MAX_TOOL_ROUNDS = 4;

    public function __construct(
        private readonly LlmInference $llmClient,
        private readonly AiSystemInstructionBuilder $instructionBuilder,
        private readonly AiConversationBranchService $branchService,
        private readonly AiRunStateManager $runStateManager,
        private readonly AiRunDispatcher $runDispatcher,
        private readonly AiCodingDelegation $codingDelegation,
        private readonly ScienceExecutionBroker $scienceBroker,
        private readonly AiTurnPreparer $turnPreparer,
        private readonly AiToolCallDispatcher $toolDispatcher,
        private readonly AiRunRuntime $runtime,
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
    public function enqueue(User $user, string $userPrompt, ?int $sessionId = null, ?string $requestId = null, bool $scienceClient = false, ResponseMode $responseMode = ResponseMode::Default, bool $streamReply = false, ?ThinkingEffort $thinkingEffort = null, ?string $welcomePromptKey = null): array
    {
        $turn = $this->branchService->beginTurn($user, $userPrompt, $sessionId, requestId: $requestId, scienceClient: $scienceClient, responseMode: $responseMode, streamReply: $streamReply);
        if ($turn['is_new'] ?? true) {
            if ($sessionId === null && ($turn['parent_id'] ?? null) === null && AiWelcomeGreetingService::isValidKey($welcomePromptKey) && $welcomePromptKey !== AiWelcomeGreetingService::DEFAULT_KEY) {
                $turn['run']->update(['welcome_prompt_key' => $welcomePromptKey]);
            }
            $this->persistThinkingEffort($user, $thinkingEffort);
            $this->dispatchTurn($turn['run'], $user);
        }

        return $turn;
    }

    /** @return array<string, mixed> */
    public function edit(User $user, int $messageId, string $userPrompt, ResponseMode $responseMode = ResponseMode::Default): array
    {
        $message = $this->ownedMessage($user, $messageId);
        $turn = $this->branchService->beginTurn($user, $userPrompt, $message->session_id, $message->id, responseMode: $responseMode);

        return $this->runTurn($user, $userPrompt, $turn);
    }

    /** @return array{session: AiChatSession, branch: AiChatBranch, user_message: AiChatMessage, run: AiChatRun} */
    public function enqueueEdit(User $user, int $messageId, string $userPrompt, ?string $requestId = null, bool $scienceClient = false, ResponseMode $responseMode = ResponseMode::Default, ?ThinkingEffort $thinkingEffort = null, bool $streamReply = false): array
    {
        $message = $this->ownedMessage($user, $messageId);
        $turn = $this->branchService->beginTurn($user, $userPrompt, $message->session_id, $message->id, $requestId, $scienceClient, $responseMode, $streamReply);
        if ($turn['is_new'] ?? true) {
            $this->persistThinkingEffort($user, $thinkingEffort);
            $this->dispatchTurn($turn['run'], $user);
        }

        return $turn;
    }

    private function persistThinkingEffort(User $user, ?ThinkingEffort $thinkingEffort): void
    {
        if ($thinkingEffort === null) {
            return;
        }

        UserAiAssistant::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['thinking_effort' => $thinkingEffort->value]
        );
        $user->unsetRelation('aiAssistant');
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
        $state = $this->turnPreparer->prepare($user, $userPrompt, $turn, $resume);
        $replyObserver = $state->run->stream_reply
            ? AiReplyPreview::observer($state->run, $state->expectedAttempt, static fn (): bool => $state->allowsCodeFencePreview())
            : null;

        $finalReply = '';
        $finalReasoningContent = null;

        try {
            while ($state->iterations < self::MAX_TOOL_ROUNDS + $state->ecoContextRoundCredit) {
                $state->iterations++;
                $reasoningStep = $this->runtime->startStep(
                    $state->run->id,
                    $state->nextStepSequence(),
                    'reasoning_summary',
                    $state->iterations === 1 ? 'Memahami permintaan dan konteks' : 'Menilai hasil alat bantu'
                );
                if ($state->contextMetadata !== null && $state->iterations === 1) {
                    $reasoningStep->update(['public_metadata' => ['context' => $state->contextMetadata]]);
                }

                $response = $this->runtime->performModelCall(
                    $reasoningStep,
                    fn () => $this->llmClient->chat(
                        $state->messageHistory,
                        $state->tools,
                        $state->systemInstruction,
                        $this->runtime->observedOptions(
                            $this->runtime->requestOptions($state->rootThinkingEffort, $state->deadlineAt, $state->minimumOutputTokens),
                            $state->run,
                            $reasoningStep,
                            $state->expectedAttempt,
                            $replyObserver
                        )
                    )
                );
                $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);
                if ($response->isTruncated()) {
                    throw AiProviderException::truncated();
                }

                if (! $response->hasToolCalls()) {
                    if ($state->mustEnforceCodeBoundary()
                        && $this->codingDelegation->containsImplementation($response->content, $state->scienceAnswerOnly === true)) {
                        if ($state->delegationBoundaryEnforced || $state->iterations >= self::MAX_TOOL_ROUNDS + $state->ecoContextRoundCredit) {
                            throw AiProviderException::invalidCodingResponse();
                        }
                        // Discard bypassed source code; never feed it back as authoritative context.
                        $state->applyBoundaryCorrection($this->codingDelegation);
                        $replyObserver?->__invoke(null);

                        continue;
                    }

                    $cleanedContent = \App\Services\Ai\Support\DsmlSanitizer::strip($response->content);
                    if (\App\Services\Ai\Support\DsmlSanitizer::contains($response->content) && $cleanedContent === '') {
                        $finalReply = 'Maaf, pemanggilan alat bantu tidak dapat diproses pada respons ini. Silakan coba kirim ulang permintaan.';
                        $finalReasoningContent = $response->reasoningContent;
                        break;
                    }

                    $finalReply = $cleanedContent !== '' ? $cleanedContent : ($response->content ?? 'Maaf, saya tidak memiliki jawaban saat ini.');
                    $finalReasoningContent = $response->reasoningContent;
                    break;
                }

                $roundToolCalls = count($response->toolCalls);
                $this->enforceToolCallLimits($state, $roundToolCalls);

                $state->messageHistory[] = new LlmMessage(
                    role: 'assistant',
                    content: $response->content,
                    toolCalls: $response->toolCalls,
                    reasoningContent: $response->reasoningContent
                );

                foreach ($response->toolCalls as $call) {
                    $outcome = $this->toolDispatcher->dispatch($state, $call, $roundToolCalls);

                    if ($outcome->kind === AiToolCallOutcome::KIND_AWAITING_SCIENCE) {
                        return $turn + ['phase' => 'awaiting_science'];
                    }

                    if ($outcome->kind === AiToolCallOutcome::KIND_COMPLETED_REPLY) {
                        $finalReply = (string) $outcome->finalReply;
                        $finalReasoningContent = $outcome->finalReasoningContent;
                        break 2;
                    }
                }
            }

            if ($finalReply === '') {
                [$finalReply, $finalReasoningContent] = $this->finalizeWhenToolBudgetExhausted($state, $replyObserver);
            }

            $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);
            $assistantMessage = $this->commitCompletedTurn($state, $finalReply, $finalReasoningContent);
        } catch (Throwable $exception) {
            $errorCode = $exception instanceof AiProviderException ? $exception->errorCode : 'run_failed';
            $retryable = $exception instanceof AiProviderException && $exception->retryable;
            $this->runStateManager->fail(
                $state->run,
                $errorCode,
                $retryable,
                $this->runtime->elapsedMilliseconds($state->startedAt),
                $state->expectedAttempt
            );

            throw $exception;
        } finally {
            $replyObserver?->__invoke(null);
        }

        $state->run->refresh()->load('steps');
        $this->logRunEfficiency($state);

        if ($state->ecoPolicy !== null) {
            $this->dispatchEcoMemoryRefresh($state->run);
        }

        return [
            'session' => $state->session,
            'branch' => $state->branch,
            'user_message' => $state->userMessage->fresh(),
            'assistant_message' => $assistantMessage,
            'run' => $state->run,
            'reply' => $finalReply,
            'proposals' => $state->proposals,
        ];
    }

    private function ownedMessage(User $user, int $messageId): AiChatMessage
    {
        return AiChatMessage::query()
            ->whereKey($messageId)
            ->whereHas('session', fn ($query) => $query->where('user_id', $user->id))
            ->firstOrFail();
    }

    private function enforceToolCallLimits(AiTurnState $state, int $roundToolCalls): void
    {
        $maxPerRound = max(1, (int) config('services.ai_max_tool_calls_per_response', 8));
        $maxPerRun = max($maxPerRound, (int) config('services.ai_max_tool_calls_per_run', 16));
        if ($roundToolCalls > $maxPerRound || $state->totalToolCalls + $roundToolCalls > $maxPerRun) {
            throw AiProviderException::toolCallLimitExceeded();
        }
        $state->totalToolCalls += $roundToolCalls;
    }

    /** @return array{0: string, 1: ?string} */
    private function finalizeWhenToolBudgetExhausted(AiTurnState $state, ?Closure $replyObserver): array
    {
        $reasoningStep = $this->runtime->startStep(
            $state->run->id,
            $state->nextStepSequence(),
            'reasoning_summary',
            'Menyusun jawaban dari hasil yang tersedia'
        );

        $finalResponse = $this->runtime->performModelCall(
            $reasoningStep,
            fn () => $this->llmClient->chat(
                $state->messageHistory,
                [],
                $this->instructionBuilder->forFinalAnswer($state->systemInstruction),
                $this->runtime->observedOptions(
                    $this->runtime->requestOptions($state->rootThinkingEffort, $state->deadlineAt, $state->minimumOutputTokens),
                    $state->run,
                    $reasoningStep,
                    $state->expectedAttempt,
                    $replyObserver
                )
            )
        );
        $this->runtime->ensureRunIsActive($state->run, $state->expectedAttempt);
        if ($finalResponse->isTruncated()) {
            throw AiProviderException::truncated();
        }

        if (! $finalResponse->hasToolCalls() && filled($finalResponse->content)) {
            $cleanedFinal = \App\Services\Ai\Support\DsmlSanitizer::strip($finalResponse->content);
            if ($cleanedFinal === '') {
                return [
                    'Saya belum dapat menyelesaikan permintaan ini dari hasil yang tersedia. Silakan lengkapi detail yang diperlukan dan coba kembali.',
                    null,
                ];
            }
            if ($state->mustEnforceCodeBoundary()
                && $this->codingDelegation->containsImplementation($cleanedFinal, $state->scienceAnswerOnly === true)) {
                throw AiProviderException::invalidCodingResponse();
            }

            return [$cleanedFinal, $finalResponse->reasoningContent];
        }

        return [
            'Saya belum dapat menyelesaikan permintaan ini dari hasil yang tersedia. Silakan lengkapi detail yang diperlukan dan coba kembali.',
            null,
        ];
    }

    private function commitCompletedTurn(AiTurnState $state, string $finalReply, ?string $finalReasoningContent): AiChatMessage
    {
        return DB::transaction(function () use ($state, $finalReply, $finalReasoningContent): AiChatMessage {
            $lockedRun = AiRunLock::find($state->run->id);
            if (! $lockedRun || $lockedRun->status !== 'running' || $lockedRun->attempts !== $state->expectedAttempt) {
                throw new AiRunCancelledException;
            }

            $state->userMessage->update(['status' => 'completed', 'error_code' => null]);

            foreach ($state->proposalRows as $proposalRow) {
                AiActionProposal::query()->create($proposalRow);
            }

            $assistantMessage = AiChatMessage::query()->create([
                'session_id' => $state->session->id,
                'parent_message_id' => $state->userMessage->id,
                'branch_id' => $state->branch->id,
                'revision_group_id' => (string) Str::uuid(),
                'role' => 'assistant',
                'content' => $finalReply,
                'reasoning_content' => $finalReasoningContent,
                'status' => 'completed',
                'tool_calls_json' => ! empty($state->proposals) ? $state->proposals : null,
            ]);

            $state->branch->update(['head_message_id' => $assistantMessage->id]);
            $lockedRun->update([
                'assistant_message_id' => $assistantMessage->id,
                'status' => 'completed',
                'duration_ms' => $this->runtime->elapsedMilliseconds($state->startedAt),
                'completed_at' => now(),
                'heartbeat_at' => now(),
                'lease_expires_at' => null,
            ]);

            if ($lockedRun->science_execution_id) {
                $execution = AiScienceExecution::query()
                    ->where('run_id', $state->run->id)
                    ->lockForUpdate()
                    ->find($lockedRun->science_execution_id);
                if ($execution) {
                    $this->scienceBroker->settle($execution);
                }
            }

            $state->session->forceFill([
                'active_branch_id' => $state->branch->id,
                'updated_at' => now(),
            ])->save();

            return $assistantMessage;
        }, 3);
    }

    private function dispatchEcoMemoryRefresh(AiChatRun $run): void
    {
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

    private function logRunEfficiency(AiTurnState $state): void
    {
        $run = $state->run;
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
            'instruction_profile' => $state->ecoPolicy?->instructionProfile,
            'root_thinking_effort' => $state->rootThinkingEffort->value,
            'specialist_thinking_effort' => $state->specialistThinkingEffort()->value,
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
            $this->runDispatcher->dispatch($run->id, $this->runDispatcher->effortForRun($run, $user));
        } catch (Throwable $exception) {
            $this->runStateManager->fail($run, 'queue_dispatch_failed', true);

            throw $exception;
        }
    }
}
