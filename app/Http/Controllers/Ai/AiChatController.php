<?php

namespace App\Http\Controllers\Ai;

use App\Http\Controllers\Controller;
use App\Models\AiChatRun;
use App\Services\Ai\ActionProposalExecutor;
use App\Services\Ai\AiActionReceiptPresenter;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\AiMessageLimits;
use App\Services\Ai\AiWelcomeGreetingService;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiActionException;
use App\Services\Ai\Exceptions\AiConversationBusyException;
use App\Services\Ai\Exceptions\AiEcoUnavailableException;
use App\Services\Ai\Exceptions\AiIdempotencyConflictException;
use App\Services\Ai\Exceptions\AiSystemCapacityException;
use App\Services\Ai\Exceptions\AiUserCapacityException;
use App\Services\Ai\Science\Client\ClientComputationContract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class AiChatController extends Controller
{
    public function __construct(
        private readonly AiAgentOrchestrator $orchestrator,
        private readonly ActionProposalExecutor $proposalExecutor,
        private readonly AiRunStateManager $runStateManager,
        private readonly AiActionReceiptPresenter $receiptPresenter,
        private ?\App\Services\Ai\Subscription\AiEntitlementGuard $entitlementGuard = null,
        private ?\App\Services\Ai\Subscription\AiEntitlementResolver $entitlementResolver = null
    ) {
        $this->entitlementGuard ??= app(\App\Services\Ai\Subscription\AiEntitlementGuard::class);
        $this->entitlementResolver ??= app(\App\Services\Ai\Subscription\AiEntitlementResolver::class);
    }

    public function sendMessage(Request $request): JsonResponse
    {
        return $this->enqueueMessage($request, mobile: false);
    }

    public function sendMobileMessage(Request $request): JsonResponse
    {
        return $this->enqueueMessage($request, mobile: true);
    }

    private function enqueueMessage(Request $request, bool $mobile): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:'.AiMessageLimits::MAX_CHARACTERS],
            'request_id' => [$mobile ? 'required' : 'nullable', 'uuid'],
            'science_client' => $mobile ? ['prohibited'] : ['sometimes', 'boolean'],
            'science_runtime' => $mobile ? ['sometimes', 'string', 'max:40'] : ['prohibited'],
            'stream_reply' => ['sometimes', 'boolean'],
            'response_mode' => ['sometimes', Rule::enum(ResponseMode::class)],
            'thinking_effort' => ['sometimes', 'nullable', Rule::enum(ThinkingEffort::class)],
            'welcome_prompt_key' => ['sometimes', 'nullable', 'string', Rule::in(AiWelcomeGreetingService::allowedKeys())],
            'session_id' => [
                'nullable',
                'integer',
                Rule::exists('ai_chat_sessions', 'id')->where(fn ($query) => $query->where('user_id', $request->user()->id)),
            ],
        ]);

        try {
            $explicitMode = array_key_exists('response_mode', $validated) && $validated['response_mode'] !== null
                ? ResponseMode::from($validated['response_mode'])
                : null;
            $responseMode = $this->entitlementGuard->resolveRequestedMode($request->user(), $explicitMode);
            $thinkingEffort = array_key_exists('thinking_effort', $validated) && $validated['thinking_effort'] !== null
                ? ThinkingEffort::from($validated['thinking_effort'])
                : null;
            if ($thinkingEffort !== null) {
                $this->entitlementGuard->assertThinkingEffortAllowed($request->user(), $thinkingEffort);
            }

            $welcomePromptKey = ($validated['session_id'] ?? null) === null
                && ($validated['welcome_prompt_key'] ?? null) !== AiWelcomeGreetingService::DEFAULT_KEY
                ? ($validated['welcome_prompt_key'] ?? null)
                : null;

            $result = $this->orchestrator->enqueue(
                $request->user(),
                $validated['message'],
                $validated['session_id'] ?? null,
                $validated['request_id'] ?? null,
                $mobile
                    ? ClientComputationContract::supportsMobile($validated['science_runtime'] ?? null)
                    : (bool) ($validated['science_client'] ?? false),
                $responseMode,
                streamReply: (bool) ($validated['stream_reply'] ?? false),
                thinkingEffort: $thinkingEffort,
                welcomePromptKey: $welcomePromptKey
            );

            return response()->json($this->acceptedResponse($result), 202);
        } catch (\App\Services\Ai\Exceptions\AiEntitlementException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'upgrade_url' => route('ai-subscription.index'),
                'entitlement' => $this->entitlementResolver->summaryFor($request->user()),
            ], $exception->httpStatus);
        } catch (AiEcoUnavailableException $exception) {
            return response()->json(['status' => 'error', 'code' => 'eco_unavailable', 'message' => $exception->getMessage()], 422);
        } catch (AiConversationBusyException $exception) {
            return $this->busyResponse($request, $validated['session_id'] ?? null, $exception);
        } catch (AiUserCapacityException $exception) {
            return response()->json(
                ['status' => 'error', 'message' => $exception->getMessage()],
                429,
                ['Retry-After' => 5]
            );
        } catch (AiSystemCapacityException $exception) {
            return response()->json(
                ['status' => 'error', 'message' => $exception->getMessage()],
                503,
                ['Retry-After' => 10]
            );
        } catch (AiIdempotencyConflictException $exception) {
            return response()->json(['status' => 'error', 'message' => $exception->getMessage()], 409);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Pesan belum dapat diproses. Silakan coba kembali sesaat lagi.',
            ], 500);
        }
    }

    public function editMessage(Request $request, int $message): JsonResponse
    {
        $ownedMessage = $request->user()->aiChatSessions()
            ->whereHas('messages', fn ($query) => $query->whereKey($message))
            ->firstOrFail()
            ->messages()
            ->whereKey($message)
            ->where('role', 'user')
            ->where('status', 'completed')
            ->firstOrFail();
        $validated = $request->validate([
            'message' => ['required', 'string', 'max:'.AiMessageLimits::MAX_CHARACTERS],
            'request_id' => ['nullable', 'uuid'],
            'science_client' => ['sometimes', 'boolean'],
            'stream_reply' => ['sometimes', 'boolean'],
            'response_mode' => ['sometimes', Rule::enum(ResponseMode::class)],
            'thinking_effort' => ['sometimes', 'nullable', Rule::enum(ThinkingEffort::class)],
        ]);

        try {
            $explicitMode = array_key_exists('response_mode', $validated) && $validated['response_mode'] !== null
                ? ResponseMode::from($validated['response_mode'])
                : null;
            $responseMode = $this->entitlementGuard->resolveRequestedMode($request->user(), $explicitMode);
            $thinkingEffort = array_key_exists('thinking_effort', $validated) && $validated['thinking_effort'] !== null
                ? ThinkingEffort::from($validated['thinking_effort'])
                : null;
            if ($thinkingEffort !== null) {
                $this->entitlementGuard->assertThinkingEffortAllowed($request->user(), $thinkingEffort);
            }

            return response()->json($this->acceptedResponse(
                $this->orchestrator->enqueueEdit(
                    $request->user(),
                    $ownedMessage->id,
                    $validated['message'],
                    $validated['request_id'] ?? null,
                    (bool) ($validated['science_client'] ?? false),
                    $responseMode,
                    thinkingEffort: $thinkingEffort,
                    streamReply: (bool) ($validated['stream_reply'] ?? false)
                )
            ), 202);
        } catch (\App\Services\Ai\Exceptions\AiEntitlementException $exception) {
            return response()->json([
                'status' => 'error',
                'code' => $exception->errorCode,
                'message' => $exception->getMessage(),
                'upgrade_url' => route('ai-subscription.index'),
                'entitlement' => $this->entitlementResolver->summaryFor($request->user()),
            ], $exception->httpStatus);
        } catch (AiEcoUnavailableException $exception) {
            return response()->json(['status' => 'error', 'code' => 'eco_unavailable', 'message' => $exception->getMessage()], 422);
        } catch (AiConversationBusyException $exception) {
            return $this->busyResponse($request, $ownedMessage->session_id, $exception);
        } catch (AiUserCapacityException $exception) {
            return response()->json(
                ['status' => 'error', 'message' => $exception->getMessage()],
                429,
                ['Retry-After' => 5]
            );
        } catch (AiSystemCapacityException $exception) {
            return response()->json(
                ['status' => 'error', 'message' => $exception->getMessage()],
                503,
                ['Retry-After' => 10]
            );
        } catch (AiIdempotencyConflictException $exception) {
            return response()->json(['status' => 'error', 'message' => $exception->getMessage()], 409);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Pesan belum dapat diedit. Versi sebelumnya tetap aman.',
            ], 500);
        }
    }

    public function cancelRun(Request $request, int $run): JsonResponse
    {
        $chatRun = AiChatRun::query()
            ->whereKey($run)
            ->whereHas('session', fn ($query) => $query->where('user_id', $request->user()->id))
            ->firstOrFail();

        if ($chatRun->status === 'running') {
            $this->runStateManager->fail($chatRun, 'user_cancelled', false);
        }

        return response()->json([
            'status' => 'success',
            'run_status' => $chatRun->fresh()->error_code === 'user_cancelled' ? 'cancelled' : $chatRun->fresh()->status,
        ]);
    }

    public function confirmAction(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action_id' => ['required', 'string'],
            'signature' => ['required', 'string'],
        ]);

        try {
            $result = $this->proposalExecutor->execute(
                $request->user(),
                $validated['action_id'],
                $validated['signature']
            );
            $receipt = $this->receiptPresenter->present($result['proposal']->tool_name);

            return response()->json([
                'status' => 'success',
                'message' => $receipt['message'],
                'action_id' => $result['proposal']->action_id,
                'receipt' => $receipt,
            ]);
        } catch (AiActionException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (ValidationException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data proposal tidak valid.',
                'errors' => $exception->errors(),
            ], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Aksi tidak dapat diproses saat ini.',
            ], 500);
        }
    }

    public function rejectAction(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action_id' => ['required', 'string'],
        ]);

        try {
            $proposal = $this->proposalExecutor->reject(
                $request->user(),
                $validated['action_id']
            );

            return response()->json([
                'status' => 'success',
                'message' => 'Proposal aksi telah dibatalkan.',
                'action_id' => $proposal->action_id,
            ]);
        } catch (AiActionException $exception) {
            return response()->json([
                'status' => 'error',
                'message' => $exception->getMessage(),
            ], 422);
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'status' => 'error',
                'message' => 'Proposal tidak dapat dibatalkan saat ini.',
            ], 500);
        }
    }

    /** @param array<string, mixed> $result */
    private function busyResponse(Request $request, ?int $sessionId, AiConversationBusyException $exception): JsonResponse
    {
        $activeRunId = $sessionId === null ? null : AiChatRun::query()
            ->where('session_id', $sessionId)->where('status', 'running')
            ->whereHas('session', fn ($query) => $query->where('user_id', $request->user()->id))
            ->value('id');

        return response()->json([
            'status' => 'error', 'code' => 'conversation_busy',
            'message' => $exception->getMessage(), 'active_run_id' => $activeRunId,
        ], 409);
    }

    private function acceptedResponse(array $result): array
    {
        return [
            'status' => 'accepted',
            'stream_available' => (bool) $result['run']->stream_reply,
            'run_id' => $result['run']->id,
            'session_id' => $result['session']->id,
            'active_branch_id' => $result['branch']->id,
            'user_message' => [
                'id' => $result['user_message']->id,
                'content' => $result['user_message']->content,
                'branch_id' => $result['user_message']->branch_id,
            ],
        ];
    }
}
