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
}
