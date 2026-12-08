<?php

namespace Tests\Feature\Ai;

use App\Models\AffiliationTemplate;
use App\Models\AiAffiliationEntitlement;
use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\AiResetBank;
use App\Models\AiResetBankEvent;
use App\Models\AiResetTicket;
use App\Models\AiUsageLedger;
use App\Models\EndminAuditLog;
use App\Models\User;
use App\Models\UserAiSubscription;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Subscription\AiEntitlementGuard;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiUsageLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class EndminAiSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        AiPlan::ensureDefaults();
    }

    public function test_non_super_admins_cannot_access_endmin_ai_subscriptions(): void
    {
        $regularUser = User::factory()->create(['email_verified_at' => now()]);
        $regularAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_ADMIN,
            'role' => 'admin',
        ]);

        $this->actingAs($regularUser)
            ->get(route('endmin.ai-subscriptions.index'))
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');
        $this->actingAs($regularAdmin)
            ->get(route('endmin.ai-subscriptions.index'))
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');

        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();
        $this->actingAs($regularAdmin)
            ->patch(route('endmin.ai-subscriptions.plans.update', $plus), [
                'name' => 'Hacked',
                'price_idr' => 1,
                'duration_days' => 30,
                'allowed_modes' => ['eco'],
                'max_thinking_effort' => 'low',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');

        $this->assertSame(29000, $plus->fresh()->price_idr);
    }

    public function test_super_admin_can_manage_plans_roles_affiliations_and_manual_grants_with_audit_logs(): void
    {
        $superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
            'role' => 'super_admin',
        ]);
        $targetUser = User::factory()->create(['email_verified_at' => now()]);
        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();

        $this->actingAs($superAdmin)->get(route('endmin.ai-subscriptions.index'))->assertOk();

        // Update Plus plan price & window limits (accepts Indonesian dot-separated thousands strings & comma weights)
        $this->actingAs($superAdmin)->patch(route('endmin.ai-subscriptions.plans.update', $plus), [
            'name' => 'Plus Mahasiswa',
            'price_idr' => '25.000',
            'duration_days' => 30,
            'five_hour_token_limit' => '300.000',
            'weekly_token_limit' => '1.500.000',
            'monthly_token_limit' => '6.000.000',
            'input_token_weight' => '0,4',
            'output_token_weight' => '2,5',
            'allowed_modes' => ['eco', 'default'],
            'max_thinking_effort' => 'high',
            'is_active' => 1,
            'is_public' => 1,
        ])->assertRedirect();

        $freshPlus = $plus->fresh();
        $this->assertSame(25000, $freshPlus->price_idr);
        $this->assertSame(300000, $freshPlus->five_hour_token_limit);
        $this->assertSame(1500000, $freshPlus->weekly_token_limit);
        $this->assertSame(6000000, $freshPlus->monthly_token_limit);
        $this->assertSame(0.4, (float) $freshPlus->input_token_weight);
        $this->assertSame(2.5, (float) $freshPlus->output_token_weight);

        // Grant manual subscription
        $this->actingAs($superAdmin)->post(route('endmin.ai-subscriptions.grants.store'), [
            'user_identifier' => $targetUser->email,
            'plan_id' => $plus->id,
            'duration_days' => 14,
            'notes' => 'Beasiswa AI',
        ])->assertRedirect();

        $sub = UserAiSubscription::query()->where('user_id', $targetUser->id)->where('status', 'active')->firstOrFail();
        $this->assertSame('endmin_grant', $sub->source);
        $this->assertNotNull($sub->payment_transaction_id);
        $giftTx = AiPaymentTransaction::query()->findOrFail($sub->payment_transaction_id);
        $this->assertSame('endmin_gift', $giftTx->provider);
        $this->assertSame(0, $giftTx->amount_idr);
        $this->assertSame('paid', $giftTx->status);
        $this->assertSame('gift', $giftTx->payment_type);
        $this->assertSame('plus', app(AiEntitlementResolver::class)->resolve($targetUser)->planCode);

        $this->actingAs($targetUser)
            ->get(route('ai-subscription.index', ['tab' => 'riwayat']))
            ->assertOk()
            ->assertSee($giftTx->order_id)
            ->assertSee('Rp 0')
            ->assertSee('GIFT')
            ->assertSee('Gift Admin');

        // Affiliation rule
        $template = AffiliationTemplate::query()->create([
            'affiliation_type' => 'kampus',
            'affiliation_name' => 'Politeknik Negeri Jakarta',
            'is_active' => true,
        ]);
        $this->actingAs($superAdmin)->post(route('endmin.ai-subscriptions.affiliations.store'), [
            'affiliation_template_id' => $template->id,
            'plan_id' => $plus->id,
            'is_active' => 1,
        ])->assertRedirect();

        $this->assertSame(1, AiAffiliationEntitlement::query()->where('affiliation_template_id', $template->id)->count());

        // Role override update & affiliation deletion
        $this->actingAs($superAdmin)->put(route('endmin.ai-subscriptions.roles.update', 'admin'), [
            'plan_id' => $plus->id,
            'is_active' => 1,
            'bypass_limits' => 0,
            'notes' => 'Admin Plus',
        ])->assertRedirect();

        $affRule = AiAffiliationEntitlement::query()->where('affiliation_template_id', $template->id)->firstOrFail();
        $this->actingAs($superAdmin)->delete(route('endmin.ai-subscriptions.affiliations.destroy', $affRule))->assertRedirect();
        $this->assertSame(0, AiAffiliationEntitlement::query()->where('affiliation_template_id', $template->id)->count());

        // Revoke manual subscription
        $this->actingAs($superAdmin)->patch(route('endmin.ai-subscriptions.grants.revoke', $sub))->assertRedirect();
        $this->assertSame('cancelled', $sub->fresh()->status);

        $this->assertGreaterThanOrEqual(6, EndminAuditLog::query()->where('module', 'ai_subscription')->count());
    }

    public function test_super_admin_can_reset_single_user_quota_and_reuse_window_immediately(): void
    {
        config()->set('ai_subscription.enforced', true);

        $superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
            'role' => 'super_admin',
        ]);
        $targetUser = User::factory()->create(['email_verified_at' => now()]);
        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();

        UserAiSubscription::query()->create([
            'user_id' => $targetUser->id,
            'plan_id' => $plus->id,
            'status' => 'active',
            'source' => 'endmin_grant',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
            'five_hour_token_limit_snapshot' => $plus->five_hour_token_limit,
            'weekly_token_limit_snapshot' => $plus->weekly_token_limit,
            'monthly_token_limit_snapshot' => $plus->monthly_token_limit,
        ]);

        $guard = app(AiEntitlementGuard::class);
        $ledgerService = app(AiUsageLedgerService::class);
        $resolver = app(AiEntitlementResolver::class);

        $admitted = DB::transaction(fn () => $guard->admitTurnInsideTransaction($targetUser, ResponseMode::Eco));
        $ledgerService->recordTokenUsage(
            $targetUser->id,
            $admitted['usage_daily_key'],
            $admitted['usage_cycle_key'],
            100000,
            200000,
            300000,
            $admitted['usage_window_keys']
        );

        $beforeSnap = $resolver->summaryFor($targetUser);
        $this->assertGreaterThan(0, $beforeSnap['five_hour_tokens_used']);
        $this->assertGreaterThan(0, $beforeSnap['weekly_tokens_used']);
        $this->assertGreaterThan(0, $beforeSnap['monthly_tokens_used']);

        // Reset only five_hour window first
        $this->actingAs($superAdmin)
            ->post(route('endmin.ai-subscriptions.users.reset-quota', $targetUser), ['window' => 'five_hour'])
            ->assertRedirect();

        $midSnap = $resolver->summaryFor($targetUser);
        $this->assertSame(0, $midSnap['five_hour_tokens_used']);
        $this->assertGreaterThan(0, $midSnap['weekly_tokens_used']);
        $this->assertGreaterThan(0, $midSnap['monthly_tokens_used']);

        // Reset all windows -> 100% left, historical rows preserved
        $this->actingAs($superAdmin)
            ->post(route('endmin.ai-subscriptions.users.reset-quota', $targetUser), ['window' => 'all'])
            ->assertRedirect();

        $afterSnap = $resolver->summaryFor($targetUser);
        $this->assertSame(0, $afterSnap['five_hour_tokens_used']);
        $this->assertSame(0, $afterSnap['weekly_tokens_used']);
        $this->assertSame(0, $afterSnap['monthly_tokens_used']);
        $this->assertSame(3, AiUsageLedger::query()->where('user_id', $targetUser->id)->whereIn('period_type', ['five_hour', 'weekly', 'monthly'])->count());

        // Same-second new chat must succeed without unique key collision
        $reAdmitted = DB::transaction(fn () => $guard->admitTurnInsideTransaction($targetUser, ResponseMode::Eco));
        $this->assertNotEmpty($reAdmitted['usage_window_keys']);
    }

    public function test_super_admin_can_filter_paginate_and_bulk_reset_or_gift_users(): void
    {
        $superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
            'role' => 'super_admin',
        ]);
        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();

        $unsubscribedUsers = User::factory()->count(18)->create(['email_verified_at' => now()]);
        $subscribedUser = User::factory()->create(['email_verified_at' => now()]);

        UserAiSubscription::query()->create([
            'user_id' => $subscribedUser->id,
            'plan_id' => $plus->id,
            'status' => 'active',
            'source' => 'endmin_grant',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(15),
        ]);

        foreach ([$unsubscribedUsers[0], $unsubscribedUsers[1], $subscribedUser] as $idx => $u) {
            AiUsageLedger::query()->create([
                'user_id' => $u->id,
                'period_type' => AiUsageLedgerService::PERIOD_MONTHLY,
                'period_key' => 'free:2026120600000'.$idx,
                'chat_count' => 1,
                'prompt_tokens' => 1000,
                'completion_tokens' => 1000,
                'total_tokens' => 2500,
                'window_starts_at' => now()->subHour(),
                'window_ends_at' => now()->addDays(29),
            ]);
        }

        // Filter unsubscribed + pagination page 2
        $this->actingAs($superAdmin)
            ->get(route('endmin.ai-subscriptions.index', [
                'tab' => 'grants',
                'sub_status' => 'unsubscribed',
                'per_page' => 15,
                'users_page' => 2,
            ]))
            ->assertOk()
            ->assertSee('Menampilkan 16');

        // Bulk reset selected
        $this->actingAs($superAdmin)
            ->post(route('endmin.ai-subscriptions.users.bulk-reset-quota'), [
                'target_scope' => 'selected',
                'user_ids' => [$unsubscribedUsers[0]->id, $unsubscribedUsers[1]->id],
                'window' => 'all',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(
            0,
            AiUsageLedger::query()
                ->whereIn('user_id', [$unsubscribedUsers[0]->id, $unsubscribedUsers[1]->id])
                ->where('window_ends_at', '>', now())
                ->count()
        );
        // Unselected user still has active window
        $this->assertSame(
            1,
            AiUsageLedger::query()
                ->where('user_id', $subscribedUser->id)
                ->where('window_ends_at', '>', now())
                ->count()
        );

        // Bulk reset filtered (usage_state = has_active) resets remaining active user
        $this->actingAs($superAdmin)
            ->post(route('endmin.ai-subscriptions.users.bulk-reset-quota'), [
                'target_scope' => 'filtered',
                'usage_state' => 'has_active',
                'window' => 'monthly',
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(
            0,
            AiUsageLedger::query()
                ->where('user_id', $subscribedUser->id)
                ->where('window_ends_at', '>', now())
                ->count()
        );

        // Bulk gift to all filtered users with only_unsubscribed=1 (skips already subscribed user + superAdmin if needed, grants unsubscribed)
        $this->actingAs($superAdmin)
            ->post(route('endmin.ai-subscriptions.users.bulk-gift'), [
                'target_scope' => 'filtered',
                'role' => 'user',
                'plan_id' => $plus->id,
                'duration_days' => 14,
                'only_unsubscribed' => 1,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        foreach ($unsubscribedUsers as $u) {
            $this->assertSame('plus', app(AiEntitlementResolver::class)->resolve($u)->planCode);
            $giftedSub = UserAiSubscription::query()->where('user_id', $u->id)->where('status', 'active')->firstOrFail();
            $this->assertNotNull($giftedSub->payment_transaction_id);
            $bulkGiftTx = AiPaymentTransaction::query()->findOrFail($giftedSub->payment_transaction_id);
            $this->assertSame('endmin_gift', $bulkGiftTx->provider);
            $this->assertSame(0, $bulkGiftTx->amount_idr);
            $this->assertSame('paid', $bulkGiftTx->status);
        }
        // Existing subscriber kept their original 15-day subscription and received no duplicate gift transaction
        $this->assertSame(
            1,
            UserAiSubscription::query()->where('user_id', $subscribedUser->id)->where('status', 'active')->count()
        );
        $this->assertSame(
            0,
            AiPaymentTransaction::query()->where('user_id', $subscribedUser->id)->where('provider', 'endmin_gift')->count()
        );
    }

    public function test_non_super_admins_cannot_use_reset_or_bulk_routes(): void
    {
        $admin = User::factory()->create([
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_ADMIN,
            'role' => 'admin',
        ]);
        $target = User::factory()->create(['email_verified_at' => now()]);
        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('endmin.ai-subscriptions.users.reset-quota', $target), ['window' => 'all'])
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');

        $this->actingAs($admin)
            ->post(route('endmin.ai-subscriptions.users.bulk-reset-quota'), [
                'target_scope' => 'selected',
                'user_ids' => [$target->id],
                'window' => 'all',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');

        $this->actingAs($admin)
            ->post(route('endmin.ai-subscriptions.users.bulk-gift'), [
                'target_scope' => 'selected',
                'user_ids' => [$target->id],
                'plan_id' => $plus->id,
                'duration_days' => 7,
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');

        $this->actingAs($admin)
            ->post(route('endmin.ai-subscriptions.users.bulk-gift-reset'), [
                'target_scope' => 'selected',
                'user_ids' => [$target->id],
                'window' => 'both',
            ])
            ->assertRedirect()
            ->assertSessionHas('error', 'Akses ditolak');
    }

    public function test_super_admin_can_bulk_gift_reset_tickets_and_user_uses_them_manually(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 10, 0, 0, 'Asia/Jakarta'));

        try {
            $superAdmin = User::factory()->create([
                'email_verified_at' => now(),
                'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
                'role' => 'super_admin',
            ]);

            $plusPlan = AiPlan::query()->where('code', 'plus')->firstOrFail();
            $proPlan = AiPlan::query()->where('code', 'pro')->firstOrFail();

            $plusUser = User::factory()->create(['email_verified_at' => now()]);
            $proUser = User::factory()->create(['email_verified_at' => now()]);
            $freeUser = User::factory()->create(['email_verified_at' => now()]);

            $plusSub = UserAiSubscription::query()->create([
                'user_id' => $plusUser->id,
                'plan_id' => $plusPlan->id,
                'status' => 'active',
                'starts_at' => now()->subDays(2),
                'ends_at' => now()->addDays(28),
                'source' => 'endmin_grant',
            ]);

            UserAiSubscription::query()->create([
                'user_id' => $proUser->id,
                'plan_id' => $proPlan->id,
                'status' => 'active',
                'starts_at' => now()->subDays(2),
                'ends_at' => now()->addDays(28),
                'source' => 'endmin_grant',
            ]);

            // Simulate active 5-hour usage on Plus user so manual ticket activation is allowed
            AiUsageLedger::query()->create([
                'user_id' => $plusUser->id,
                'period_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
                'period_key' => 'sub:'.$plusSub->id.':5h:'.now()->format('YmdHi'),
                'chat_count' => 3,
                'prompt_tokens' => 50000,
                'completion_tokens' => 25000,
                'total_tokens' => 150000,
                'window_starts_at' => now()->subHour(),
                'window_ends_at' => now()->addHours(4),
            ]);

            $this->actingAs($superAdmin)
                ->post(route('endmin.ai-subscriptions.users.bulk-gift-reset'), [
                    'target_scope' => 'selected',
                    'user_ids' => [$plusUser->id, $proUser->id, $freeUser->id],
                    'window' => 'both',
                ])
                ->assertRedirect()
                ->assertSessionHas('success');

            // Plus receives 2 tickets (five_hour + weekly), Pro receives 1 (weekly), Free receives 0
            $plusTickets = AiResetTicket::query()->where('user_id', $plusUser->id)->orderBy('window_type')->get();
            $this->assertCount(2, $plusTickets);
            $this->assertSame(
                [AiUsageLedgerService::PERIOD_FIVE_HOUR, AiUsageLedgerService::PERIOD_WEEKLY],
                $plusTickets->pluck('window_type')->all()
            );
            $this->assertTrue($plusTickets->every(fn (AiResetTicket $t): bool => (int) $t->token_cost === 0 && $t->status === 'available'));

            $proTickets = AiResetTicket::query()->where('user_id', $proUser->id)->get();
            $this->assertCount(1, $proTickets);
            $this->assertSame(AiUsageLedgerService::PERIOD_WEEKLY, $proTickets->first()->window_type);
            $this->assertSame(0, (int) $proTickets->first()->token_cost);

            $this->assertSame(0, AiResetTicket::query()->where('user_id', $freeUser->id)->count());

            $this->assertSame(3, AiResetBankEvent::query()->where('event_type', 'reset_gifted')->count());
            $this->assertDatabaseHas('endmin_audit_logs', [
                'module' => 'ai_subscription',
                'action' => 'bulk_gift_reset',
            ]);

            // User Plus sees Gift badge and manually uses the 5-hour gift ticket
            $this->actingAs($plusUser)
                ->get(route('ai-subscription.index', ['tab' => 'kuota']))
                ->assertOk()
                ->assertSee('Gift');

            Carbon::setTestNow(now()->addMinutes(2));

            $this->actingAs($plusUser)
                ->post(route('ai-subscription.reset-bank.use'), [
                    'window_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
                ])
                ->assertRedirect()
                ->assertSessionHas('success');

            // Admin gift 5-hour ticket must NOT trigger user's 7-day 5-hour claim cooldown
            AiResetBank::query()->updateOrCreate(
                ['user_id' => $plusUser->id],
                ['balance_tokens' => (int) $plusPlan->five_hour_token_limit, 'last_settled_at' => now()]
            );

            Carbon::setTestNow(now()->addMinutes(2));

            $this->actingAs($plusUser)
                ->post(route('ai-subscription.reset-bank.claim'), [
                    'window_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
                ])
                ->assertRedirect()
                ->assertSessionHas('success');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_super_admin_one_button_reset_kuota_resets_plus_weekly_and_five_hour_without_blocking_monthly_and_resets_free_monthly(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 12, 7, 14, 0, 0, 'Asia/Jakarta'));

        try {
            $superAdmin = User::factory()->create([
                'email_verified_at' => now(),
                'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
                'role' => 'super_admin',
            ]);

            $plusPlan = AiPlan::query()->where('code', 'plus')->firstOrFail();
            $plusUser = User::factory()->create(['email_verified_at' => now()]);
            $freeUser = User::factory()->create(['email_verified_at' => now()]);

            $plusSub = UserAiSubscription::query()->create([
                'user_id' => $plusUser->id,
                'plan_id' => $plusPlan->id,
                'status' => 'active',
                'starts_at' => now()->subDays(22),
                'ends_at' => now()->addDays(6),
                'source' => 'endmin_grant',
            ]);

            foreach ([
                [AiUsageLedgerService::PERIOD_FIVE_HOUR, 100000, now()->addHours(4)],
                [AiUsageLedgerService::PERIOD_WEEKLY, 400000, now()->addDays(5)],
                [AiUsageLedgerService::PERIOD_MONTHLY, (int) $plusPlan->monthly_token_limit, now()->addDays(6)],
            ] as [$periodType, $tokens, $endsAt]) {
                AiUsageLedger::query()->create([
                    'user_id' => $plusUser->id,
                    'period_type' => $periodType,
                    'period_key' => 'sub:'.$plusSub->id.':'.$periodType.':'.now()->format('YmdHi'),
                    'chat_count' => 5,
                    'prompt_tokens' => $tokens,
                    'completion_tokens' => 0,
                    'total_tokens' => $tokens,
                    'window_starts_at' => now()->subHour(),
                    'window_ends_at' => $endsAt,
                ]);
            }

            AiUsageLedger::query()->create([
                'user_id' => $freeUser->id,
                'period_type' => AiUsageLedgerService::PERIOD_MONTHLY,
                'period_key' => 'free:monthly:'.now()->format('YmdHi'),
                'chat_count' => 3,
                'prompt_tokens' => 45000,
                'completion_tokens' => 0,
                'total_tokens' => 45000,
                'window_starts_at' => now()->subDays(5),
                'window_ends_at' => now()->addDays(25),
            ]);

            $this->actingAs($superAdmin)
                ->post(route('endmin.ai-subscriptions.users.bulk-reset-quota'), [
                    'target_scope' => 'selected',
                    'user_ids' => [$plusUser->id, $freeUser->id],
                    'window' => 'auto',
                ])
                ->assertRedirect()
                ->assertSessionHas('success');

            $resolver = app(AiEntitlementResolver::class);
            $plusSummary = $resolver->summaryFor($plusUser);
            $freeSummary = $resolver->summaryFor($freeUser);

            // Plus 5-hour & weekly reset to 0, while monthly estimation remains untouched
            $this->assertSame(0, $plusSummary['five_hour_tokens_used']);
            $this->assertSame(0, $plusSummary['weekly_tokens_used']);
            $this->assertSame((int) $plusPlan->monthly_token_limit, $plusSummary['monthly_tokens_used']);

            // Free monthly resets to 0
            $this->assertSame(0, $freeSummary['monthly_tokens_used']);

            // Plus user is still admitted even though monthly estimation >= monthly_token_limit
            config()->set('ai_subscription.enforced', true);
            $admitted = DB::transaction(fn (): array => app(AiEntitlementGuard::class)->admitTurnInsideTransaction($plusUser, ResponseMode::Eco));
            $this->assertNotEmpty($admitted['usage_window_keys']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_user_directory_sorts_pro_then_plus_then_free_and_places_admin_and_super_admin_last(): void
    {
        $superAdmin = User::factory()->create([
            'name' => 'Zed Endmin',
            'email' => 'endmin-sort@example.com',
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
            'role' => 'super_admin',
        ]);
        $adminUser = User::factory()->create([
            'name' => 'Alpha Admin',
            'email' => 'admin-sort@example.com',
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_ADMIN,
            'role' => 'admin',
        ]);
        $freeUser = User::factory()->create([
            'name' => 'Free User',
            'email' => 'free-sort@example.com',
            'email_verified_at' => now(),
        ]);
        $plusUser = User::factory()->create([
            'name' => 'Plus User',
            'email' => 'plus-sort@example.com',
            'email_verified_at' => now(),
        ]);
        $proUser = User::factory()->create([
            'name' => 'Pro User',
            'email' => 'pro-sort@example.com',
            'email_verified_at' => now(),
        ]);

        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();
        $pro = AiPlan::query()->where('code', 'pro')->firstOrFail();

        UserAiSubscription::query()->create([
            'user_id' => $plusUser->id,
            'plan_id' => $plus->id,
            'status' => 'active',
            'source' => 'endmin_grant',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(10),
        ]);
        UserAiSubscription::query()->create([
            'user_id' => $proUser->id,
            'plan_id' => $pro->id,
            'status' => 'active',
            'source' => 'endmin_grant',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(10),
        ]);
        // Even if Admin has Pro, Admin must still appear after regular users
        UserAiSubscription::query()->create([
            'user_id' => $adminUser->id,
            'plan_id' => $pro->id,
            'status' => 'active',
            'source' => 'endmin_grant',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(10),
        ]);

        $response = $this->actingAs($superAdmin)
            ->get(route('endmin.ai-subscriptions.index', ['tab' => 'grants', 'per_page' => 50]))
            ->assertOk();

        $paginator = $response->viewData('usersPaginator');
        $orderedEmails = $paginator->getCollection()->pluck('email')->all();

        $this->assertSame([
            'pro-sort@example.com',
            'plus-sort@example.com',
            'free-sort@example.com',
            'admin-sort@example.com',
            'endmin-sort@example.com',
        ], $orderedEmails);
    }

    public function test_user_directory_displays_active_usage_as_percentage_instead_of_raw_tokens(): void
    {
        $superAdmin = User::factory()->create([
            'email_verified_at' => now(),
            'is_admin' => User::ADMIN_LEVEL_SUPER_ADMIN,
            'role' => 'super_admin',
        ]);
        $freeUser = User::factory()->create([
            'name' => 'Pct Free User',
            'email' => 'pct-free@example.com',
            'email_verified_at' => now(),
        ]);

        // Free plan monthly limit is 60.000; 30.000 used = 50%
        AiUsageLedger::query()->create([
            'user_id' => $freeUser->id,
            'period_type' => AiUsageLedgerService::PERIOD_MONTHLY,
            'period_key' => 'free:20261207000001',
            'chat_count' => 1,
            'prompt_tokens' => 10000,
            'completion_tokens' => 12500,
            'total_tokens' => 30000,
            'window_starts_at' => now()->subHour(),
            'window_ends_at' => now()->addDays(29),
        ]);

        $response = $this->actingAs($superAdmin)
            ->get(route('endmin.ai-subscriptions.index', ['tab' => 'grants', 'q' => 'pct-free@example.com']))
            ->assertOk();

        $response->assertSee('Bln: 50%');
        $response->assertDontSee('Bln: 30.000');
    }
}
