<?php

namespace Tests\Support;

use App\Services\ReminderPushService;
use App\Support\Security\PushEndpointValidator;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\MessageSentReport;
use Minishlink\WebPush\SubscriptionInterface;
use Minishlink\WebPush\WebPush;

final class RecordingReminderWebPush extends WebPush
{
    public array $captured = [];

    public array $responses = [];

    private array $pending = [];

    public function __construct() {}

    public function service(): ReminderPushService
    {
        app()->instance(PushEndpointValidator::class, new PushEndpointValidator(static fn () => ['8.8.8.8']));

        return new class($this) extends ReminderPushService
        {
            public function __construct(private readonly WebPush $fake) {}

            protected function canSend(): bool
            {
                return true;
            }

            protected function buildWebPush(): WebPush
            {
                return $this->fake;
            }
        };
    }

    public function queueNotification(SubscriptionInterface $subscription, ?string $payload = null, array $options = [], array $auth = []): void
    {
        $this->captured[] = json_decode((string) $payload, true, flags: JSON_THROW_ON_ERROR);
        $this->pending[] = new Request('POST', $subscription->getEndpoint());
    }

    public function flush(?int $batchSize = null): \Generator
    {
        $requests = $this->pending;
        $this->pending = [];
        foreach ($requests as $request) {
            $status = array_shift($this->responses) ?? 201;
            if ($status instanceof \Throwable) {
                throw $status;
            }
            yield new MessageSentReport($request, new Response($status), $status === 201);
        }
    }
}
