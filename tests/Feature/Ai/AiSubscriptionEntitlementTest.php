<?php

namespace Tests\Feature\Ai;

use App\Models\AiChatRun;
use App\Models\AiPlan;
use App\Models\AiUsageLedger;
use App\Models\User;
use App\Models\UserAiAssistant;
use App\Models\UserAiSubscription;
use App\Services\Ai\AiAgentOrchestrator;
use App\Services\Ai\Contracts\LlmClientInterface;
use App\Services\Ai\DTOs\LlmRequestOptions;
use App\Services\Ai\DTOs\LlmResponse;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiSubscriptionEntitlementTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_subscription.enforced', true);
        AiPlan::ensureDefaults();
    }

    public function test_free_user_is_limited_by_monthly_tokens_and_resets_after_30_days(): void
    {
        $this->bindFakeLlm(promptTokens: 40000, completionTokens: 20000);
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Habiskan kuota bulanan Free',
            'response_mode' => 'eco',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Chat ke-2 setelah habis',
            'response_mode' => 'eco',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(402)
            ->assertJsonPath('code', 'monthly_token_limit_exceeded');

        // After 30 days window expires, user can chat again with a fresh monthly window.
        $this->travel(31)->days();

        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Chat setelah refresh 30 hari',
            'response_mode' => 'eco',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);
    }

    public function test_free_user_cannot_use_default_mode_or_high_thinking_effort(): void
    {
        $this->bindFakeLlm();
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Coba default',
            'response_mode' => 'default',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(403)
            ->assertJsonPath('code', 'mode_not_allowed');

        $this->actingAs($user)->patchJson(route('ai.settings.thinking.update'), [
            'thinking_effort' => 'max',
        ])->assertStatus(403)
            ->assertJsonPath('code', 'thinking_effort_not_allowed');

        $this->actingAs($user)->patchJson(route('ai.settings.thinking.update'), [
            'thinking_effort' => 'low',
        ])->assertOk()
            ->assertJsonPath('thinking_effort', 'low');
    }

    public function test_thinking_effort_allows_rapid_toggle_without_duplicate_write_429_and_syncs_with_chat_prompt(): void
    {
        $this->bindFakeLlm();
        $plusPlan = AiPlan::query()->where('code', 'plus')->firstOrFail();
        $user = User::factory()->create(['email_verified_at' => now(), 'account_status' => 'active']);
        UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plusPlan->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'five_hour_token_limit_snapshot' => 250000,
            'weekly_token_limit_snapshot' => 1250000,
            'monthly_token_limit_snapshot' => 5000000,
        ]);

        // Rapid toggle back to the same payload within 3s must not trigger duplicate-write 429.
        $this->actingAs($user)->patchJson(route('ai.settings.thinking.update'), ['thinking_effort' => 'high'])
            ->assertOk()->assertJsonPath('thinking_effort', 'high');
        $this->actingAs($user)->patchJson(route('ai.settings.thinking.update'), ['thinking_effort' => 'low'])
            ->assertOk()->assertJsonPath('thinking_effort', 'low');
        $this->actingAs($user)->patchJson(route('ai.settings.thinking.update'), ['thinking_effort' => 'high'])
            ->assertOk()->assertJsonPath('thinking_effort', 'high');

        // FormData + _method=PATCH (sendBeacon format) must persist cleanly.
        $this->actingAs($user)->post(route('ai.settings.thinking.update'), [
            '_method' => 'PATCH',
            'thinking_effort' => 'low',
        ])->assertOk()->assertJsonPath('thinking_effort', 'low');

        // Bundled thinking_effort on ai.chat must reject disallowed tier before creating a run.
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Tolong tolak max',
            'response_mode' => 'eco',
            'thinking_effort' => 'max',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(403)
            ->assertJsonPath('code', 'thinking_effort_not_allowed');

        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $user->id,
            'thinking_effort' => 'low',
        ]);
        $this->assertDatabaseCount('ai_chat_sessions', 0);

        // Bundled allowed thinking_effort on ai.chat must persist and be accepted.
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Kirim dengan high',
            'response_mode' => 'eco',
            'thinking_effort' => 'high',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $user->id,
            'thinking_effort' => 'high',
        ]);

        // Bundled thinking_effort on editMessage must also reject disallowed tier and persist allowed tier.
        $session = \App\Models\AiChatSession::query()->create(['user_id' => $user->id, 'title' => 'Edit test']);
        $branch = $session->branches()->create();
        $session->update(['active_branch_id' => $branch->id]);
        $userMessage = $session->messages()->create([
            'branch_id' => $branch->id,
            'role' => 'user',
            'content' => 'Pesan awal',
            'status' => 'completed',
        ]);
        $branch->update(['head_message_id' => $userMessage->id]);

        $this->actingAs($user)->patchJson(route('ai.messages.edit', ['message' => $userMessage->id]), [
            'message' => 'Edit dengan max',
            'response_mode' => 'eco',
            'thinking_effort' => 'max',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(403)
            ->assertJsonPath('code', 'thinking_effort_not_allowed');

        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $user->id,
            'thinking_effort' => 'high',
        ]);

        $this->actingAs($user)->patchJson(route('ai.messages.edit', ['message' => $userMessage->id]), [
            'message' => 'Edit dengan off',
            'response_mode' => 'eco',
            'thinking_effort' => 'off',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $this->assertDatabaseHas('user_ai_assistants', [
            'user_id' => $user->id,
            'thinking_effort' => 'off',
        ]);
    }

    public function test_idempotent_retry_does_not_double_count_and_zero_token_failure_refunds_chat(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $requestId = (string) Str::uuid();

        $this->app->bind(LlmClientInterface::class, fn () => new class implements LlmClientInterface {
            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                return new LlmResponse(
                    content: 'Jawaban sukses',
                    usage: new LlmTokenUsage(promptTokens: 200, completionTokens: 100, totalTokens: 300)
                );
            }
        });

        $first = $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Hitung 1+1',
            'response_mode' => 'eco',
            'request_id' => $requestId,
        ])->assertStatus(202);

        $retry = $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Hitung 1+1',
            'response_mode' => 'eco',
            'request_id' => $requestId,
        ])->assertStatus(202);

        $this->assertSame($first->json('run_id'), $retry->json('run_id'));

        $dailyKey = Carbon::now('Asia/Jakarta')->format('Y-m-d');
        $ledger = AiUsageLedger::query()
            ->where('user_id', $user->id)
            ->where('period_type', 'daily')
            ->where('period_key', $dailyKey)
            ->firstOrFail();

        $this->assertSame(1, $ledger->chat_count);
        $this->assertSame(300, $ledger->total_tokens);

        // Simulate a retryable failure with 0 tokens consumed -> chat_count should refund once.
        $run = AiChatRun::query()->findOrFail($first->json('run_id'));
        $run->update(['total_tokens' => 0, 'status' => 'running']);
        app(\App\Services\Ai\AiRunStateManager::class)->fail($run, 'provider_timeout', true);
        app(\App\Services\Ai\AiRunStateManager::class)->fail($run, 'provider_timeout', true);

        $this->assertSame(0, $ledger->fresh()->chat_count);
    }

    public function test_plus_five_hour_usage_also_consumes_weekly_and_monthly_and_resets_after_5_hours(): void
    {
        // With default weights (0.5x input, 2.0x output): 100k*0.5 + 100k*2.0 = 250,000 weighted tokens.
        $this->bindFakeLlm(promptTokens: 100000, completionTokens: 100000);
        $plusPlan = AiPlan::query()->where('code', 'plus')->firstOrFail();
        $user = User::factory()->create(['email_verified_at' => now()]);

        $sub = UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plusPlan->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'five_hour_token_limit_snapshot' => 250000,
            'weekly_token_limit_snapshot' => 1250000,
            'monthly_token_limit_snapshot' => 5000000,
        ]);

        // 1st run consumes 250,000 tokens -> exhausts 5-hour bucket and consumes 250,000 of weekly & monthly.
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Sesi intensif pertama',
            'response_mode' => 'default',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        // Next run within 5 hours must be blocked by 5-hour limit.
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Masih dalam 5 jam',
            'response_mode' => 'default',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(402)
            ->assertJsonPath('code', 'five_hour_token_limit_exceeded');

        $summaryBeforeReset = app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($user);
        $this->assertSame(250000, $summaryBeforeReset['five_hour_tokens_used']);
        $this->assertSame(250000, $summaryBeforeReset['weekly_tokens_used']);
        $this->assertSame(250000, $summaryBeforeReset['monthly_tokens_used']);

        // After 5 hours + 1 minute, 5-hour bucket resets while weekly & monthly keep the 250k usage.
        $this->travel(5)->hours();
        $this->travel(1)->minutes();

        $summaryAfterReset = app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($user);
        $this->assertSame(0, $summaryAfterReset['five_hour_tokens_used']);
        $this->assertSame(250000, $summaryAfterReset['weekly_tokens_used']);
        $this->assertSame(250000, $summaryAfterReset['monthly_tokens_used']);

        // User can chat again after 5-hour reset.
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Sesi setelah reset 5 jam',
            'response_mode' => 'default',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $this->assertSame('sub:'.$sub->id, explode(':', AiUsageLedger::query()->where('user_id', $user->id)->where('period_type', 'weekly')->value('period_key'))[0].':'.$sub->id);
    }

    public function test_pro_user_has_no_five_hour_limit_and_is_gated_by_weekly_and_monthly_limits(): void
    {
        $this->bindFakeLlm(promptTokens: 1500000, completionTokens: 1000000);
        $proPlan = AiPlan::query()->where('code', 'pro')->firstOrFail();
        $user = User::factory()->create(['email_verified_at' => now()]);

        UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $proPlan->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'five_hour_token_limit_snapshot' => null,
            'weekly_token_limit_snapshot' => 2500000,
            'monthly_token_limit_snapshot' => 10000000,
        ]);

        // Bursting 2.5M in a single run succeeds on Pro (no 5-hour limit).
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Burst besar Pro',
            'response_mode' => 'default',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        // Next run hits weekly_token_limit_exceeded.
        $this->actingAs($user)->postJson(route('ai.chat'), [
            'message' => 'Melebihi mingguan Pro',
            'response_mode' => 'default',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(402)
            ->assertJsonPath('code', 'weekly_token_limit_exceeded');
    }

    public function test_token_usage_applies_configurable_input_and_output_weights(): void
    {
        // 1,000 input + 500 output:
        // default weights (0.5x in, 2.0x out) = 500 + 1,000 = 1,500 weighted tokens
        // custom weights (0.25x in, 3.0x out) = 250 + 1,500 = 1,750 weighted tokens
        $this->bindFakeLlm(promptTokens: 1000, completionTokens: 500);
        $userDefault = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($userDefault)->postJson(route('ai.chat'), [
            'message' => 'Uji bobot default',
            'response_mode' => 'eco',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $defaultSummary = app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($userDefault);
        $this->assertSame(1500, $defaultSummary['monthly_tokens_used']);

        AiPlan::query()->where('code', 'free')->update([
            'input_token_weight' => 0.25,
            'output_token_weight' => 3.0,
        ]);

        $userCustom = User::factory()->create(['email_verified_at' => now()]);
        $this->actingAs($userCustom)->postJson(route('ai.chat'), [
            'message' => 'Uji bobot custom',
            'response_mode' => 'eco',
            'request_id' => (string) Str::uuid(),
        ])->assertStatus(202);

        $customSummary = app(\App\Services\Ai\Subscription\AiEntitlementResolver::class)->summaryFor($userCustom);
        $this->assertSame(1750, $customSummary['monthly_tokens_used']);
        $this->assertSame(0.25, (float) $customSummary['input_token_weight']);
        $this->assertSame(3.0, (float) $customSummary['output_token_weight']);
    }

    public function test_runtime_clamps_expired_users_saved_thinking_effort(): void
    {
        $capturedEffort = null;
        $this->app->bind(LlmClientInterface::class, function () use (&$capturedEffort) {
            return new class($capturedEffort) implements LlmClientInterface {
                public function __construct(private mixed &$capturedEffort) {}

                public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
                {
                    $this->capturedEffort = $options?->thinkingEffort;

                    return new LlmResponse(content: 'OK', usage: new LlmTokenUsage(10, 5, 15));
                }
            };
        });

        $user = User::factory()->create(['email_verified_at' => now()]);
        UserAiAssistant::query()->create([
            'user_id' => $user->id,
            'assistant_name' => 'PolyBot',
            'personality_tone' => 'friendly_peer',
            'thinking_effort' => ThinkingEffort::Max,
        ]);

        app(AiAgentOrchestrator::class)->handle($user, 'Halo', null, ResponseMode::Eco);

        $this->assertSame(ThinkingEffort::Low, $capturedEffort);
    }

    public function test_workspace_degrades_gracefully_without_crashing_when_subscription_schema_is_pending(): void
    {
        Schema::table('ai_chat_runs', function ($table): void {
            $table->dropColumn(['usage_daily_key', 'usage_cycle_key', 'usage_window_keys', 'usage_chat_refunded']);
        });
        Schema::dropIfExists('ai_usage_ledgers');
        Schema::dropIfExists('ai_affiliation_entitlements');
        Schema::dropIfExists('ai_role_entitlements');
        Schema::dropIfExists('user_ai_subscriptions');
        Schema::dropIfExists('ai_payment_transactions');
        Schema::dropIfExists('ai_plans');

        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->get(route('ai.workspace'))->assertOk();
        $this->actingAs($user)->get(route('ai-subscription.index'))->assertStatus(503);
    }

    public function test_workspace_get_request_is_side_effect_free_when_ai_plans_table_is_empty(): void
    {
        \App\Models\AiRoleEntitlement::query()->delete();
        AiPlan::query()->delete();

        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->get(route('ai.workspace'))->assertOk();
        $this->assertSame(0, AiPlan::query()->count());
    }

    private function bindFakeLlm(int $promptTokens = 50, int $completionTokens = 25): void
    {
        $this->app->bind(LlmClientInterface::class, fn () => new class($promptTokens, $completionTokens) implements LlmClientInterface {
            public function __construct(private int $prompt, private int $completion) {}

            public function chat(array $messages, array $tools = [], ?string $systemInstruction = null, ?LlmRequestOptions $options = null): LlmResponse
            {
                return new LlmResponse(
                    content: 'Respons AI simulasi.',
                    usage: new LlmTokenUsage($this->prompt, $this->completion, $this->prompt + $this->completion)
                );
            }
        });
    }
}
