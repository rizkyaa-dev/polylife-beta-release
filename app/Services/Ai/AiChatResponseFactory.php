<?php

namespace App\Services\Ai;

use App\Models\AiChatRun;
use App\Services\Ai\Science\Client\ClientComputationPresenter;

final class AiChatResponseFactory
{
    public function __construct(
        private readonly AiMarkdownRenderer $markdownRenderer,
        private ?\App\Services\Ai\Subscription\AiEntitlementResolver $entitlementResolver = null
    ) {
        $this->entitlementResolver ??= app(\App\Services\Ai\Subscription\AiEntitlementResolver::class);
    }

    /** @return array<string, mixed> */
    public function completed(AiChatRun $run): array
    {
        $run->loadMissing(['session', 'branch', 'userMessage', 'assistantMessage', 'steps']);
        $userMessage = $run->userMessage;
        $assistantMessage = $run->assistantMessage;
        $manifest = AiCodeArtifactManifest::forRun($run);
        $stepLabels = ClientComputationPresenter::labels($run->steps);
        if (! $userMessage || ! $assistantMessage || ! $run->session || ! $run->branch) {
            throw new \LogicException('Run AI selesai tanpa hasil percakapan yang lengkap.');
        }

        $versions = $run->session->messages()
            ->where('revision_group_id', $userMessage->revision_group_id)
            ->where('role', 'user')
            ->where('status', 'completed')
            ->oldest('id')
            ->get();

        $renderedHtml = $this->markdownRenderer->render($assistantMessage->content, $manifest);

        return [
            'status' => 'success',
            'session_id' => $run->session->id,
            'session_tokens' => AiTokenUsageSummary::session($run->session_id),
            'entitlement' => $run->session->user ? $this->entitlementResolver->summaryFor($run->session->user) : null,
            'active_branch_id' => $run->branch->id,
            'reply' => $assistantMessage->content,
            'reply_html' => $renderedHtml,
            'proposals' => $assistantMessage->tool_calls_json ?? [],
            'user_message' => [
                'id' => $userMessage->id,
                'content' => $userMessage->content,
                'branch_id' => $userMessage->branch_id,
                'revision_index' => $versions->search(fn ($version) => $version->is($userMessage)) + 1,
                'revision_count' => $versions->count(),
                'versions' => $versions->map(fn ($version) => [
                    'message_id' => $version->id,
                    'branch_id' => $version->branch_id,
                ])->values(),
            ],
            'assistant_message' => [
                'id' => $assistantMessage->id,
                'content' => $assistantMessage->content,
                'html' => $renderedHtml,
            ],
            'run' => [
                'id' => $run->id,
                'status' => $run->status,
                'duration_ms' => $run->duration_ms,
                'tokens' => AiTokenUsageSummary::run($run),
                'steps' => $run->steps->map(fn ($step) => [
                    'kind' => $step->kind,
                    'status' => ClientComputationPresenter::status($step),
                    'label' => $stepLabels[$step->id],
                    'execution_mode' => $step->public_metadata['execution_mode'] ?? null,
                    'tokens' => $step->public_metadata['tokens'] ?? null,
                    'client_computation' => ClientComputationPresenter::details($step->private_payload),
                    'duration_ms' => $step->duration_ms,
                ])->values(),
            ],
        ];
    }
}
