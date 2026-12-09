<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ai\AiAssistantSettingsRequest;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiSubscriptionSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AiAssistantSettingsController extends Controller
{
    public function __construct(private readonly AiEntitlementResolver $resolver) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();
        $assistant = UserAiAssistant::query()->firstOrNew(['user_id' => $user->id]);

        return $this->settings($user, $assistant);
    }

    public function update(AiAssistantSettingsRequest $request): JsonResponse
    {
        $user = $request->user();
        $changes = $request->validated();
        if ($changes === []) {
            return $this->show($request);
        }

        $assistant = UserAiAssistant::query()->updateOrCreate(['user_id' => $user->id], $changes);

        return $this->settings($user, $assistant->refresh());
    }

    private function settings(User $user, UserAiAssistant $assistant): JsonResponse
    {
        $entitlement = config('ai_subscription.enforced', true) && AiSubscriptionSchema::isReady()
            ? $this->resolver->resolve($user)
            : null;
        $maxEffort = strtolower((string) config('services.ai_provider')) === 'deepseek'
            ? ($entitlement?->maxThinkingEffort ?? ThinkingEffort::Max)
            : null;
        $effort = $assistant->thinking_effort ?? ThinkingEffort::High;

        return response()->json([
            'assistant_name' => $assistant->assistant_name ?? 'PolyBot',
            'personality_tone' => $assistant->personality_tone ?? 'friendly_peer',
            'custom_instructions' => $assistant->custom_instructions,
            'allowed_modes' => $entitlement?->allowedModes ?? array_column(ResponseMode::cases(), 'value'),
            'default_mode' => ($entitlement?->defaultMode() ?? ResponseMode::Default)->value,
            'max_thinking_effort' => $maxEffort?->value,
            'thinking_effort' => $maxEffort === null ? null : $effort->clampTo($maxEffort)->value,
        ]);
    }
}
