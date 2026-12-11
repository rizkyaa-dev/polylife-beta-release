<?php

namespace Tests\Feature\Ai;

use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\User;
use App\Models\UserAiSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiSubscriptionMidtransTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('ai_subscription.enforced', true);
        config()->set('services.midtrans.is_production', false);
        config()->set('services.midtrans.server_key', 'SB-Mid-server-secret');
        config()->set('services.midtrans.signature_secret_key', null);
        config()->set('services.midtrans.client_key', 'SB-Mid-client-key');
        AiPlan::ensureDefaults();
    }

    public function test_subscription_page_renders_and_csp_is_scoped_only_to_subscription_routes(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $subResponse = $this->actingAs($user)->get(route('ai-subscription.index'));
        $subResponse->assertOk()
            ->assertSee('data-ai-mode="1"', false)
            ->assertSee('sidebar-mode-ai', false)
            ->assertSee('Langganan AI')
            ->assertSee('Plus')
            ->assertSee('Pro');

        $subCsp = (string) $subResponse->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://app.sandbox.midtrans.com', $subCsp);

        $workspaceResponse = $this->actingAs($user)->get(route('ai.workspace'));
        $workspaceResponse->assertOk();
        $workspaceCsp = (string) $workspaceResponse->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('midtrans.com', $workspaceCsp);
    }

    public function test_checkout_creates_transaction_and_webhook_activates_subscription_idempotently(): void
    {
        config()->set('services.midtrans.signature_secret_key', 'fixture-webhook-secret');
        $user = User::factory()->create(['email_verified_at' => now()]);

        Http::fake([
            'https://app.sandbox.midtrans.com/snap/v1/transactions' => Http::response([
                'token' => 'snap-tok-abc',
                'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v2/vtweb/snap-tok-abc',
            ], 201),
        ]);

        $checkout = $this->actingAs($user)->postJson(route('ai-subscription.checkout'), [
            'plan_code' => 'plus',
        ]);

        $checkout->assertStatus(201)
            ->assertJsonPath('snap_token', 'snap-tok-abc');

        $orderId = $checkout->json('order_id');
        $tx = AiPaymentTransaction::query()->where('order_id', $orderId)->firstOrFail();
        $this->assertSame('pending', $tx->status);
        $this->assertSame(29000, $tx->amount_idr);

        $grossAmount = '29000.00';
        $statusCode = '200';
        $signature = hash('sha512', $orderId.$statusCode.$grossAmount.'fixture-webhook-secret');

        $webhookPayload = [
            'order_id' => $orderId,
            'status_code' => $statusCode,
            'gross_amount' => $grossAmount,
            'transaction_status' => 'settlement',
            'payment_type' => 'qris',
            'transaction_id' => 'midtrans-tx-1',
            'signature_key' => $signature,
        ];

        $this->postJson(route('api.webhooks.midtrans'), $webhookPayload)->assertOk();
        // Duplicate webhook must be idempotent (must NOT create a second subscription or extend twice).
        $this->postJson(route('api.webhooks.midtrans'), $webhookPayload)->assertOk();

        $this->assertSame('paid', $tx->fresh()->status);
        $this->assertSame(1, UserAiSubscription::query()->where('user_id', $user->id)->where('status', 'active')->count());
    }

    public function test_webhook_rejects_invalid_signature_and_tampered_amount_and_handles_refund(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $pro = AiPlan::query()->where('code', 'pro')->firstOrFail();
        $tx = AiPaymentTransaction::query()->create([
            'order_id' => 'PLAI-TEST-REFUND',
            'user_id' => $user->id,
            'plan_id' => $pro->id,
            'amount_idr' => 69000,
            'status' => 'pending',
        ]);

        // Invalid signature -> 403
        $this->postJson(route('api.webhooks.midtrans'), [
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => '69000.00',
            'transaction_status' => 'settlement',
            'signature_key' => 'tampered',
        ])->assertStatus(403);

        // Tampered amount with matching signature -> 422
        $tamperedSig = hash('sha512', $tx->order_id.'200'.'1000.00'.'SB-Mid-server-secret');
        $this->postJson(route('api.webhooks.midtrans'), [
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => '1000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $tamperedSig,
        ])->assertStatus(422);

        // Valid settlement -> paid + active sub
        $validSig = hash('sha512', $tx->order_id.'200'.'69000.00'.'SB-Mid-server-secret');
        $this->postJson(route('api.webhooks.midtrans'), [
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => '69000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $validSig,
        ])->assertOk();

        $this->assertSame('active', UserAiSubscription::query()->where('payment_transaction_id', $tx->id)->value('status'));

        // Refund -> cancels active sub
        $this->postJson(route('api.webhooks.midtrans'), [
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => '69000.00',
            'transaction_status' => 'refund',
            'signature_key' => $validSig,
        ])->assertOk();

        $this->assertSame('refunded', $tx->fresh()->status);
        $this->assertSame('cancelled', UserAiSubscription::query()->where('payment_transaction_id', $tx->id)->value('status'));

        foreach (['settlement', 'pending', 'capture', 'expire', 'refund'] as $lateStatus) {
            $this->postJson(route('api.webhooks.midtrans'), [
                'order_id' => $tx->order_id,
                'status_code' => '200',
                'gross_amount' => '69000.00',
                'transaction_status' => $lateStatus,
                'signature_key' => $validSig,
            ])->assertOk();
            $this->assertSame('refunded', $tx->fresh()->status);
            $this->assertSame('refund', $tx->fresh()->raw_notification['transaction_status']);
            $this->assertSame('cancelled', UserAiSubscription::query()->where('payment_transaction_id', $tx->id)->sole()->status);
        }

        Http::fake(['*/status' => Http::response([
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => '69000.00',
            'transaction_status' => 'settlement',
        ])]);
        $this->actingAs($user)->postJson(route('ai-subscription.sync', ['orderId' => $tx->order_id]))
            ->assertOk()->assertJsonPath('transaction_status', 'refunded')->assertJsonPath('entitlement.plan_code', 'free');
    }

    public function test_sync_endpoint_enforces_user_ownership(): void
    {
        $owner = User::factory()->create(['email_verified_at' => now()]);
        $other = User::factory()->create(['email_verified_at' => now()]);
        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();

        AiPaymentTransaction::query()->create([
            'order_id' => 'PLAI-OWNER-1',
            'user_id' => $owner->id,
            'plan_id' => $plus->id,
            'amount_idr' => 29000,
            'status' => 'pending',
        ]);

        $this->actingAs($other)
            ->postJson(route('ai-subscription.sync', ['orderId' => 'PLAI-OWNER-1']))
            ->assertStatus(404);

        Http::fake([
            'https://api.sandbox.midtrans.com/v2/PLAI-OWNER-1/status' => Http::response([
                'order_id' => 'PLAI-OWNER-1',
                'status_code' => '200',
                'gross_amount' => '29000.00',
                'transaction_status' => 'settlement',
                'payment_type' => 'bca_va',
                'transaction_id' => 'midtrans-sync-1',
            ], 200),
        ]);

        $this->actingAs($owner)
            ->postJson(route('ai-subscription.sync', ['orderId' => 'PLAI-OWNER-1']))
            ->assertOk()
            ->assertJsonPath('transaction_status', 'paid')
            ->assertJsonPath('entitlement.plan_code', 'plus');
    }

    public function test_same_plan_renewal_stacks_duration_from_existing_ends_at(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $plus = AiPlan::query()->where('code', 'plus')->firstOrFail();

        $existingEndsAt = now()->addDays(10)->startOfSecond();
        $firstSub = UserAiSubscription::query()->create([
            'user_id' => $user->id,
            'plan_id' => $plus->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => now()->subDays(20),
            'ends_at' => $existingEndsAt,
            'token_limit_snapshot' => $plus->cycle_token_limit,
        ]);

        $tx = AiPaymentTransaction::query()->create([
            'order_id' => 'PLAI-RENEW-1',
            'user_id' => $user->id,
            'plan_id' => $plus->id,
            'amount_idr' => 29000,
            'status' => 'pending',
        ]);

        $sig = hash('sha512', $tx->order_id.'200'.'29000.00'.'SB-Mid-server-secret');
        $this->postJson(route('api.webhooks.midtrans'), [
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => '29000.00',
            'transaction_status' => 'settlement',
            'signature_key' => $sig,
        ])->assertOk();

        $this->assertSame('superseded', $firstSub->fresh()->status);
        $renewed = UserAiSubscription::query()->where('payment_transaction_id', $tx->id)->firstOrFail();
        $this->assertSame('active', $renewed->status);
        $this->assertSame($existingEndsAt->copy()->addDays(30)->toIso8601String(), $renewed->ends_at->toIso8601String());
    }
}
