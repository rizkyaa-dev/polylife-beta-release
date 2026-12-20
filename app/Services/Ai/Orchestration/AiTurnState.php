<?php

namespace App\Services\Ai\Orchestration;

use App\Models\AiChatBranch;
use App\Models\AiChatMessage;
use App\Models\AiChatRun;
use App\Models\AiChatRunStep;
use App\Models\AiChatSession;
use App\Models\AiScienceExecution;
use App\Models\User;
use App\Services\Ai\AiCodingDelegation;
use App\Services\Ai\DTOs\LlmMessage;
use App\Services\Ai\Eco\EcoContextPolicy;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Science\AiScienceDelegation;
use App\Services\Ai\Science\ScienceContractStore;
use App\Services\Ai\Science\ScienceTaskPolicy;
use Illuminate\Support\Collection;

final class AiTurnState
{
    public int $iterations = 0;

    public int $ecoContextRoundCredit = 0;

    public int $stepSequence = 0;

    public int $totalToolCalls = 0;

    public bool $delegationBoundaryEnforced = false;

    public ?bool $scienceAnswerOnly = null;

    /** @var list<array<string, mixed>> */
    public array $proposals = [];

    /** @var list<array<string, mixed>> */
    public array $proposalRows = [];

    /** @var array<string, array<string, mixed>> */
    public array $toolResultsByInvocation = [];

    /**
     * @param  Collection<int, AiChatMessage>  $lineage
     * @param  Collection<int, AiChatRunStep>  $availableScience
     * @param  Collection<int, AiChatMessage>  $sourceArtifacts
     * @param  list<LlmMessage>  $messageHistory
     * @param  list<array<string, mixed>>  $tools
     * @param  array<string, mixed>|null  $contextMetadata
     */
    public function __construct(
        public readonly User $user,
        public readonly string $userPrompt,
        public readonly AiChatSession $session,
        public readonly AiChatBranch $branch,
        public readonly AiChatMessage $userMessage,
        public readonly AiChatRun $run,
        public readonly ?int $parentId,
        public readonly int $expectedAttempt,
        public readonly ?EcoContextPolicy $ecoPolicy,
        public readonly bool $isCompactEco,
        public readonly bool $codingDelegationEnabled,
        public readonly int $minimumOutputTokens,
        public readonly Collection $lineage,
        public readonly Collection $availableScience,
        public readonly Collection $sourceArtifacts,
        public string $systemInstruction,
        public array $messageHistory,
        public array $tools,
        public ThinkingEffort $thinkingEffort,
        public ThinkingEffort $rootThinkingEffort,
        public float $startedAt,
        public float $runStartedAt,
        public float $deadlineAt,
        public bool $ecoScienceEvidenceLoaded = false,
        public readonly ?array $contextMetadata = null,
    ) {}

    public function nextStepSequence(): int
    {
        return ++$this->stepSequence;
    }

    public function specialistThinkingEffort(): ThinkingEffort
    {
        return $this->isCompactEco
            ? $this->thinkingEffort->clampTo(ThinkingEffort::ecoSpecialistCap())
            : $this->thinkingEffort;
    }

    public function allowsCodeFencePreview(): bool
    {
        return ! $this->codingDelegationEnabled && $this->scienceAnswerOnly !== true;
    }

    public function mustEnforceCodeBoundary(): bool
    {
        return $this->scienceAnswerOnly === true || $this->codingDelegationEnabled;
    }

    public function attachScienceEvidence(AiScienceDelegation $scienceDelegation): void
    {
        if ($this->ecoPolicy === null || $this->ecoScienceEvidenceLoaded) {
            return;
        }

        // Promoted Default (codingDelegationEnabled=true) already embeds ANSWER_INSTRUCTION
        // via ScienceTaskPolicy::mainInstruction(); Explicit Eco loads it lazily here.
        $this->systemInstruction .= $scienceDelegation->ecoEvidenceInstruction(
            includeAnswerPolicy: ! $this->codingDelegationEnabled
        );
        $this->ecoScienceEvidenceLoaded = true;
    }

    public function applyBoundaryCorrection(AiCodingDelegation $codingDelegation): void
    {
        $this->delegationBoundaryEnforced = true;

        if ($this->scienceAnswerOnly) {
            $this->systemInstruction .= "\n".ScienceTaskPolicy::ANSWER_INSTRUCTION;

            return;
        }

        $this->tools = [$codingDelegation->declaration()];
        $this->systemInstruction .= "\nImplementasi Anda tidak diterima: gunakan delegate_code_generation dengan brief lengkap untuk permintaan ini. Jangan keluarkan source code sendiri.";
    }

