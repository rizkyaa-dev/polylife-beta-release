<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiPaymentTransaction;
use App\Models\UserAiSubscription;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class AiSubscriptionExpirationService
{
    public function expireDue(): int
    {
        // Check both writes before touching either table during a rolling migration.
        if (! Schema::hasColumns('user_ai_subscriptions', ['status', 'ends_at', 'updated_at'])
            || ! Schema::hasColumns('ai_payment_transactions', ['status', 'expires_at', 'updated_at'])) {
            Log::warning('ai.subscription.schema_pending');

            return 0;
        }

        $expiredSubs = UserAiSubscription::query()
            ->where('status', 'active')
            ->where('ends_at', '<=', now())
            ->update(['status' => 'expired']);

        $expiredTx = AiPaymentTransaction::query()
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired']);

        return $expiredSubs + $expiredTx;
    }
}
