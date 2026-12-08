<?php

namespace App\Services\Ai\Subscription;

use App\Models\AiPaymentTransaction;
use App\Models\UserAiSubscription;

final class AiSubscriptionExpirationService
{
    public function expireDue(): int
    {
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
