<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiPaymentTransaction;
use App\Models\UserAiSubscription;
use LogicException;

final class AiSubscriptionRefundService
{
    /** Called in the transaction that locks the payment and marks it refunded. */
    public function cancelPaidTime(AiPaymentTransaction $payment): void
    {
        $subscriptions = UserAiSubscription::query()
            ->where('user_id', $payment->user_id)
            ->where('plan_id', $payment->plan_id)
            ->whereIn('status', ['active', 'superseded'])
            ->orderByDesc('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $target = $subscriptions->firstWhere('payment_transaction_id', $payment->id);
        if ($target === null) {
            return; // A refund may precede settlement.
        }

        $now = now();
        $current = $subscriptions->firstWhere('status', 'active');
        $target->update([
            'status' => 'cancelled',
            'cancelled_at' => $now,
            'notes' => 'Dibatalkan otomatis karena refund/chargeback.',
        ]);

        // Each renewal's end includes its predecessors. Follow only explicit
        // same-plan links: a later gift or plan switch starts a separate chain.
        $successors = [];
        while ($current !== null && ! $current->is($target)) {
            $successors[] = $current;
            if ($current->renewed_from_id >= $current->id) {
                throw new LogicException('Invalid AI subscription renewal lineage.');
            }
            $current = $subscriptions->get($current->renewed_from_id);
        }
        if ($current === null) {
            return;
        }

        $previous = $subscriptions->get($target->renewed_from_id);
        if ($successors === []) {
            if ($previous?->status === 'superseded' && $previous->ends_at->gt($now)) {
                $previous->update(['status' => 'active']);
            }

            return;
        }

        // Remove only the unused interval contributed by this order. Splice
        // the chain so a later refund cannot restore this cancelled order.
        $unusedFrom = max($now->timestamp, $target->starts_at->timestamp, $previous?->ends_at->timestamp ?? 0);
        $seconds = max(0, $target->ends_at->timestamp - $unusedFrom);
        $successors[array_key_last($successors)]->renewed_from_id = $previous?->id;
        foreach ($successors as $successor) {
            $successor->ends_at = $successor->ends_at->copy()->subSeconds($seconds);
            $successor->save();
        }
    }
}
