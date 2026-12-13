<?php

namespace App\Services\Reminder;

use App\Models\PushSubscription;
use App\Support\Security\PushEndpointValidator;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

final class ReminderPushBatch
{
    /** @var list<array{int, int}> Reminder and subscription IDs in queue order. */
    private array $pending = [];

    public function __construct(
        private readonly WebPush $transport,
        private readonly PushEndpointValidator $validator,
    ) {}

    public function queue(int $reminderId, PushSubscription $subscription, string $payload): void
    {
        if (! $this->validator->isSafeForDelivery($subscription->endpoint)) {
            Log::warning('reminder.push.blocked_unsafe_endpoint', ['subscription_id' => $subscription->id]);

            return;
        }

        try {
            $this->transport->queueNotification(
                Subscription::create([
                    'endpoint' => $subscription->endpoint,
                    'publicKey' => $subscription->p256dh,
                    'authToken' => $subscription->auth_token,
                    'contentEncoding' => $subscription->content_encoding ?: 'aes128gcm',
                ]),
                $payload
            );
            $this->pending[] = [$reminderId, $subscription->id];
        } catch (\Throwable $error) {
            Log::warning('reminder.push.queue_failed', [
                'subscription_id' => $subscription->id,
                'exception_class' => $error::class,
            ]);
        }
    }

    /** @return array<int, list<int>> Confirmed subscription IDs by reminder. */
    public function flush(): array
    {
        if ($this->pending === []) {
            return [];
        }

        $confirmed = [];
        $expired = [];
        $position = 0;
        try {
            // WebPush::flush() yields in enqueue order, including repeated endpoints.
            foreach ($this->transport->flush() as $report) {
                [$reminderId, $subscriptionId] = $this->pending[$position++];
                if ($report->isSuccess()) {
                    $confirmed[$reminderId][] = $subscriptionId;
                } elseif ($report->isSubscriptionExpired()) {
                    $expired[] = $subscriptionId;
                } else {
                    Log::warning('reminder.push.delivery_failed', [
                        'subscription_id' => $subscriptionId,
                        'status' => $report->getResponse()?->getStatusCode(),
                    ]);
                }
            }
        } catch (\Throwable $error) {
            // Keep acknowledgements already received, leaving unconfirmed devices eligible.
            Log::warning('reminder.push.flush_failed', ['exception_class' => $error::class]);
        }

        if ($expired !== []) {
            PushSubscription::query()->whereKey($expired)->delete();
        }

        return $confirmed;
    }
}
