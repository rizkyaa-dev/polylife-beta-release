<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiChatMessage;
use App\Services\Ai\AiConversationBranchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiConversationController extends Controller
{
    public function index(Request $request, \App\Services\Ai\Subscription\AiEntitlementResolver $resolver): JsonResponse
    {
        $sessions = $request->user()->aiChatSessions()
            ->latest('updated_at')
            ->latest('id')
            ->limit(15)
            ->get(['id', 'title']);

        return response()->json([
            'sessions' => $sessions,
            'entitlement' => $resolver->summaryFor($request->user()),
        ]);
    }

    public function show(Request $request, int $session, AiConversationBranchService $branches): JsonResponse
    {
        $conversation = $request->user()->aiChatSessions()->findOrFail($session);
        $messages = $branches->recentActiveLineage($conversation, limit: 100)
            ->filter(fn (AiChatMessage $message) => $message->status === 'completed'
                && in_array($message->role, ['user', 'assistant'], true))
            ->map(fn (AiChatMessage $message) => [
                'role' => $message->role,
                'content' => $message->content,
            ])
            ->values();

        return response()->json(['messages' => $messages]);
    }
}
