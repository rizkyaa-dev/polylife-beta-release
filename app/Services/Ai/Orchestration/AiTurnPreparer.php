<?php

namespace App\Services\Ai\Orchestration;

use App\Models\AiChatBranch;
use App\Models\AiChatMessage;
use App\Models\AiChatRun;
use App\Models\AiChatSession;
use App\Models\AiScienceExecution;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\AiCodingDelegation;
use App\Services\Ai\AiConversationBranchService;
use App\Services\Ai\AiInferencePolicy;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\AiSystemInstructionBuilder;
use App\Services\Ai\AiToolSelectionService;
use App\Services\Ai\ConversationContextAssembler;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\Eco\EcoContextAssembler;
use App\Services\Ai\Eco\EcoContextPolicy;
use App\Services\Ai\Eco\EcoToolSelector;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiEcoUnavailableException;
use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\ScienceCheckpoint;
use App\Services\Ai\Science\ScienceContractStore;
use App\Services\Ai\Subscription\AiEntitlementGuard;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

final class AiTurnPreparer
{
    public function __construct(
        private readonly AiSystemInstructionBuilder $instructionBuilder,
        private readonly AiConversationBranchService $branchService,
        private readonly ConversationContextAssembler $contextAssembler,
        private readonly AiToolSelectionService $toolSelection,
        private readonly AiInferencePolicy $inferencePolicy,
        private readonly AiRunStateManager $runStateManager,
        private readonly AiCodingDelegation $codingDelegation,
        private readonly AiScienceDelegation $scienceDelegation,
        private readonly ScienceContractStore $scienceContracts,
        private readonly EcoContextAssembler $ecoContext,
        private readonly EcoToolSelector $ecoTools,
        private readonly AiEntitlementGuard $entitlementGuard,
        private readonly AiRunRuntime $runtime,
    ) {}

