<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AuthController;
use App\Models\AiPlan;
use App\Models\User;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\DTOs\LlmTokenUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class MobileAiEntitlementApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_subscription.enforced', true);
        AiPlan::ensureDefaults();
    }

    public function test_mobile_entitlement_and_sessions_endpoints_return_entitlement_and_enforce_free_quota(): void
    {
        $this->app->bind(LlmClientInterface::class, fn () => new class implements LlmClientInterface {
            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                return new LlmResponse(content: 'OK Mobile', usage: new LlmTokenUsage(40000, 20000, 60000));
            }
        });

        $user = User::factory()->create(['email_verified_at' => now()]);
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;

        $this->withToken($token)->getJson(route('api.v1.ai.entitlement'))
            ->assertOk()
            ->assertJsonPath('entitlement.plan_code', 'free')
            ->assertJsonPath('entitlement.monthly_token_limit', 60000)
            ->assertJsonPath('entitlement.monthly_tokens_remaining', 60000);

        $this->withToken($token)->getJson(route('api.v1.ai.sessions.index'))
            ->assertOk()
            ->assertJsonStructure(['sessions', 'entitlement' => ['plan_code', 'monthly_tokens_remaining']]);

        // Mobile clients omitting response_mode auto-default to Eco for Free users.
        $this->withToken($token)->postJson(route('api.v1.ai.chat'), [
            'message' => 'Mobile chat 1',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $this->withToken($token)->postJson(route('api.v1.ai.chat'), [
            'message' => 'Mobile chat 2',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(402)
            ->assertJsonPath('code', 'monthly_token_limit_exceeded');
    }
}
