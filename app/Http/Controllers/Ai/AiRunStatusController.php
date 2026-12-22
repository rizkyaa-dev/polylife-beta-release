<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiChatRun;
use App\Services\Ai\AiChatResponseFactory;
use App\Services\Ai\AiProposalPresenter;
use App\Services\Ai\AiReplyPreview;
use App\Services\Ai\AiRunErrorPresenter;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\AiTokenUsageSummary;
use App\Services\Ai\Science\Client\ClientComputationPresenter;
use App\Services\Ai\Science\ScienceExecutionBroker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AiRunStatusController extends Controller
{
    public function __construct(
        private readonly AiChatResponseFactory $responseFactory,
        private readonly AiRunErrorPresenter $errorPresenter,
        private readonly AiRunStateManager $runStateManager,
        private readonly ScienceExecutionBroker $scienceBroker,
        private readonly AiProposalPresenter $proposalPresenter
    ) {}

    public function events(Request $request, int $run): StreamedResponse
    {
        return $this->streamRun($request, $run, false);
    }

    public function mobileEvents(Request $request, int $run): StreamedResponse
    {
        return $this->streamRun($request, $run, true);
    }

    private function streamRun(Request $request, int $run, bool $mobile): StreamedResponse
    {
        // Authorize before committing headers. Reconnect with a fresh snapshot, never replay a turn.
        $current = $this->ownedRunWithCurrentStatus($request, $run);

        return response()->stream(function () use ($request, $run, $mobile, $current): void {
            // Keep the single-threaded development server available for Stop and science receipts.
            $until = microtime(true) + (PHP_SAPI === 'cli-server' ? 1 : 12);
            $refreshAt = 0;
            $previous = '';
            do {
                $now = microtime(true);
                $preview = $previous;
                if ($now < $refreshAt && $current->stream_reply) {
                    $preview = AiReplyPreview::read($current) ?? '';
                }
                if ($now >= $refreshAt || ($previous !== '' && $preview === '')) {
                    if ($refreshAt !== 0) {
                        $current = $this->ownedRunWithCurrentStatus($request, $run);
                    }
                    $response = $mobile ? $this->mobileStatus($request, $current) : $this->webStatus($current);
                    $data = $response->getData(true);
                    $preview = $data['partial_reply'] ?? '';
                    // The preview cache key changes when the worker claims the first attempt.
                    $refreshAt = $now + ($current->attempts === 0 ? 0.3 : 1);
                } elseif ($preview !== $previous) {
                    $data = str_starts_with($preview, $previous)
                        ? ['delta' => substr($preview, strlen($previous))]
                        : ['partial_reply' => $preview];
                } else {
                    $data = null;
                }
                if ($data !== null) {
                    $previous = $preview;
                    $this->emitEvent($data);
                    if (($data['status'] ?? 'running') !== 'running' || connection_aborted()) {
                        return;
                    }
                }
                usleep(120_000);
            } while (microtime(true) < $until && ! connection_aborted());
            $this->emitEvent(['reconnect' => true]);
        }, 200, [
            'Content-Type' => 'text/event-stream; charset=UTF-8',
            'Cache-Control' => 'private, no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    private function emitEvent(array $data): void
    {
        echo 'data: '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n\n";
        if (! app()->runningUnitTests() && ob_get_level() > 0 && (ob_get_status()['flags'] & PHP_OUTPUT_HANDLER_FLUSHABLE)) {
            ob_flush();
        }
        flush();
    }

    public function runStatus(Request $request, int $run): JsonResponse
    {
        return $this->webStatus($this->ownedRunWithCurrentStatus($request, $run));
    }

    private function webStatus(AiChatRun $chatRun): JsonResponse
    {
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
        return $this->mobileStatus($request, $this->ownedRunWithCurrentStatus($request, $run));
    }

    private function mobileStatus(Request $request, AiChatRun $chatRun): JsonResponse
    {
        $includeProcess = self::requestIncludes($request, 'process');

        if ($chatRun->status === 'completed') {
            $assistantMessage = $chatRun->assistantMessage;
            if ($assistantMessage !== null) {
                $user = $chatRun->session?->user;
                $proposals = $chatRun->session !== null
                    ? ($this->proposalPresenter->presentForMessages($chatRun->session, collect([$assistantMessage]))[$assistantMessage->id] ?? [])
                    : [];

                return response()->json([
                    'status' => 'success',
                    'run_id' => $chatRun->id,
                    'reply' => $assistantMessage->content,
                    'entitlement' => $user ? app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($user) : null,
                    ...($proposals !== [] ? ['proposals' => $proposals] : []),
                    ...($includeProcess ? ['process' => self::presentProcess($chatRun)] : []),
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
            ...($includeProcess ? ['process' => self::presentProcess($chatRun)] : []),
        ], 202);
    }

    /**
     * Check whether a comma-delimited or array `include` query param contains a feature flag.
     */
    public static function requestIncludes(Request $request, string $feature): bool
    {
        $raw = $request->query('include');
        $values = is_array($raw)
            ? array_filter($raw, 'is_string')
            : (is_string($raw) ? explode(',', $raw) : []);

        return in_array($feature, array_map('trim', $values), true);
    }

    /**
     * Build a sanitized process-step payload for owner-scoped mobile responses.
     *
     * @return array{
     *     phase: string,
     *     duration_ms: ?int,
     *     steps: list<array{
     *         kind: string,
     *         status: string,
     *         label: string,
     *         execution_mode: ?string,
     *         duration_ms: ?int
     *     }>
     * }
     */
    public static function presentProcess(AiChatRun $chatRun): array
    {
        $steps = $chatRun->relationLoaded('steps')
            ? $chatRun->steps
            : $chatRun->steps()
                ->select(['id', 'run_id', 'kind', 'status', 'label', 'public_metadata', 'private_payload', 'duration_ms'])
                ->get();

        $stepLabels = ClientComputationPresenter::labels($steps);

        $phase = match ($chatRun->status) {
            'completed' => 'completed',
            'failed' => 'failed',
            default => $chatRun->heartbeat_at === null && $chatRun->science_execution_id === null
                ? 'queued'
                : 'processing',
        };

        return [
            'phase' => $phase,
            'duration_ms' => $chatRun->duration_ms !== null ? (int) $chatRun->duration_ms : null,
            'steps' => $steps->map(fn ($step): array => [
                'kind' => $step->kind,
                'status' => ClientComputationPresenter::status($step),
                'label' => $stepLabels[$step->id],
                'execution_mode' => $step->public_metadata['execution_mode'] ?? null,
                'duration_ms' => $step->duration_ms !== null ? (int) $step->duration_ms : null,
            ])->values()->all(),
        ];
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