    /**
     * @param  array{session: AiChatSession, branch: AiChatBranch, user_message: AiChatMessage, run: AiChatRun, parent_id: ?int}  $turn
     */
    public function prepare(User $user, string $userPrompt, array $turn, ?AiScienceExecution $resume = null): AiTurnState
    {
        $session = $turn['session'];
        $branch = $turn['branch'];
        $userMessage = $turn['user_message'];
        $run = $turn['run'];
        $expectedAttempt = (int) $run->attempts;
        $startedAt = microtime(true);

        $run->update(['heartbeat_at' => now(), 'lease_expires_at' => now()->addMinutes(6)]);

        $assistant = $this->resolveAssistant($user);
        $ecoPolicy = $this->resolveEcoPolicy($run, $startedAt, $expectedAttempt);

        $isExplicitEco = $run->response_mode === ResponseMode::Eco->value;
        $isCompactEco = $ecoPolicy !== null && $ecoPolicy->instructionProfile === EcoContextPolicy::COMPACT_INSTRUCTIONS;
        $codingDelegationEnabled = (bool) config('services.ai_coding_delegation_enabled', false)
            && ! $isExplicitEco
            && ! $isCompactEco;

        $systemInstruction = $this->buildBaseSystemInstruction(
            $user,
            $assistant,
            $ecoPolicy,
            $codingDelegationEnabled,
            $isCompactEco
        );
        if ($turn['parent_id'] === null && is_string($run->welcome_prompt_key)) {
            $systemInstruction .= $this->instructionBuilder->welcomePromptSection($run->welcome_prompt_key);
        }

        $minimumOutputTokens = $codingDelegationEnabled
            ? 0
            : max(4096, min(16384, (int) config('ai_eco.max_output_tokens', 8192)));

        $thinkingEffort = $this->entitlementGuard->clampThinkingEffort($user, $assistant->thinking_effort ?? ThinkingEffort::High);
        $rootThinkingEffort = $isCompactEco
            ? $thinkingEffort->clampTo(ThinkingEffort::ecoRootCap())
            : $thinkingEffort;

        $runStartedAt = hrtime(true) / 1_000_000_000;
        $deadlineAt = $runStartedAt + $this->inferencePolicy->runTimeoutSeconds($thinkingEffort);
        $run->update(['lease_expires_at' => now()->addSeconds($this->inferencePolicy->runTimeoutSeconds($thinkingEffort) + 30)]);

        $lineage = $this->branchService->recentLineage($session, $turn['parent_id']);
        $availableScience = $this->scienceContracts->ancestors($lineage);
        $sourceArtifacts = $this->resolveSourceArtifacts($lineage);

        $ecoScienceEvidenceLoaded = false;
        if ($availableScience->isNotEmpty() && $codingDelegationEnabled) {
            $systemInstruction .= "\nScientific contract step IDs available on this branch: ".implode(', ', $availableScience->keys()->all()).'. Use science_step_id when implementing a calculator from one of these results.';
        }
        if ($ecoPolicy !== null && ($availableScience->isNotEmpty() || $this->scienceContracts->hasCompletedEvidence($lineage))) {
            $systemInstruction .= $this->scienceDelegation->ecoEvidenceInstruction(
                includeAnswerPolicy: ! $codingDelegationEnabled
            );
            $ecoScienceEvidenceLoaded = true;
        }

        if ($sourceArtifacts->isNotEmpty()) {
            $systemInstruction .= "\nArtefak pada cabang ini (ID pesan asisten, urutan lama ke baru): ".implode(', ', $sourceArtifacts->keys()->all());
        }

        [$messageHistory, $tools, $contextMetadata] = $this->prepareInitialContext(
            $user,
            $run,
            $branch,
            $userPrompt,
            $lineage,
            $systemInstruction,
            $ecoPolicy,
            $isCompactEco,
            $codingDelegationEnabled,
            $ecoScienceEvidenceLoaded,
            $resume !== null
        );

        $state = new AiTurnState(
            user: $user,
            userPrompt: $userPrompt,
            session: $session,
            branch: $branch,
            userMessage: $userMessage,
            run: $run,
            parentId: $turn['parent_id'],
            expectedAttempt: $expectedAttempt,
            ecoPolicy: $ecoPolicy,
            isCompactEco: $isCompactEco,
            codingDelegationEnabled: $codingDelegationEnabled,
            minimumOutputTokens: $minimumOutputTokens,
            lineage: $lineage,
            availableScience: $availableScience,
            sourceArtifacts: $sourceArtifacts,
            systemInstruction: $systemInstruction,
            messageHistory: $messageHistory,
            tools: $tools,
            thinkingEffort: $thinkingEffort,
            rootThinkingEffort: $rootThinkingEffort,
            startedAt: $startedAt,
            runStartedAt: $runStartedAt,
            deadlineAt: $deadlineAt,
            ecoScienceEvidenceLoaded: $ecoScienceEvidenceLoaded,
            contextMetadata: $contextMetadata,
        );

        if ($resume !== null) {
            $state->restoreFromCheckpoint(
                ScienceCheckpoint::decode($resume->private_payload['checkpoint']),
                $resume,
                $this->scienceDelegation,
                $this->scienceContracts
            );
            $this->runtime->heartbeat($run, $state->deadlineAt);
        }

        return $state;
    }

