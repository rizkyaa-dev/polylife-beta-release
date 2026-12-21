<?php

namespace Tests\Feature\Ai;

use App\Http\Controllers\Api\AuthController;
use App\Models\AiPlan;
use App\Models\User;
use App\Models\UserAiAssistant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MobileAiAssistantSettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set(['ai_subscription.enforced' => true, 'services.ai_provider' => 'deepseek']);
        AiPlan::ensureDefaults();
    }

    public function test_mobile_reads_defaults_and_updates_only_the_signed_in_assistant(): void
    {
        $user = User::factory()->create();
        $other = UserAiAssistant::query()->create([
            'user_id' => User::factory()->create()->id,
            'assistant_name' => 'Asisten akun lain',
        ]);
        $show = route('api.v1.ai.assistant-settings.show');
        $update = route('api.v1.ai.assistant-settings.update');

        $this->getJson($show)->assertUnauthorized();
        $this->patchJson($update, ['assistant_name' => 'Mentor'])->assertUnauthorized();
        $this->withToken($user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken);

        $this->getJson($show)->assertOk()
            ->assertJsonPath('assistant_name', 'PolyBot')
            ->assertJsonPath('allowed_modes', ['eco'])
            ->assertJsonPath('thinking_effort', 'low')
            ->assertJsonPath('max_thinking_effort', 'low');
        $this->assertDatabaseMissing('user_ai_assistants', ['user_id' => $user->id]);

        $this->patchJson($update, [
            'user_id' => $other->user_id,
            'assistant_name' => 'Mentor',
            'personality_tone' => 'strict_coach',
            'thinking_effort' => 'off',
            'custom_instructions' => 'Jawab dengan ringkas.',
        ])->assertOk()->assertJsonPath('assistant_name', 'Mentor');
        $this->assertSame('Asisten akun lain', $other->refresh()->assistant_name);

        $this->patchJson($update, ['custom_instructions' => null])->assertOk()
            ->assertJsonPath('custom_instructions', null)
            ->assertJsonPath('personality_tone', 'strict_coach')
            ->assertJsonPath('thinking_effort', 'off');
        $this->getJson($show)->assertOk()->assertJsonPath('assistant_name', 'Mentor');
    }

    public function test_rejects_out_of_plan_thinking_without_saving_other_changes(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;

        $this->withToken($token)->patchJson(route('api.v1.ai.assistant-settings.update'), [
            'assistant_name' => 'Mentor',
            'thinking_effort' => 'max',
        ])->assertUnprocessable()->assertJsonValidationErrors('thinking_effort');
        $this->assertDatabaseMissing('user_ai_assistants', ['user_id' => $user->id]);

        config()->set(['ai_subscription.enforced' => false, 'services.ai_provider' => 'openai']);
        $this->withToken($token)->getJson(route('api.v1.ai.assistant-settings.show'))
            ->assertOk()
            ->assertJsonPath('allowed_modes', ['default', 'eco'])
            ->assertJsonPath('default_mode', 'default')
            ->assertJsonPath('thinking_effort', null)
            ->assertJsonPath('max_thinking_effort', null);
    }

    public function test_mobile_thinking_sync_updates_effort_without_duplicate_write_lock_and_enforces_tier(): void
    {
        $user = User::factory()->create();
        $other = UserAiAssistant::query()->create([
            'user_id' => User::factory()->create()->id,
            'assistant_name' => 'Asisten akun lain',
            'thinking_effort' => 'high',
        ]);
        $endpoint = route('api.v1.ai.settings.thinking.update');

        $this->patchJson($endpoint, ['thinking_effort' => 'low'])->assertUnauthorized();

        $wrongToken = $user->createToken('wrong-ability', ['other'], now()->addHour())->plainTextToken;
        $this->withToken($wrongToken)->patchJson($endpoint, ['thinking_effort' => 'low'])->assertUnauthorized();

        \Illuminate\Support\Facades\Auth::forgetGuards();
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;

        UserAiAssistant::query()->create([
            'user_id' => $user->id,
            'assistant_name' => 'Kuro',
            'personality_tone' => 'casual',
            'thinking_effort' => 'low',
            'custom_instructions' => 'Jawab ringkas.',
        ]);

        $route = app('router')->getRoutes()->getByName('api.v1.ai.settings.thinking.update');
        $this->assertNotNull($route);
        $this->assertContains('throttle:ai-thinking-sync', $route->gatherMiddleware());
        $this->assertContains('cache.headers:private;no_store', $route->gatherMiddleware());
        $this->assertNotContains('prevent-duplicate-write', $route->gatherMiddleware());

        // Rapid consecutive updates within 3 seconds must succeed without PreventDuplicateWrite locking.
        $this->withToken($token)->patchJson($endpoint, [
            'user_id' => $other->user_id,
            'thinking_effort' => 'off',
        ])->assertOk()->assertExactJson([
            'status' => 'ok',
            'thinking_effort' => 'off',
            'max_thinking_effort' => 'low',
        ]);

        $this->withToken($token)->patchJson($endpoint, [
            'thinking_effort' => 'low',
        ])->assertOk()->assertExactJson([
            'status' => 'ok',
            'thinking_effort' => 'low',
            'max_thinking_effort' => 'low',
        ]);

        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $user->id,
            'assistant_name' => 'Kuro',
            'personality_tone' => 'casual',
            'thinking_effort' => 'low',
            'custom_instructions' => 'Jawab ringkas.',
        ]);
        $this->assertSame('high', $other->refresh()->thinking_effort?->value);

        // Tier enforcement rejects thinking_effort above Free plan max ('low').
        $this->withToken($token)->patchJson($endpoint, ['thinking_effort' => 'high'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('thinking_effort');
        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $user->id,
            'thinking_effort' => 'low',
        ]);

        // Invalid enum value is rejected.
        $this->withToken($token)->patchJson($endpoint, ['thinking_effort' => 'ultra'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('thinking_effort');

        // Also creates row when missing and returns null max_thinking_effort when provider != deepseek.
        $freshUser = User::factory()->create();
        \Illuminate\Support\Facades\Auth::forgetGuards();
        $freshToken = $freshUser->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;

        config()->set(['ai_subscription.enforced' => false, 'services.ai_provider' => 'openai']);
        $this->withToken($freshToken)->patchJson($endpoint, ['thinking_effort' => 'max'])
            ->assertOk()
            ->assertExactJson([
                'status' => 'ok',
                'thinking_effort' => 'max',
                'max_thinking_effort' => null,
            ]);
        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $freshUser->id,
            'thinking_effort' => 'max',
        ]);
    }

    public function test_custom_instructions_allows_up_to_2500_characters_and_rejects_above(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('mobile-test', [AuthController::MOBILE_API_ABILITY], now()->addHour())->plainTextToken;
        $update = route('api.v1.ai.assistant-settings.update');

        $validInstructions = str_repeat('a', 2500);
        $this->withToken($token)->patchJson($update, [
            'custom_instructions' => $validInstructions,
        ])->assertOk()->assertJsonPath('custom_instructions', $validInstructions);

        $this->withToken($token)->patchJson($update, [
            'custom_instructions' => str_repeat('a', 2501),
        ])->assertUnprocessable()->assertJsonValidationErrors('custom_instructions');
    }
}
