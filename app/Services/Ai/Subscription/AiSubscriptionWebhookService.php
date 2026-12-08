<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiPaymentTransaction;
use App\Models\User;
use App\Models\UserAiSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class AiSubscriptionWebhookService
{
    public function __construct(
        private readonly MidtransSnapClient $snapClient
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleNotification(array $payload, bool $verifySignature = true): AiPaymentTransaction
    {
        $orderId = trim((string) ($payload['order_id'] ?? ''));
        $statusCode = trim((string) ($payload['status_code'] ?? ''));
        $grossAmount = trim((string) ($payload['gross_amount'] ?? ''));
        $transactionStatus = strtolower(trim((string) ($payload['transaction_status'] ?? '')));
        $signatureKey = trim((string) ($payload['signature_key'] ?? ''));
        $fraudStatus = strtolower(trim((string) ($payload['fraud_status'] ?? '')));
        $paymentType = isset($payload['payment_type']) ? trim((string) $payload['payment_type']) : null;
        $providerTxId = isset($payload['transaction_id']) ? trim((string) $payload['transaction_id']) : null;

        if ($orderId === '' || $statusCode === '' || $grossAmount === '' || $transactionStatus === '') {
            throw new HttpException(422, 'Payload notifikasi Midtrans tidak lengkap.');
        }

        if ($verifySignature && ! $this->snapClient->verifySignature($orderId, $statusCode, $grossAmount, $signatureKey)) {
            Log::warning('ai.subscription.midtrans_invalid_signature', ['order_id' => $orderId]);
            throw new HttpException(403, 'Signature Midtrans tidak valid.');
        }

        $sanitizedPayload = $payload;
        unset($sanitizedPayload['signature_key']);

        return DB::transaction(function () use (
            $orderId,
            $statusCode,
            $grossAmount,
            $transactionStatus,
            $fraudStatus,
            $paymentType,
            $providerTxId,
            $sanitizedPayload
        ): AiPaymentTransaction {
            $transaction = AiPaymentTransaction::query()
                ->with('plan')
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if ($transaction === null) {
                throw new HttpException(404, 'Transaksi tidak ditemukan.');
            }

            if ((int) round((float) $grossAmount) !== (int) $transaction->amount_idr) {
                Log::warning('ai.subscription.midtrans_amount_mismatch', [
                    'order_id' => $orderId,
                    'expected_amount' => $transaction->amount_idr,
                    'received_amount' => $grossAmount,
                ]);
                throw new HttpException(422, 'Nominal transaksi tidak sesuai.');
            }

            // A refund can arrive before its settlement, including through status sync.
            if ($transaction->status === 'refunded') {
                return $transaction;
            }

            $isSuccess = $transactionStatus === 'settlement'
                || ($transactionStatus === 'capture' && ($fraudStatus === '' || $fraudStatus === 'accept'));

            if ($isSuccess) {
                if ($transaction->status === 'paid') {
                    return $transaction;
                }

                $transaction->update([
                    'status' => 'paid',
                    'payment_type' => $paymentType ?: $transaction->payment_type,
                    'provider_transaction_id' => $providerTxId ?: $transaction->provider_transaction_id,
                    'provider_status_code' => $statusCode,
                    'fraud_status' => $fraudStatus ?: null,
                    'paid_at' => now(),
                    'raw_notification' => $sanitizedPayload,
                ]);

                $this->activateSubscriptionForTransaction($transaction);

                return $transaction->fresh();
            }

            if (in_array($transactionStatus, ['refund', 'partial_refund', 'chargeback'], true)) {
                $transaction->update([
                    'status' => 'refunded',
                    'provider_status_code' => $statusCode,
                    'raw_notification' => $sanitizedPayload,
                ]);

                UserAiSubscription::query()
                    ->where('payment_transaction_id', $transaction->id)
                    ->where('status', 'active')
                    ->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                        'notes' => 'Dibatalkan otomatis karena refund/chargeback.',
                    ]);

                return $transaction->fresh();
            }

            if ($transaction->status === 'paid') {
                return $transaction;
            }

            $mappedStatus = match ($transactionStatus) {
                'pending' => 'pending',
                'expire' => 'expired',
                'cancel' => 'cancelled',
                'deny', 'failure' => 'failed',
                default => $transaction->status,
            };

            $transaction->update([
                'status' => $mappedStatus,
                'payment_type' => $paymentType ?: $transaction->payment_type,
                'provider_transaction_id' => $providerTxId ?: $transaction->provider_transaction_id,
                'provider_status_code' => $statusCode,
                'fraud_status' => $fraudStatus ?: null,
                'raw_notification' => $sanitizedPayload,
            ]);

            return $transaction->fresh();
        }, 3);
    }

    public function syncTransactionStatus(User $user, string $orderId): AiPaymentTransaction
    {
        $transaction = AiPaymentTransaction::query()
            ->where('user_id', $user->id)
            ->where('order_id', $orderId)
            ->firstOrFail();

        $statusPayload = $this->snapClient->getTransactionStatus($transaction->order_id);

        return $this->handleNotification($statusPayload, verifySignature: false);
    }

    private function activateSubscriptionForTransaction(AiPaymentTransaction $transaction): void
    {
        if (UserAiSubscription::query()->where('payment_transaction_id', $transaction->id)->exists()) {
            return;
        }

        $plan = $transaction->plan;
        $durationDays = max(1, (int) $plan->duration_days);

        $existingActive = UserAiSubscription::query()
            ->where('user_id', $transaction->user_id)
            ->where('status', 'active')
            ->where('ends_at', '>', now())
            ->lockForUpdate()
            ->orderByDesc('ends_at')
            ->get();

        $samePlanSub = $existingActive->firstWhere('plan_id', $plan->id);
        $startsAt = now();
        $endsAt = $samePlanSub !== null
            ? $samePlanSub->ends_at->copy()->addDays($durationDays)
            : $startsAt->copy()->addDays($durationDays);

        if ($existingActive->isNotEmpty()) {
            UserAiSubscription::query()
                ->whereIn('id', $existingActive->pluck('id'))
                ->update(['status' => 'superseded']);
        }

        UserAiSubscription::query()->create([
            'user_id' => $transaction->user_id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'source' => 'midtrans',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'token_limit_snapshot' => $plan->cycle_token_limit,
            'daily_chat_limit_snapshot' => $plan->daily_chat_limit,
            'daily_token_limit_snapshot' => $plan->daily_token_limit,
            'five_hour_token_limit_snapshot' => $plan->five_hour_token_limit,
            'weekly_token_limit_snapshot' => $plan->weekly_token_limit,
            'monthly_token_limit_snapshot' => $plan->monthly_token_limit,
            'payment_transaction_id' => $transaction->id,
            'notes' => 'Aktif via Midtrans Order '.$transaction->order_id,
        ]);
    }
}
