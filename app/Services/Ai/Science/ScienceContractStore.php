<?php

namespace App\Services\Ai\Science;

use App\Models\AiChatRunStep;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Manages reusable computed scientific references on a conversation branch. */
final class ScienceContractStore
{
    public function ancestors(Collection $lineage): Collection
    {
        $ids = $lineage->filter(fn ($message) => $message->role === 'assistant' && $message->status === 'completed')->pluck('id');
        if ($ids->isEmpty()) {
            return collect();
        }

        return AiChatRunStep::query()->where('tool_name', AiScienceDelegation::TOOL_NAME)->where('status', 'completed')
            ->whereHas('run', fn ($query) => $query->whereIn('assistant_message_id', $ids))
            ->latest('id')->limit(8)->get()->filter(fn ($step) => $this->isUsable($step))
            ->take(4)->keyBy('id');
    }

    /** True when the branch already has a completed science execution receipt, including client-side scripts. */
    public function hasCompletedEvidence(Collection $lineage): bool
    {
        $ids = $lineage->filter(fn ($message) => $message->role === 'assistant' && $message->status === 'completed')->pluck('id');
        if ($ids->isEmpty()) {
            return false;
        }

        return AiChatRunStep::query()->where('tool_name', AiScienceDelegation::TOOL_NAME)->where('status', 'completed')
            ->whereHas('run', fn ($query) => $query->whereIn('assistant_message_id', $ids))
            ->latest('id')->limit(8)->get()
            ->contains(function (AiChatRunStep $step): bool {
                $payload = $step->private_payload;

                return is_array($payload)
                    && in_array($payload['status'] ?? null, ['computed', 'ready', 'client_computed'], true)
                    && is_array($payload['result'] ?? null);
            });
    }

    /** @return array<string, mixed> */
    public function resolve(int $id, Collection $available): array
    {
        $step = $available->get($id);
        $payload = $step?->private_payload;
        if (! $this->isUsable($step)) {
            throw ValidationException::withMessages(['science_step_id' => 'A computed scientific contract is not available on this branch.']);
        }

        return [
            'step_id' => $id,
            'tier' => $payload['tier'] ?? 'unknown',
            'reference_result' => $payload['result'],
            'model_verification' => $payload['model_verification'] ?? 'server_executed',
            'version' => $payload['version'] ?? null,
        ];
    }

    public function isUsable(?AiChatRunStep $step): bool
    {
        if (! $step || $step->tool_name !== AiScienceDelegation::TOOL_NAME || $step->status !== 'completed') {
            return false;
        }
        $payload = $step->private_payload;
        if (! is_array($payload)) {
            return false;
        }

        $verification = $payload['result']['verification']['status'] ?? null;

        return ($payload['status'] ?? null) === 'computed'
            && ($payload['result']['status'] ?? null) === 'computed'
            && in_array($verification, ['server_evaluated_expression', 'server_sandbox_executed'], true);
    }
}
