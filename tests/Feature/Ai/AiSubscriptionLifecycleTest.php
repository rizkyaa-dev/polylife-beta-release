<?php

namespace Tests\Feature\Ai;

use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\User;
use App\Services\Ai\Subscription\AiEntitlementResolver;
use App\Services\Ai\Subscription\AiSubscriptionCheckoutService;
use App\Services\Ai\Subscription\AiSubscriptionExpirationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AiSubscriptionLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private AiPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        foreach (['server_key', 'client_key', 'signature_secret_key'] as $key) {
            config()->set('services.midtrans.'.$key, bin2hex(random_bytes(16)));
        }
        config()->set('services.midtrans.is_production', false);
        Http::fake(['*' => Http::response([
            'token' => bin2hex(random_bytes(16)),
            'redirect_url' => 'https://example.invalid/checkout',
        ], 201)]);
        AiPlan::ensureDefaults();
        $this->user = User::factory()->create();
        $this->plan = AiPlan::query()->where('code', 'plus')->firstOrFail();
        $this->plan->update(['duration_days' => 30]);
    }

    public function test_settlement_grants_the_duration_at_checkout_even_after_a_plan_edit(): void
    {
        $order = $this->checkout();
        $this->plan->update(['duration_days' => 7]);
        $this->notify($order, 'settlement');
        $this->assertTrue($order->subscription->ends_at->equalTo(now()->addDays(30)));
    }

    public function test_pending_checkout_is_only_reused_when_the_duration_still_matches(): void
    {
        $order = $this->checkout();
        $this->assertTrue($order->is($this->checkout()));
        $this->plan->update(['duration_days' => 7]);
        $this->assertFalse($order->is($this->checkout()));
    }

    public function test_refunding_renewal_restores_only_the_unexpired_original_subscription(): void
    {
        $a = $this->pay();
        $this->travel(20)->days();
        $b = $this->pay();
        $this->travel(3)->days();
        $this->notify($b, 'refund');
        $this->notify($b, 'refund');
        $this->notify($b, 'settlement');

        $this->assertSame('cancelled', $b->subscription->status);
        $this->assertSame('active', $a->subscription->status);
        $this->assertTrue($a->subscription->ends_at->equalTo(now()->addDays(7)));
        $this->assertSame('plus', app(AiEntitlementResolver::class)->resolve($this->user)->planCode);
    }

    public function test_refunding_superseded_time_preserves_paid_successors_without_double_counting(): void
    {
        $a = $this->pay();
        $this->travel(20)->days();
        $b = $this->pay();
        $c = $this->pay();
        $this->travel(3)->days();
        $this->notify($a, 'refund');
        $this->notify($a, 'refund');
        $this->assertTrue($c->subscription->ends_at->equalTo(now()->addDays(60)));
        $this->assertTrue($b->subscription->ends_at->equalTo(now()->addDays(30)));
        $this->notify($c, 'refund');
        $this->assertSame('active', $b->subscription->fresh()->status);
        $this->assertSame('cancelled', $a->subscription->status);
    }

    public function test_middle_refund_preserves_original_time_and_does_not_revive_a_refunded_order(): void
    {
        $a = $this->pay();
        $this->travel(20)->days();
        $b = $this->pay();
        $c = $this->pay();
        $this->notify($b, 'refund');
        $this->assertTrue($c->subscription->ends_at->equalTo(now()->addDays(40)));
        $this->notify($c, 'refund');
        $this->assertSame('active', $a->subscription->status);
        $this->assertSame('cancelled', $b->subscription->status);
    }

    public function test_expired_time_is_neither_removed_again_nor_restored(): void
    {
        $a = $this->pay();
        $b = $this->pay();
        $this->travel(33)->days();
        $this->notify($a, 'refund');
        $this->assertTrue($b->subscription->ends_at->equalTo(now()->addDays(27)));
        $this->notify($b, 'refund');
        $this->assertSame(0, $this->user->aiSubscriptions()->where('status', 'active')->count());
    }

    public function test_a_different_plan_does_not_inherit_or_restore_superseded_time(): void
    {
        $a = $this->pay();
        $this->plan = AiPlan::query()->where('code', 'pro')->firstOrFail();
        $b = $this->pay();
        $this->notify($a, 'refund');
        $this->assertSame('active', $b->subscription->status);
        $this->assertTrue($b->subscription->ends_at->equalTo(now()->addDays($this->plan->duration_days)));
        $this->notify($b, 'refund');
        $this->assertSame(0, $this->user->aiSubscriptions()->where('status', 'active')->count());
    }

    public function test_a_new_renewal_restores_its_manual_grant_but_never_an_earlier_payment(): void
    {
        $a = $this->pay();
        $a->subscription->update(['status' => 'superseded']);
        $gift = $this->user->aiSubscriptions()->create([
            'source' => 'endmin_grant',
            'plan_id' => $this->plan->id,
            'status' => 'active',
            'starts_at' => now(),
            'ends_at' => now()->addDays(12),
        ]);
        $b = $this->pay();
        $this->notify($a, 'refund');
        $this->assertTrue($b->subscription->ends_at->equalTo(now()->addDays(42)));
        $this->notify($b, 'refund');
        $this->assertSame('active', $gift->fresh()->status);
        $this->assertTrue($gift->fresh()->ends_at->equalTo(now()->addDays(12)));
        $this->assertSame(1, $this->user->aiSubscriptions()->where('status', 'active')->count());
    }

    public function test_legacy_order_can_settle_and_be_renewed_without_reusing_an_unknown_term(): void
    {
        $legacy = $this->checkout();
        $legacy->update(['duration_days_snapshot' => null]);
        $this->assertFalse($legacy->is($this->checkout()));
        $this->notify($legacy, 'settlement');
        $renewal = $this->pay();
        $this->notify($renewal, 'refund');
        $this->assertSame('active', $legacy->subscription->status);
        $this->assertTrue($legacy->subscription->ends_at->equalTo(now()->addDays(30)));
    }

    public function test_expiration_waits_for_both_tables_then_processes_due_rows_once(): void
    {
        $paid = $this->pay();
        $pending = $this->checkout();
        $this->travel(31)->days();
        $expiration = app(AiSubscriptionExpirationService::class);
        Log::spy();
        Schema::rename('ai_payment_transactions', 'pending_transactions');
        try {
            $this->assertSame(0, $expiration->expireDue());
            $this->assertSame('active', $paid->subscription->status);
            Log::shouldHaveReceived('warning')->with('ai.subscription.schema_pending')->once();
        } finally {
            Schema::rename('pending_transactions', 'ai_payment_transactions');
        }
        $this->assertSame(2, $expiration->expireDue());
        $this->assertSame('expired', $pending->fresh()->status);
        $this->assertSame('expired', $paid->subscription->fresh()->status);
        $this->assertSame(0, $expiration->expireDue());
    }

    private function checkout(): AiPaymentTransaction
    {
        return app(AiSubscriptionCheckoutService::class)->createCheckout($this->user, $this->plan);
    }

    private function pay(): AiPaymentTransaction
    {
        $order = $this->checkout();
        $this->notify($order, 'settlement');

        return $order;
    }

    private function notify(AiPaymentTransaction $order, string $status): void
    {
        $amount = $order->amount_idr.'.00';
        $this->postJson(route('api.webhooks.midtrans'), [
            'order_id' => $order->order_id,
            'status_code' => '200',
            'gross_amount' => $amount,
            'transaction_status' => $status,
            'signature_key' => hash('sha512', $order->order_id.'200'.$amount.config('services.midtrans.signature_secret_key')),
        ])->assertOk();
    }
}
