<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiPaymentTransaction;
use App\Models\AiPlan;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

final class AiSubscriptionCheckoutService
{
    public function __construct(
        private readonly MidtransSnapClient $snapClient
    ) {}

    public function createCheckout(User $user, AiPlan $plan): AiPaymentTransaction
    {
        if (! $plan->is_active || ! $plan->is_public || $plan->price_idr <= 0 || $plan->duration_days <= 0) {
            throw new RuntimeException('Paket AI yang dipilih tidak tersedia untuk pembelian.');
        }

        if (! $this->snapClient->isConfigured()) {
            throw new RuntimeException('Pembayaran Midtrans belum dikonfigurasi. Hubungi Super Admin.');
        }

        $reusable = AiPaymentTransaction::query()
            ->where('user_id', $user->id)
            ->where('plan_id', $plan->id)
            ->where('status', 'pending')
            ->whereNotNull('snap_token')
            ->where('expires_at', '>', now()->addMinutes(5))
            ->where('created_at', '>=', now()->subMinutes(10))
            ->latest('id')
            ->first();

        if ($reusable !== null && $reusable->amount_idr === $plan->price_idr
            && $reusable->duration_days_snapshot === $plan->duration_days) {
            return $reusable;
        }

        $expiryMinutes = max(5, (int) config('ai_subscription.checkout_expiry_minutes', 60));
        $expiresAt = now()->addMinutes($expiryMinutes);
        $orderId = 'PLAI-'.$user->id.'-'.now()->format('YmdHis').'-'.strtoupper(Str::random(6));

        $transaction = AiPaymentTransaction::query()->create([
            'order_id' => $orderId,
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'provider' => 'midtrans',
            'amount_idr' => $plan->price_idr,
            'duration_days_snapshot' => $plan->duration_days,
            'status' => 'pending',
            'expires_at' => $expiresAt,
        ]);

        try {
            $snap = $this->snapClient->createTransaction([
                'transaction_details' => [
                    'order_id' => $orderId,
                    'gross_amount' => $plan->price_idr,
                ],
                'item_details' => [
                    [
                        'id' => 'ai-plan-'.$plan->code,
                        'price' => $plan->price_idr,
                        'quantity' => 1,
                        'name' => Str::limit('PolyLife AI '.$plan->name.' ('.$plan->duration_days.' hari)', 50, ''),
                    ],
                ],
                'customer_details' => [
                    'first_name' => Str::limit((string) ($user->name ?: 'Pengguna PolyLife'), 50, ''),
                    'email' => (string) $user->email,
                ],
                'expiry' => [
                    'unit' => 'minutes',
                    'duration' => $expiryMinutes,
                ],
                'callbacks' => [
                    'finish' => route('ai-subscription.index', ['order_id' => $orderId]),
                ],
            ]);

            $transaction->update([
                'snap_token' => $snap['token'],
                'snap_redirect_url' => $snap['redirect_url'],
            ]);

            return $transaction->fresh();
        } catch (\Throwable $exception) {
            $transaction->update(['status' => 'failed']);
            throw $exception;
        }
    }
}
