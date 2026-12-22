<?php

namespace App\Services\Ai;

use App\Models\AiActionProposal;
use App\Models\AiChatMessage;
use App\Models\AiChatSession;
use Illuminate\Support\Collection;

final class AiProposalPresenter
{
    public function __construct(
        private readonly AiActionReceiptPresenter $receiptPresenter
    ) {}

    /**
     * Present proposals embedded in assistant messages with their persisted DB status.
     *
     * @param  Collection<int, AiChatMessage>  $messages
     * @return array<int, list<array<string, mixed>>> Keyed by message ID.
     */
    public function presentForMessages(AiChatSession $session, Collection $messages): array
    {
        $assistantMessages = $messages
            ->filter(fn (AiChatMessage $message) => $message->role === 'assistant' && ! empty($message->tool_calls_json));

        if ($assistantMessages->isEmpty()) {
            return [];
        }

        $actionIds = $assistantMessages
            ->flatMap(fn (AiChatMessage $message) => collect($message->tool_calls_json ?? [])->pluck('action_id'))
            ->filter(fn ($id) => is_string($id) && $id !== '')
            ->unique()
            ->values();

        /** @var Collection<string, AiActionProposal> $states */
        $states = $actionIds->isEmpty()
            ? collect()
            : $session->proposals()
                ->whereIn('action_id', $actionIds)
                ->get()
                ->keyBy('action_id');

        $presented = [];

        foreach ($assistantMessages as $message) {
            $items = [];

            foreach ($message->tool_calls_json ?? [] as $raw) {
                if (! is_array($raw)) {
                    continue;
                }

                $actionId = isset($raw['action_id']) ? (string) $raw['action_id'] : '';
                if ($actionId === '') {
                    continue;
                }

                $state = $states->get($actionId);
                $expiresAt = $state?->expires_at?->toIso8601String()
                    ?? (isset($raw['expires_at']) ? (string) $raw['expires_at'] : null);
                $expired = $state !== null
                    ? $state->isExpired()
                    : ($expiresAt !== null && now()->isAfter($expiresAt));
                $status = $state?->status ?? ($expired ? 'expired' : 'pending');
                if ($status === 'pending' && $expired) {
                    $status = 'expired';
                }

                $toolName = $state?->tool_name ?? (string) ($raw['tool_name'] ?? '');
                $item = [
                    'action_id' => $actionId,
                    'tool_name' => $toolName,
                    'summary' => (string) ($raw['summary'] ?? $state?->summary ?? 'Usulan perubahan data'),
                    'expires_at' => $expiresAt,
                    'status' => $status,
                ];

                if ($status === 'pending') {
                    $item['signature'] = (string) ($raw['signature'] ?? $state?->signature ?? '');
                }

                if ($status === 'confirmed') {
                    $item['receipt'] = $this->receiptPresenter->present($toolName);
                }

                $items[] = $item;
            }

            if ($items !== []) {
                $presented[$message->id] = $items;
            }
        }

        return $presented;
    }
}
