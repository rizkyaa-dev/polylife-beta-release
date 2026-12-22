<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Ai\AiRunStatusController;
use App\Http\Controllers\Controller;
use App\Models\AiChatMessage;
use App\Services\Ai\AiConversationBranchService;
use App\Services\Ai\AiProposalPresenter;
use App\Services\Ai\AiWelcomeGreetingService;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiConversationController extends Controller
{
    /**
     * Resolve the personalized welcome prompt for the signed-in user.
     */
    public function welcome(Request $request, AiWelcomeGreetingService $welcomeGreeting): JsonResponse
    {
        return response()->json([
            'welcome_prompt' => $welcomeGreeting->resolveFor($request->user()),
        ]);
    }

    public function index(Request $request, AiEntitlementResolver $resolver, AiWelcomeGreetingService $welcomeGreeting): JsonResponse
    {
        $sessions = $request->user()->aiChatSessions()
            ->latest('updated_at')
            ->latest('id')
            ->limit(15)
            ->get(['id', 'title']);

        $payload = [
            'sessions' => $sessions,
            'entitlement' => $resolver->summaryFor($request->user()),
        ];

        if (AiRunStatusController::requestIncludes($request, 'welcome_prompt')) {
            $payload['welcome_prompt'] = $welcomeGreeting->resolveFor($request->user());
        }

        return response()->json($payload);
    }

    public function show(Request $request, int $session, AiConversationBranchService $branches, AiProposalPresenter $proposalPresenter): JsonResponse
    {
        $conversation = $request->user()->aiChatSessions()->findOrFail($session);
        $includeProcess = AiRunStatusController::requestIncludes($request, 'process');
        $messages = $branches->recentActiveLineage($conversation, limit: 100)
            ->filter(fn (AiChatMessage $message) => $message->status === 'completed'
                && in_array($message->role, ['user', 'assistant'], true))
            ->values();

        if ($includeProcess) {
            $assistantMessages = $messages->where('role', 'assistant');
            if ($assistantMessages->isNotEmpty()) {
                (new EloquentCollection($assistantMessages->all()))->load([
                    'run.steps' => fn ($query) => $query->select([
                        'id',
                        'run_id',
                        'kind',
                        'status',
                        'label',
                        'public_metadata',
                        'private_payload',
                        'duration_ms',
                    ]),
                ]);
            }
        }

        $proposalsByMessage = $proposalPresenter->presentForMessages($conversation, $messages);

        return response()->json([
            'messages' => $messages->map(function (AiChatMessage $message) use ($includeProcess, $proposalsByMessage): array {
                $item = [
                    'role' => $message->role,
                    'content' => $message->content,
                ];

                if ($includeProcess && $message->role === 'assistant' && $message->run !== null && $message->run->steps->isNotEmpty()) {
                    $item['process'] = AiRunStatusController::presentProcess($message->run);
                }

                if ($message->role === 'assistant' && isset($proposalsByMessage[$message->id])) {
                    $item['proposals'] = $proposalsByMessage[$message->id];
                }

                return $item;
            })->values(),
        ]);
    }
}