    /** @return list<string> */
    public function userLineageContents(): array
    {
        return $this->lineage
            ->where('role', 'user')
            ->where('status', 'completed')
            ->pluck('content')
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    public function toCheckpointPayload(string $invocationKey, string $callId): array
    {
        return [
            'history' => $this->messageHistory,
            'system_instruction' => $this->systemInstruction,
            'tools' => $this->tools,
            'thinking_effort' => $this->thinkingEffort->value,
            'iterations' => $this->iterations,
            'step_sequence' => $this->stepSequence,
            'total_tool_calls' => $this->totalToolCalls,
            'invocation_results' => $this->toolResultsByInvocation,
            'proposals' => $this->proposals,
            'proposal_rows' => $this->proposalRows,
            'boundary_enforced' => $this->delegationBoundaryEnforced,
            'run_budget_seconds' => $this->deadlineAt - $this->runStartedAt,
            'processing_started_at' => $this->startedAt,
            'pending_invocation_key' => $invocationKey,
            'pending_call_id' => $callId,
            'science_answer_only' => $this->scienceAnswerOnly,
            ...($this->ecoPolicy !== null ? [
                'eco_context_round_credit' => $this->ecoContextRoundCredit,
                'eco_science_evidence_loaded' => $this->ecoScienceEvidenceLoaded,
            ] : []),
        ];
    }

    /** @param  array<string, mixed>  $saved */
    public function restoreFromCheckpoint(
        array $saved,
        AiScienceExecution $resume,
        AiScienceDelegation $scienceDelegation,
        ScienceContractStore $scienceContracts
    ): void {
        $this->messageHistory = $saved['history'];
        $this->systemInstruction = $saved['system_instruction'];
        $this->tools = $saved['tools'];

        if (! $this->codingDelegationEnabled) {
            $this->tools = array_values(array_filter(
                $this->tools,
                fn (array $tool): bool => ($tool['name'] ?? null) !== AiCodingDelegation::TOOL_NAME
            ));
        }

        // Restore explicit answer-only state when persisted; fall back to tool inspection for older checkpoints.
        $this->scienceAnswerOnly = array_key_exists('science_answer_only', $saved)
            ? ($saved['science_answer_only'] === null ? null : (bool) $saved['science_answer_only'])
            : ! in_array(AiCodingDelegation::TOOL_NAME, array_column($this->tools, 'name'), true);

        $this->thinkingEffort = ThinkingEffort::from($saved['thinking_effort']);
        $this->rootThinkingEffort = $this->isCompactEco
            ? $this->thinkingEffort->clampTo(ThinkingEffort::ecoRootCap())
            : $this->thinkingEffort;

        $this->iterations = $saved['iterations'];
        $this->ecoContextRoundCredit = $this->ecoPolicy === null
            ? 0
            : min(1, max(0, (int) ($saved['eco_context_round_credit'] ?? 0)));
        $this->ecoScienceEvidenceLoaded = $this->ecoPolicy !== null
            && ($saved['eco_science_evidence_loaded'] ?? false) === true;
        $this->stepSequence = $saved['step_sequence'];
        $this->totalToolCalls = $saved['total_tool_calls'];
        $this->toolResultsByInvocation = $saved['invocation_results'];
        $this->proposals = $saved['proposals'];
        $this->proposalRows = $saved['proposal_rows'];
        $this->delegationBoundaryEnforced = $saved['boundary_enforced'];

        $remaining = (float) now()->diffInMilliseconds($resume->deadline_at, false) / 1000;
        $this->deadlineAt = hrtime(true) / 1_000_000_000 + $remaining;
        $this->runStartedAt = $this->deadlineAt - $saved['run_budget_seconds'];
        $this->startedAt = (float) $saved['processing_started_at'];

        $result = $resume->private_payload['result'];
        $this->toolResultsByInvocation[$saved['pending_invocation_key']] = $result;
        $this->messageHistory[] = new LlmMessage('tool', toolResult: [
            'call_id' => $saved['pending_call_id'],
            'tool_name' => AiScienceDelegation::TOOL_NAME,
            'result' => $scienceDelegation->toolResult($result, $this->ecoPolicy !== null),
        ]);

        $resumedStep = AiChatRunStep::query()->findOrFail($resume->step_id);
        if ($scienceContracts->isUsable($resumedStep)) {
            $this->availableScience->put($resume->step_id, $resumedStep);
        }
    }
}
