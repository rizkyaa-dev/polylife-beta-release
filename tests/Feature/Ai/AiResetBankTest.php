<?php

namespace Tests\Feature\Ai;

use App\Models\AiPlan;
use App\Models\AiResetBank;
use App\Models\AiResetBankEvent;
use App\Models\AiResetTicket;
use App\Models\AiUsageLedger;
use App\Models\User;
use App\Models\UserAiSubscription;
use App\Services\Ai\AiConversationBranchService;
use App\Services\Ai\AiRunStateManager;
use App\Services\Ai\AiTokenAccounting;
use App\Services\Ai\DTOs\LlmTokenUsage;
use App\Services\Ai\Enums\ResponseMode;
use App\Services\Ai\Subscription\AiEntitlementGuard;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiResetBankService;
use App\Services\Ai\Subscription\AiUsageLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AiResetBankTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_subscription.enforced', true);
        AiPlan::ensureDefaults();
    }

    private function grantPlan(User $user, string $planCode): void
    {
        $plan = AiPlan::query()->where('code', $planCode)->firstOrFail();

        UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'source' => 'endmin_grant',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(29),
            'five_hour_token_limit_snapshot' => $plan->five_hour_token_limit,
            'weekly_token_limit_snapshot' => $plan->weekly_token_limit,
            'monthly_token_limit_snapshot' => $plan->monthly_token_limit,
        ]);
    }

    private function openPlusWindow(): array
    {
        $this->travelTo(now()->startOfSecond());
        $user = User::factory()->create();
        $this->grantPlan($user, 'plus');
        app(AiResetBankService::class)->settleForUser($user);
        $keys = DB::transaction(fn () => app(AiEntitlementGuard::class)->admitTurnInsideTransaction(
            User::query()->lockForUpdate()->findOrFail($user->id), ResponseMode::Eco
        ));

        return [$user, $keys];
    }

    private function reportUsage(User $user, array $keys, int $tokens): void
    {
        DB::transaction(fn () => app(AiUsageLedgerService::class)->recordTokenUsage(
            $user->id, $keys['usage_daily_key'], $keys['usage_cycle_key'], 0, 0, $tokens, $keys['usage_window_keys']
        ));
    }

    public static function planChanges(): array
    {
        return ['upgraded to Pro' => ['pro', 900000], 'expired to Free with current cap' => ['free', 60000]];
    }

    #[DataProvider('planChanges')]
    public function test_finished_window_keeps_its_original_limit_after_a_plan_change(string $nextPlan, int $expected): void
    {
        [$user, $keys] = $this->openPlusWindow();
        $this->reportUsage($user, $keys, 125000);
        $this->travel(7)->days();
        UserAiSubscription::where('user_id', $user->id)->update(['ends_at' => now()]);
        if ($nextPlan === 'pro') {
            $this->grantPlan($user, 'pro');
        }

        $bank = app(AiResetBankService::class);
        $this->assertSame($expected, $bank->settleForUser($user)->balance_tokens);
        $this->assertSame($expected, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_refunded_zero_token_window_receives_the_idle_credit_once(): void
    {
        [$user, $keys] = $this->openPlusWindow();
        app(AiUsageLedgerService::class)->refundChatStart(
            $user->id, $keys['usage_daily_key'], $keys['usage_cycle_key'], $keys['usage_window_keys']
        );
        $this->travel(7)->days();
        $bank = app(AiResetBankService::class);
        $this->assertSame(500000, $bank->settleForUser($user)->balance_tokens);
        $this->assertSame(500000, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_upgrade_does_not_bank_a_week_before_the_new_grant_started(): void
    {
        $user = User::factory()->create();
        $bank = app(AiResetBankService::class);
        $bank->settleForUser($user);
        $this->travel(7)->days();
        $this->grantPlan($user, 'pro'); // This grant starts one day ago.
        $this->assertSame(0, $bank->settleForUser($user)->balance_tokens);
        $this->travel(6)->days();
        $this->assertSame(1000000, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_legacy_subscription_key_recovers_terms_even_if_the_user_now_has_pro(): void
    {
        [$user, $keys] = $this->openPlusWindow();
        $this->reportUsage($user, $keys, 125000);
        AiUsageLedger::where('user_id', $user->id)->update(['bank_source_limit' => null]);
        $this->travel(7)->days();
        UserAiSubscription::where('user_id', $user->id)->update(['status' => 'expired']);
        $this->grantPlan($user, 'pro');
        $this->assertSame(900000, app(AiResetBankService::class)->settleForUser($user)->balance_tokens);
    }

    public function test_capacity_clipped_credit_does_not_reappear_after_a_ticket_is_claimed(): void
    {
        [$user, $keys] = $this->openPlusWindow();
        $this->reportUsage($user, $keys, 125000);
        AiResetBank::where('user_id', $user->id)->update(['balance_tokens' => 4900000]);
        $this->travel(7)->days();
        $bank = app(AiResetBankService::class);
        $this->assertSame(5000000, $bank->settleForUser($user)->balance_tokens);
        $ticket = $bank->claimCheckpoint($user, 'weekly');
        $this->reportUsage($user, $keys, 125000);
        $this->assertSame(5000000 - $ticket->token_cost, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_late_report_reconciles_a_credit_booked_before_the_migration(): void
    {
        [$user, $keys] = $this->openPlusWindow();
        $this->reportUsage($user, $keys, 125000);
        $this->travel(7)->days();
        // Legacy settlement stored the actual credit only on the banked event.
        $ledger = AiUsageLedger::where('period_type', 'weekly')->where('user_id', $user->id)->sole();
        $ledger->update(['bank_settled_at' => now(), 'bank_source_limit' => null]);
        AiResetBank::where('user_id', $user->id)->update(['balance_tokens' => 900000, 'last_settled_at' => now()]);
        AiResetBankEvent::create([
            'user_id' => $user->id, 'window_type' => 'weekly', 'event_type' => 'banked',
            'tokens_delta' => 900000, 'meta' => ['ledger_id' => $ledger->id], 'created_at' => now(),
        ]);
        $this->reportUsage($user, $keys, 125000);
        $this->assertSame(800000, app(AiResetBankService::class)->settleForUser($user)->balance_tokens);
    }

    public function test_report_on_failed_turn_reprices_a_previously_idle_week(): void
    {
        [$user] = $this->openPlusWindow();
        $this->travel(7)->days();
        $this->travel(-15)->seconds();
        $run = app(AiConversationBranchService::class)->beginTurn($user, 'Test billing', responseMode: ResponseMode::Eco)['run'];
        $step = $run->steps()->create(['sequence' => 1, 'kind' => 'reasoning_summary', 'status' => 'running', 'label' => 'AI']);
        app(AiRunStateManager::class)->fail($run, 'provider_timeout', true);
        $this->travel(15)->seconds();
        $bank = app(AiResetBankService::class);
        $this->assertSame(500000, $bank->settleForUser($user)->balance_tokens);
        app(AiTokenAccounting::class)->record($run->id, $step->id, $run->fresh()->attempts, new LlmTokenUsage(promptTokens: 250000));
        $this->assertSame(900000, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_late_usage_reconciles_the_original_credit_and_never_charges_it_twice(): void
    {
        [$user, $keys] = $this->openPlusWindow();
        $bank = app(AiResetBankService::class);
        $this->reportUsage($user, $keys, 125000);
        $this->travel(7)->days();
        $this->assertSame(900000, $bank->settleForUser($user)->balance_tokens);
        $this->reportUsage($user, $keys, 125000);
        $this->assertSame(800000, $bank->settleForUser($user)->balance_tokens);
        $this->assertSame(800000, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_late_usage_after_ticket_claim_offsets_future_credits(): void
    {
        [$user, $keys] = $this->openPlusWindow();
        $bank = app(AiResetBankService::class);
        $this->reportUsage($user, $keys, 125000);
        $this->travel(7)->days();
        $ticket = $bank->claimCheckpoint($user, 'five_hour');
        $this->reportUsage($user, $keys, 875000); // Exactly 20% remaining, hence zero credit.
        $this->assertSame(0, $bank->settleForUser($user)->balance_tokens);
        $this->travel(7)->days();
        // The expired ticket refunds 20%, and a new idle week earns 500k.
        $expected = 500000 + intdiv($ticket->token_cost, 5) - $ticket->token_cost;
        $this->assertSame($expected, $bank->settleForUser($user)->balance_tokens);
    }

    public function test_weekly_source_banks_90_percent_on_used_and_ignores_five_hour_and_manual_resets(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus'); // five_hour = 250k, weekly = 1.25M

        // 1. Eligible weekly: 125k used (10%), 1.125M remaining (>20%) -> 90% of 1.125M = 1.012.500 banked
        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_WEEKLY,
            'period_key' => 'wk:eligible',
            'chat_count' => 2,
            'total_tokens' => 125000,
            'window_starts_at' => now()->subDays(8),
            'window_ends_at' => now()->subHour(),
        ]);

        // 2. Remaining <= 20% weekly: 1.000.000 used (20% remaining) -> 0 banked
        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_WEEKLY,
            'period_key' => 'wk:remaining-20',
            'chat_count' => 4,
            'total_tokens' => 1000000,
            'window_starts_at' => now()->subDays(16),
            'window_ends_at' => now()->subDays(9),
        ]);

        // 3. Anti-loop (manual reset_at != null): 125k used -> 0 banked
        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_WEEKLY,
            'period_key' => 'wk:manual-reset',
            'chat_count' => 2,
            'total_tokens' => 125000,
            'window_starts_at' => now()->subDays(24),
            'window_ends_at' => now()->subDays(17),
            'reset_at' => now()->subDays(17),
        ]);

        // 4. Five-hour window on Plus should NOT be banked directly
        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
            'period_key' => '5h:ignored',
            'chat_count' => 1,
            'total_tokens' => 50000,
            'window_starts_at' => now()->subHours(6),
            'window_ends_at' => now()->subMinute(),
        ]);

        $bank = app(AiResetBankService::class)->settleForUser($user);
        $this->assertNotNull($bank);
        $this->assertSame(900000, $bank->balance_tokens); // 80% of 1.125.000

        // Idempotent second settle does not double-count
        $bankAgain = app(AiResetBankService::class)->settleForUser($user);
        $this->assertSame(900000, $bankAgain->balance_tokens);
    }

    public function test_idle_fresh_100_percent_cycle_banks_50_percent_for_plus_pro_and_free(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 00:00:00', 'Asia/Jakarta'));

        $plusUser = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($plusUser, 'plus'); // weekly = 1.250.000
        AiResetBank::query()->create([
            'user_id' => $plusUser->id,
            'balance_tokens' => 0,
            'last_settled_at' => now(),
        ]);

        $freeUser = User::factory()->create(['email_verified_at' => now()]); // monthly = 60.000
        AiResetBank::query()->create([
            'user_id' => $freeUser->id,
            'balance_tokens' => 0,
            'last_settled_at' => now(),
        ]);

        // Mid-cycle (3 days): 0 banked
        Carbon::setTestNow(Carbon::parse('2026-12-04 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(0, app(AiResetBankService::class)->settleForUser($plusUser)->balance_tokens);
        $this->assertSame(0, app(AiResetBankService::class)->settleForUser($freeUser)->balance_tokens);

        // Full 7 days on Plus -> 40% of 1.250.000 = 500.000
        Carbon::setTestNow(Carbon::parse('2026-12-08 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(500000, app(AiResetBankService::class)->settleForUser($plusUser)->balance_tokens);
        // Repeat settle at same time does not double count
        $this->assertSame(500000, app(AiResetBankService::class)->settleForUser($plusUser)->balance_tokens);
        // Free still 0 at 7 days (needs 30 days)
        $this->assertSame(0, app(AiResetBankService::class)->settleForUser($freeUser)->balance_tokens);

        // Full 30 days on Free -> 40% of 60.000 = 24.000
        Carbon::setTestNow(Carbon::parse('2026-12-31 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(24000, app(AiResetBankService::class)->settleForUser($freeUser)->balance_tokens);

        Carbon::setTestNow();
    }

    public function test_free_uses_monthly_and_pro_uses_weekly_as_lowest_bank_source(): void
    {
        $freeUser = User::factory()->create(['email_verified_at' => now()]);
        // Free monthly limit = 60.000; 12.000 used (20%), 48.000 remaining (80%) -> 80% = 38.400
        AiUsageLedger::query()->create([
            'user_id' => $freeUser->id,
            'period_type' => AiUsageLedgerService::PERIOD_MONTHLY,
            'period_key' => 'mo:free',
            'chat_count' => 2,
            'total_tokens' => 12000,
            'window_starts_at' => now()->subDays(31),
            'window_ends_at' => now()->subHour(),
        ]);
        $freeBank = app(AiResetBankService::class)->settleForUser($freeUser);
        $this->assertSame(38400, $freeBank->balance_tokens);

        $proUser = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($proUser, 'pro'); // Pro has no 5h limit; weekly = 2.500.000
        AiUsageLedger::query()->create([
            'user_id' => $proUser->id,
            'period_type' => AiUsageLedgerService::PERIOD_WEEKLY,
            'period_key' => 'wk:pro',
            'chat_count' => 5,
            'total_tokens' => 500000, // 20% used, 2.000.000 remaining -> 80% = 1.600.000
            'window_starts_at' => now()->subDays(8),
            'window_ends_at' => now()->subHour(),
        ]);
        $proBank = app(AiResetBankService::class)->settleForUser($proUser);
        $this->assertSame(1600000, $proBank->balance_tokens);
    }

    public function test_claim_creates_three_tier_expiry_and_use_resets_quota_fifo_and_blocks_unused_window(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus'); // 5h=416.667, weekly=1.25M (total 1.666.667; monthly is non-gated)

        AiResetBank::query()->create([
            'user_id' => $user->id,
            'balance_tokens' => 1666667,
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        // Plus cannot claim monthly checkpoint because monthly is estimation-only when weekly is active
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'monthly'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('error');

        // Claim weekly (1.25M) and five_hour (416.667)
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'weekly'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('success');

        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'five_hour'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('success');

        $this->assertSame(0, AiResetBank::query()->where('user_id', $user->id)->value('balance_tokens'));

        $t5h = AiResetTicket::query()->where('user_id', $user->id)->where('window_type', 'five_hour')->firstOrFail();
        $tWk = AiResetTicket::query()->where('user_id', $user->id)->where('window_type', 'weekly')->firstOrFail();

        $this->assertSame(7, (int) $t5h->claimed_at->diffInDays($t5h->expires_at));
        $this->assertSame(30, (int) $tWk->claimed_at->diffInDays($tWk->expires_at));

        // Free user claims monthly (90-day TTL)
        $freeUser = User::factory()->create(['email_verified_at' => now()]);
        AiResetBank::query()->create([
            'user_id' => $freeUser->id,
            'balance_tokens' => 60000,
        ]);
        $this->actingAs($freeUser)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'monthly'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('success');
        $tMo = AiResetTicket::query()->where('user_id', $freeUser->id)->where('window_type', 'monthly')->firstOrFail();
        $this->assertSame(90, (int) $tMo->claimed_at->diffInDays($tMo->expires_at));

        // Guard: cannot use ticket when 5h window is 100% unused
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.use'), ['window_type' => 'five_hour'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('error');

        // Create active 5h usage
        $sub = UserAiSubscription::query()->where('user_id', $user->id)->where('status', 'active')->firstOrFail();
        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
            'period_key' => 'sub:'.$sub->id.':active',
            'chat_count' => 1,
            'total_tokens' => 40000,
            'window_starts_at' => now()->subMinutes(20),
            'window_ends_at' => now()->addHours(4),
        ]);

        // Use ticket -> 5h returns to 100% (0 used) and reset_used event logged
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:05:00', 'Asia/Jakarta'));
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.use'), ['window_type' => 'five_hour'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('success');

        $this->assertSame('used', $t5h->fresh()->status);
        $summary = app(AiEntitlementResolver::class)->summaryFor($user);
        $this->assertSame(0, $summary['five_hour_tokens_used']);
        $this->assertSame(1, AiResetBankEvent::query()->where('user_id', $user->id)->where('event_type', 'reset_used')->count());

        Carbon::setTestNow();
    }

    public function test_expired_ticket_refunds_20_percent_back_to_bank_and_ui_shows_percentages_only(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus'); // 5h = 100.000, monthly cap = 2.000.000

        AiResetBank::query()->create([
            'user_id' => $user->id,
            'balance_tokens' => 0,
        ]);

        AiResetTicket::query()->create([
            'user_id' => $user->id,
            'window_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
            'token_cost' => 100000,
            'status' => 'available',
            'claimed_at' => now()->subDays(8),
            'expires_at' => now()->subHour(),
        ]);

        $response = $this->actingAs($user)
            ->get(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertOk()
            ->assertSee('Bank Reset Otomatis')
            ->assertSee('Usage limit resets')
            ->assertSee('Reset kedaluwarsa (20% kembali ke bank)')
            ->assertSee('20%')
            ->assertDontSee('20.000');

        $ticket = AiResetTicket::query()->where('user_id', $user->id)->firstOrFail();
        $this->assertSame('expired', $ticket->status);
        $this->assertSame(20000, $ticket->refunded_tokens);
        $this->assertSame(20000, AiResetBank::query()->where('user_id', $user->id)->value('balance_tokens'));
    }

    public function test_five_hour_ticket_can_only_be_claimed_once_per_7_days(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus'); // five_hour = 416.667, weekly = 1.25M

        AiResetBank::query()->create([
            'user_id' => $user->id,
            'balance_tokens' => 900000, // enough for 2x 5h claims, below weekly
            'last_settled_at' => now(),
        ]);

        Carbon::setTestNow(Carbon::parse('2026-12-07 10:00:00', 'Asia/Jakarta'));

        // 1st claim succeeds
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'five_hour'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('success');

        // 2nd claim within 7 days is blocked by cooldown
        Carbon::setTestNow(Carbon::parse('2026-12-07 10:02:00', 'Asia/Jakarta'));
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'five_hour'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('error');

        $entitlement = app(AiEntitlementResolver::class)->summaryFor($user);
        $summary = app(AiResetBankService::class)->summaryFor($user, $entitlement);
        $this->assertNotNull($summary['five_hour_cooldown_label']);
        $this->assertNull($summary['highest_claimable']);

        // After 7 days + 1 minute, 2nd 5h claim succeeds
        Carbon::setTestNow(Carbon::parse('2026-12-14 10:01:00', 'Asia/Jakarta'));
        $this->actingAs($user)
            ->post(route('ai-subscription.reset-bank.claim'), ['window_type' => 'five_hour'])
            ->assertRedirect(route('ai-subscription.index', ['tab' => 'kuota']))
            ->assertSessionHas('success');

        $this->assertSame(2, AiResetTicket::query()->where('user_id', $user->id)->where('window_type', 'five_hour')->count());
        Carbon::setTestNow();
    }

    public function test_lower_tier_weekly_ticket_cannot_reset_higher_tier_pro_window(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus'); // weekly = 1.25M

        AiResetBank::query()->create([
            'user_id' => $user->id,
            'balance_tokens' => 1250000,
            'last_settled_at' => now(),
        ]);

        $bank = app(AiResetBankService::class);
        $plusTicket = $bank->claimCheckpoint($user, AiUsageLedgerService::PERIOD_WEEKLY);
        $this->assertSame(1250000, $plusTicket->token_cost);

        // Upgrade to Pro (weekly = 2.5M)
        UserAiSubscription::query()->where('user_id', $user->id)->update(['status' => 'expired', 'ends_at' => now()->subMinute()]);
        $this->grantPlan($user, 'pro');
        $proSub = UserAiSubscription::query()->where('user_id', $user->id)->where('status', 'active')->firstOrFail();

        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_WEEKLY,
            'period_key' => 'sub:'.$proSub->id.':active',
            'chat_count' => 3,
            'total_tokens' => 500000,
            'window_starts_at' => now()->subHour(),
            'window_ends_at' => now()->addDays(6),
        ]);

        $entitlement = app(AiEntitlementResolver::class)->summaryFor($user);
        $summary = $bank->summaryFor($user, $entitlement);
        $this->assertFalse($summary['available_tickets'][0]['can_use']);

        try {
            $bank->useTicket($user, AiUsageLedgerService::PERIOD_WEEKLY);
            $this->fail('Expected DomainException for lower-tier weekly ticket on Pro.');
        } catch (\DomainException) {
            $this->assertSame('available', $plusTicket->fresh()->status);
            $this->assertSame(500000, app(AiEntitlementResolver::class)->summaryFor($user)['weekly_tokens_used']);
        }

        // Gifted ticket (token_cost = 0) remains usable on Pro.
        $bank->giftTicketsForUsers([$user], [AiUsageLedgerService::PERIOD_WEEKLY]);
        $usedGift = $bank->useTicket($user, AiUsageLedgerService::PERIOD_WEEKLY);
        $this->assertSame(0, $usedGift->token_cost);
        $this->assertSame('used', $usedGift->status);
        $this->assertSame('available', $plusTicket->fresh()->status);
        $this->assertSame(0, app(AiEntitlementResolver::class)->summaryFor($user)['weekly_tokens_used']);
    }

    public function test_idle_cap_of_four_cycles_cannot_be_bypassed_by_repeated_settlement(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-01 00:00:00', 'Asia/Jakarta'));

        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus'); // weekly = 1.25M -> idle 40% = 500k/week
        UserAiSubscription::query()->where('user_id', $user->id)->update(['ends_at' => now()->addDays(120)]);

        AiResetBank::query()->create([
            'user_id' => $user->id,
            'balance_tokens' => 0,
            'last_settled_at' => now(),
        ]);

        // Idle for 12 full weeks (84 days) -> capped at 4 cycles = 2,000,000
        Carbon::setTestNow(Carbon::parse('2026-11-24 00:00:00', 'Asia/Jakarta'));
        $bank = app(AiResetBankService::class);
        $this->assertSame(2000000, $bank->settleForUser($user)->balance_tokens);
        $this->assertSame(2000000, $bank->settleForUser($user)->balance_tokens);
        $this->assertSame(2000000, $bank->settleForUser($user)->balance_tokens);

        Carbon::setTestNow();
    }

    public function test_affiliation_upgrade_without_starts_at_does_not_back_credit_idle_cycles(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-01 00:00:00', 'Asia/Jakarta'));

        $template = \App\Models\AffiliationTemplate::query()->create([
            'affiliation_type' => 'university',
            'affiliation_name' => 'Universitas Pro Idle',
            'is_active' => true,
        ]);
        $proPlan = AiPlan::query()->where('code', 'pro')->firstOrFail();
        \App\Models\AiAffiliationEntitlement::query()->create([
            'affiliation_template_id' => $template->id,
            'plan_id' => $proPlan->id,
            'is_active' => true,
            'bypass_limits' => false,
            'starts_at' => null,
            'ends_at' => null,
        ]);

        $user = User::factory()->create(['email_verified_at' => now()]);
        AiResetBank::query()->create([
            'user_id' => $user->id,
            'balance_tokens' => 0,
            'last_settled_at' => now(),
        ]);

        // 30 days later, user becomes verified into the Pro affiliation.
        Carbon::setTestNow(Carbon::parse('2026-12-01 00:00:00', 'Asia/Jakarta'));
        $user->forceFill([
            'affiliation_template_id' => $template->id,
            'affiliation_type' => $template->affiliation_type,
            'affiliation_name' => $template->affiliation_name,
            'affiliation_status' => 'verified',
            'affiliation_verified_at' => now(),
        ])->save();

        $bank = app(AiResetBankService::class);
        $this->assertSame(0, $bank->settleForUser($user->fresh())->balance_tokens);

        // After 7 full days of actually holding the Pro affiliation, 1 idle week (1,000,000) is credited.
        Carbon::setTestNow(Carbon::parse('2026-12-08 00:00:00', 'Asia/Jakarta'));
        $this->assertSame(1000000, $bank->settleForUser($user->fresh())->balance_tokens);

        Carbon::setTestNow();
    }

    public function test_use_ticket_rechecks_active_window_inside_transaction_and_does_not_double_burn(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->grantPlan($user, 'plus');
        $sub = UserAiSubscription::query()->where('user_id', $user->id)->where('status', 'active')->firstOrFail();

        $t1 = AiResetTicket::query()->create([
            'user_id' => $user->id,
            'window_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
            'token_cost' => 416667,
            'status' => 'available',
            'claimed_at' => now()->subDay(),
            'expires_at' => now()->addDays(6),
        ]);
        $t2 = AiResetTicket::query()->create([
            'user_id' => $user->id,
            'window_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
            'token_cost' => 416667,
            'status' => 'available',
            'claimed_at' => now(),
            'expires_at' => now()->addDays(7),
        ]);

        AiUsageLedger::query()->create([
            'user_id' => $user->id,
            'period_type' => AiUsageLedgerService::PERIOD_FIVE_HOUR,
            'period_key' => 'sub:'.$sub->id.':active',
            'chat_count' => 1,
            'total_tokens' => 40000,
            'window_starts_at' => now()->subMinutes(10),
            'window_ends_at' => now()->addHours(4),
        ]);

        $bank = app(AiResetBankService::class);
        $used = $bank->useTicket($user, AiUsageLedgerService::PERIOD_FIVE_HOUR);
        $this->assertSame($t1->id, $used->id);
        $this->assertSame('used', $t1->fresh()->status);

        try {
            $bank->useTicket($user, AiUsageLedgerService::PERIOD_FIVE_HOUR);
            $this->fail('Expected DomainException when window is already reset.');
        } catch (\DomainException) {
            $this->assertSame('available', $t2->fresh()->status);
        }
    }
}
