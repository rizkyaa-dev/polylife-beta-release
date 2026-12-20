<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Ai\AiAssistantSettingsRequest;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Exceptions\AiEntitlementException;
use App\Services\Ai\Subscription\AiEntitlementGuard;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiSubscriptionSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

    /**
     * Update only the user's preferred thinking effort with tier enforcement.
     */
    public function updateThinking(Request $request, AiEntitlementGuard $guard): JsonResponse
    {
        $validated = $request->validate([
            'thinking_effort' => ['required', Rule::enum(ThinkingEffort::class)],
        ]);

        $user = $request->user();
        $effort = ThinkingEffort::from($validated['thinking_effort']);

        try {
            $guard->assertThinkingEffortAllowed($user, $effort);
        } catch (AiEntitlementException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => [
                    'thinking_effort' => [$exception->getMessage()],
                ],
            ], 422);
        }

        UserAiAssistant::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['thinking_effort' => $effort->value]
        );

        $maxEffort = $this->maxThinkingEffortFor($user, $this->resolveEntitlement($user));

        return response()->json([
            'status' => 'ok',
            'thinking_effort' => $effort->value,
            'max_thinking_effort' => $maxEffort?->value,
        ]);
    }

    private function settings(User $user, UserAiAssistant $assistant): JsonResponse
    {
        $entitlement = $this->resolveEntitlement($user);
        $maxEffort = $this->maxThinkingEffortFor($user, $entitlement);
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

    private function resolveEntitlement(User $user): ?\App\Services\Ai\Subscription\AiEntitlement
    {
        return config('ai_subscription.enforced', true) && AiSubscriptionSchema::isReady()
            ? $this->resolver->resolve($user)
            : null;
    }

    private function maxThinkingEffortFor(User $user, ?\App\Services\Ai\Subscription\AiEntitlement $entitlement): ?ThinkingEffort
    {
        if (strtolower((string) config('services.ai_provider')) !== 'deepseek') {
            return null;
        }

        return $entitlement?->maxThinkingEffort ?? ThinkingEffort::Max;
    }
}
