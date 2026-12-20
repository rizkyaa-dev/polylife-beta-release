<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiChatRun;
use App\Services\Ai\AiChatResponseFactory;
use App\Services\Ai\AiReplyPreview;
use App\Services\Ai\AiRunErrorPresenter;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\AiTokenUsageSummary;
use App\Services\Ai\Science\Client\ClientComputationPresenter;
use App\Services\Ai\Science\ScienceExecutionBroker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiRunStatusController extends Controller
{
    public function __construct(
        private readonly AiChatResponseFactory $responseFactory,
        private readonly AiRunErrorPresenter $errorPresenter,
        private readonly AiRunStateManager $runStateManager,
        private readonly ScienceExecutionBroker $scienceBroker
    ) {}

    public function runStatus(Request $request, int $run): JsonResponse
    {
        $chatRun = $this->ownedRunWithCurrentStatus($request, $run);

        if ($chatRun->status === 'completed') {
            return response()->json($this->responseFactory->completed($chatRun));
        }
        if ($chatRun->status === 'failed') {
            $tokenSummary = [
                'run' => ['tokens' => AiTokenUsageSummary::run($chatRun)],
                'session_tokens' => AiTokenUsageSummary::session($chatRun->session_id),
            ];
            if ($chatRun->error_code === 'user_cancelled') {
                return response()->json([
                    ...$tokenSummary,
                    'status' => 'cancelled',
                    'run_id' => $chatRun->id,
                    'message' => $this->errorPresenter->message($chatRun->error_code),
                ]);
            }

            return response()->json([
                ...$tokenSummary,
                'status' => 'failed',
                'run_id' => $chatRun->id,
                'retryable' => $chatRun->retryable,
                'message' => $this->errorPresenter->message($chatRun->error_code),
            ]);
        }

        $steps = $chatRun->steps()
            ->select(['id', 'run_id', 'kind', 'status', 'label', 'public_metadata', 'private_payload'])
            ->get();
        $stepLabels = ClientComputationPresenter::labels($steps);
        $preview = $chatRun->stream_reply ? AiReplyPreview::read($chatRun) : null;

        return response()->json([
            'status' => 'running',
            'run_id' => $chatRun->id,
            ...($preview !== null ? ['partial_reply' => $preview] : []),
            'phase' => $chatRun->heartbeat_at === null && $chatRun->science_execution_id === null ? 'queued' : 'processing',
            'science_execution' => $this->scienceBroker->offer($chatRun),
            'steps' => $steps->map(fn ($step) => [
                'kind' => $step->kind,
                'status' => ClientComputationPresenter::status($step),
                'label' => $stepLabels[$step->id],
                'execution_mode' => $step->public_metadata['execution_mode'] ?? null,
            ])->values(),
        ], 202, ['Cache-Control' => 'no-store, private']);
    }

    public function mobileRunStatus(Request $request, int $run): JsonResponse
    {
        $chatRun = $this->ownedRunWithCurrentStatus($request, $run);

        if ($chatRun->status === 'completed') {
            $assistantMessage = $chatRun->assistantMessage;
            if ($assistantMessage !== null) {
                $user = $chatRun->session?->user;

                return response()->json([
                    'status' => 'success',
                    'run_id' => $chatRun->id,
                    'reply' => $assistantMessage->content,
                    'entitlement' => $user ? app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($user) : null,
                ]);
            }

            report(new \LogicException('Run AI selesai tanpa pesan asisten.'));

            return response()->json([
                'status' => 'failed', 'run_id' => $chatRun->id,
                'message' => $this->errorPresenter->message('run_failed'),
            ]);
        }

        if ($chatRun->status === 'failed') {
            return response()->json([
                'status' => $chatRun->error_code === 'user_cancelled' ? 'cancelled' : 'failed',
                'run_id' => $chatRun->id,
                'message' => $this->errorPresenter->message($chatRun->error_code),
            ]);
        }

        $preview = $chatRun->stream_reply ? AiReplyPreview::read($chatRun) : null;

        $offer = $this->scienceBroker->offer($chatRun);

        return response()->json([
            'status' => 'running', 'run_id' => $chatRun->id,
            ...($offer ? ['science_execution' => ['id' => $offer['id']]] : []),
            ...($preview !== null ? ['partial_reply' => $preview] : []),
        ], 202);
    }

    private function ownedRunWithCurrentStatus(Request $request, int $run): AiChatRun
    {
        $chatRun = AiChatRun::query()
            ->whereKey($run)
            ->whereHas('session', fn ($query) => $query->where('user_id', $request->user()->id))
            ->firstOrFail();

        if ($chatRun->status === 'running' && $chatRun->heartbeat_at === null) {
            if ($this->runStateManager->failIfWorkerDidNotStart($chatRun)) {
                $chatRun->refresh();
            }
        }

        if ($chatRun->status === 'running' && $chatRun->lease_expires_at?->isPast()) {
            $this->runStateManager->expire($chatRun);
            $chatRun->refresh();
        }

        return $chatRun;
    }
}
