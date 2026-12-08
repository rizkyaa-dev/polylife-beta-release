<?php

namespace Tests\Unit\Ai;

use App\Models\AffiliationTemplate;
use App\Models\AiAffiliationEntitlement;
use App\Models\AiPlan;
use App\Models\AiRoleEntitlement;
use App\Models\User;
use App\Models\UserAiSubscription;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Enums\ThinkingEffort;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiEntitlementResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_regular_user_defaults_to_free_plan_with_eco_and_low_effort(): void
    {
        $user = User::factory()->create();
        $entitlement = app(AiEntitlementResolver::class)->resolve($user);

        $this->assertSame('free', $entitlement->planCode);
        $this->assertSame('free', $entitlement->source);
        $this->assertFalse($entitlement->isPaid);
        $this->assertFalse($entitlement->bypassLimits);
        $this->assertSame(['eco'], $entitlement->allowedModes);
        $this->assertSame(ThinkingEffort::Low, $entitlement->maxThinkingEffort);
        $this->assertNull($entitlement->fiveHourTokenLimit);
        $this->assertNull($entitlement->weeklyTokenLimit);
        $this->assertSame(60000, $entitlement->monthlyTokenLimit);
        $this->assertNull($entitlement->dailyChatLimit);
        $this->assertTrue($entitlement->allowsMode(ResponseMode::Eco));
        $this->assertFalse($entitlement->allowsMode(ResponseMode::Default));
    }

    public function test_super_admin_role_has_bypass_limits_by_default(): void
    {
        $admin = User::factory()->create([
            'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
            'role' => 'super_admin',
        ]);

        $entitlement = app(AiEntitlementResolver::class)->resolve($admin);

        $this->assertTrue($entitlement->bypassLimits);
        $this->assertSame('role_override', $entitlement->source);
        $this->assertSame(ThinkingEffort::Max, $entitlement->maxThinkingEffort);
        $this->assertTrue($entitlement->allowsMode(ResponseMode::Default));
    }

    public function test_affiliation_entitlement_applies_only_when_user_affiliation_is_verified(): void
    {
        AiPlan::ensureDefaults();
        $plusPlan = AiPlan::query()->where('code', 'plus')->firstOrFail();

        $template = AffiliationTemplate::query()->create([
            'affiliation_type' => 'kampus',
            'affiliation_name' => 'Politeknik Negeri Jakarta',
            'is_active' => true,
        ]);

        AiAffiliationEntitlement::query()->create([
            'affiliation_template_id' => $template->id,
            'plan_id' => $plusPlan->id,
            'is_active' => true,
        ]);

        $pendingUser = User::factory()->create([
            'affiliation_template_id' => $template->id,
            'affiliation_name' => $template->affiliation_name,
            'affiliation_status' => 'pending',
        ]);

        $verifiedUser = User::factory()->create([
            'affiliation_template_id' => $template->id,
            'affiliation_name' => $template->affiliation_name,
            'affiliation_status' => 'verified',
        ]);

        $resolver = app(AiEntitlementResolver::class);
        $this->assertSame('free', $resolver->resolve($pendingUser)->planCode);

        $verifiedEntitlement = $resolver->resolve($verifiedUser);
        $this->assertSame('plus', $verifiedEntitlement->planCode);
        $this->assertSame('affiliation', $verifiedEntitlement->source);
        $this->assertTrue($verifiedEntitlement->allowsMode(ResponseMode::Default));
    }

    public function test_expired_subscription_falls_back_immediately_to_free(): void
    {
        AiPlan::ensureDefaults();
        $proPlan = AiPlan::query()->where('code', 'pro')->firstOrFail();
        $user = User::factory()->create();

        UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $proPlan->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => now()->subDays(31),
            'ends_at' => now()->subMinute(),
            'token_limit_snapshot' => $proPlan->cycle_token_limit,
        ]);

        $entitlement = app(AiEntitlementResolver::class)->resolve($user);

        $this->assertSame('free', $entitlement->planCode);
        $this->assertSame(ThinkingEffort::Low, $entitlement->maxThinkingEffort);
    }

    public function test_highest_tier_wins_when_user_has_both_affiliation_and_paid_pro(): void
    {
        AiPlan::ensureDefaults();
        $plusPlan = AiPlan::query()->where('code', 'plus')->firstOrFail();
        $proPlan = AiPlan::query()->where('code', 'pro')->firstOrFail();

        $template = AffiliationTemplate::query()->create([
            'affiliation_type' => 'kampus',
            'affiliation_name' => 'Politeknik Negeri Bandung',
            'is_active' => true,
        ]);

        AiAffiliationEntitlement::query()->create([
            'affiliation_template_id' => $template->id,
            'plan_id' => $plusPlan->id,
            'is_active' => true,
        ]);

        $user = User::factory()->create([
            'affiliation_template_id' => $template->id,
            'affiliation_name' => $template->affiliation_name,
            'affiliation_status' => 'verified',
        ]);

        UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $proPlan->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => now(),
            'ends_at' => now()->addDays(30),
            'token_limit_snapshot' => $proPlan->cycle_token_limit,
        ]);

        $entitlement = app(AiEntitlementResolver::class)->resolve($user);

        $this->assertSame('pro', $entitlement->planCode);
        $this->assertSame('paid_subscription', $entitlement->source);
        $this->assertSame(ThinkingEffort::Max, $entitlement->maxThinkingEffort);
    }

    public function test_thinking_effort_clamping_helper(): void
    {
        $this->assertSame(ThinkingEffort::Low, ThinkingEffort::Max->clampTo(ThinkingEffort::Low));
        $this->assertSame(ThinkingEffort::Off, ThinkingEffort::Off->clampTo(ThinkingEffort::Low));
        $this->assertSame(ThinkingEffort::High, ThinkingEffort::High->clampTo(ThinkingEffort::Max));
    }
}