    private function resolveAssistant(User $user): UserAiAssistant
    {
        return UserAiAssistant::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'assistant_name' => 'PolyBot',
                'personality_tone' => 'friendly_peer',
            ]
        );
    }

    private function resolveEcoPolicy(AiChatRun $run, float $startedAt, int $expectedAttempt): ?EcoContextPolicy
    {
        $ecoPolicy = EcoContextPolicy::fromArray($run->context_policy);
        $isExplicitEco = $run->response_mode === ResponseMode::Eco->value;

        // Default runs admitted before the promotion have no compact context policy.
        if ($ecoPolicy === null && ($isExplicitEco || $run->context_policy !== null)) {
            Log::warning('ai.eco.policy_unsupported', ['run_id' => $run->id, 'request_id' => $run->request_id]);
            $this->runStateManager->fail(
                $run,
                $isExplicitEco ? 'eco_unavailable' : 'run_failed',
                false,
                $this->runtime->elapsedMilliseconds($startedAt),
                $expectedAttempt
            );
            throw new AiEcoUnavailableException('persisted_policy_unavailable');
        }

        return $ecoPolicy;
    }

    private function buildBaseSystemInstruction(
        User $user,
        UserAiAssistant $assistant,
        ?EcoContextPolicy $ecoPolicy,
        bool $codingDelegationEnabled,
        bool $isCompactEco
    ): string {
        if ($ecoPolicy === null) {
            return $this->instructionBuilder->build($user, $assistant)
                .($codingDelegationEnabled
                    ? $this->codingDelegation->instruction()
                    : $this->codingDelegation->disabledInstruction())
                .$this->scienceDelegation->instruction();
        }

        $delegationInstructions = $codingDelegationEnabled
            ? $this->codingDelegation->ecoInstruction().$this->scienceDelegation->ecoInstruction()
            : ($isCompactEco
                ? $this->codingDelegation->compactEcoInstruction().$this->scienceDelegation->compactEcoInstruction()
                : $this->codingDelegation->disabledInstruction().$this->scienceDelegation->ecoInstruction());

        return $this->instructionBuilder->buildEco(
            $user,
            $assistant,
            $delegationInstructions,
            compact: $isCompactEco,
        );
    }

    /**
     * @param  Collection<int, AiChatMessage>  $lineage
     * @return Collection<int, AiChatMessage>
     */
    private function resolveSourceArtifacts(Collection $lineage): Collection
    {
        return $lineage
            ->filter(fn (AiChatMessage $message): bool => $message->role === 'assistant'
                && $message->status === 'completed'
                && (str_contains($message->content, '```') || str_contains($message->content, '~~~')))
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, AiChatMessage>  $lineage
     * @return array{0: list<LlmMessage>, 1: list<array<string, mixed>>, 2: ?array<string, mixed>}
     */
    private function prepareInitialContext(
        User $user,
        AiChatRun $run,
        AiChatBranch $branch,
        string $userPrompt,
        Collection $lineage,
        string $systemInstruction,
        ?EcoContextPolicy $ecoPolicy,
        bool $isCompactEco,
        bool $codingDelegationEnabled,
        bool $ecoScienceEvidenceLoaded,
        bool $isResuming
    ): array {
        if ($ecoPolicy === null) {
            $messageHistory = $this->contextAssembler->assemble($lineage, $branch);
            $messageHistory[] = new LlmMessage(role: 'user', content: $userPrompt);
            $tools = [
                ...$this->toolSelection->declarations($userPrompt, $messageHistory),
                ...($codingDelegationEnabled ? [$this->codingDelegation->declaration()] : []),
                $this->scienceDelegation->declaration(),
            ];

            return [$messageHistory, $tools, null];
        }

        if ($isResuming) {
            // Resume exclusively from the checkpoint; never re-plan a suspended tool sequence.
            return [[], [], null];
        }

        $recentUsers = $lineage
            ->where('status', 'completed')
            ->where('role', 'user')
            ->take(-2)
            ->map(fn ($message) => new LlmMessage('user', $message->content))
            ->values()
            ->all();

        $tools = $this->ecoTools->declarations(
            $userPrompt,
            $recentUsers,
            compact: $isCompactEco,
            includeCoding: $codingDelegationEnabled
        );
        $prepared = $this->ecoContext->assemble($lineage, $branch, $userPrompt, $systemInstruction, $tools, $ecoPolicy);
        $userMessageContent = $userPrompt."\n\n".$this->instructionBuilder->currentTimeMetadata($user);
        $messageHistory = [...$prepared['history'], new LlmMessage('user', $userMessageContent)];
        $contextMetadata = [
            ...$prepared['metadata'],
            'mode' => $run->response_mode,
            'instruction_profile' => $ecoPolicy->instructionProfile,
            'science_evidence_loaded' => $ecoScienceEvidenceLoaded,
        ];
        Log::info('ai.eco.context_prepared', ['run_id' => $run->id, 'request_id' => $run->request_id, ...$contextMetadata]);

        return [$messageHistory, $tools, $contextMetadata];
    }
}
