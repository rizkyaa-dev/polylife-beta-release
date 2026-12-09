<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AuthController;
use App\Models\AiPlan;
use App\Models\AiResetTicket;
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
            ->assertJsonPath('entitlement.monthly_tokens_remaining', 60000)
            ->assertJsonMissingPath('reset_bank');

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

    public function test_mobile_settings_include_only_the_signed_in_users_reset_bank(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $ticket = [
            'window_type' => 'monthly',
            'token_cost' => 0,
            'status' => 'available',
            'claimed_at' => now(),
            'expires_at' => now()->addDays(90),
        ];
        $ownTicket = AiResetTicket::query()->create($ticket + ['user_id' => $user->id]);
        AiResetTicket::query()->create($ticket + ['user_id' => $otherUser->id]);

        $url = route('api.v1.ai.entitlement', ['include' => 'reset_bank']);
        $this->getJson($url)->assertUnauthorized();

        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;
        $this->withToken($token)->getJson($url)
            ->assertOk()
            ->assertJsonPath('entitlement.plan_code', 'free')
            ->assertJsonPath('reset_bank.enabled', true)
            ->assertJsonPath('reset_bank.checkpoints.0.window_type', 'monthly')
            ->assertJsonPath('reset_bank.available_total', 1)
            ->assertJsonPath('reset_bank.available_tickets.0.id', $ownTicket->id);
    }
}
