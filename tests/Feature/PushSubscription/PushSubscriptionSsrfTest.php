<?php

use App\Actions\PushSubscription\StorePushSubscriptionAction;
use App\Models\AffiliationBroadcast;
use App\Models\PushSubscription;
use App\Models\Reminder;
use App\Models\Todolist;
use App\Models\User;
use App\Services\AffiliationBroadcastPushService;
use App\Services\ReminderPushService;
use App\Support\Security\PushEndpointValidator;
use Base64Url\Base64Url;
use Illuminate\Validation\ValidationException;

test('push subscribe endpoint rejects non-https, internal, metadata, and private network targets', function (string $endpoint) {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->postJson(route('push.subscribe'), [
            'endpoint' => $endpoint,
            'keys' => [
                'p256dh' => 'test-p256dh-key',
                'auth' => 'test-auth-token',
            ],
            'content_encoding' => 'aes128gcm',
        ]);

    $response->assertUnprocessable()
        ->assertJsonValidationErrors(['endpoint']);

    expect(PushSubscription::query()->where('user_id', $user->id)->count())->toBe(0);
})->with([
    'plain http scheme' => ['http://fcm.googleapis.com/fcm/send/token-123'],
    'ftp scheme' => ['ftp://fcm.googleapis.com/fcm/send/token-123'],
    'embedded credentials' => ['https://user:pass@fcm.googleapis.com/fcm/send/token-123'],
    'non-443 port' => ['https://fcm.googleapis.com:8443/fcm/send/token-123'],
    'localhost hostname' => ['https://localhost/push'],
    'localhost subdomain' => ['https://api.localhost/push'],
    'local mDNS hostname' => ['https://printer.local/push'],
    'internal hostname' => ['https://service.internal/push'],
    'single-label hostname' => ['https://redis/push'],
    'loopback ipv4' => ['https://127.0.0.1/push'],
    'unspecified ipv4' => ['https://0.0.0.0/push'],
    'aws metadata ipv4' => ['https://169.254.169.254/latest/meta-data/iam/security-credentials/'],
    'rfc1918 10/8 ipv4' => ['https://10.0.0.5/push'],
    'rfc1918 172.16/12 ipv4' => ['https://172.16.0.5/push'],
    'rfc1918 192.168/16 ipv4' => ['https://192.168.1.5/push'],
    'cgnat ipv4' => ['https://100.64.0.5/push'],
    'loopback ipv6' => ['https://[::1]/push'],
    'link-local ipv6' => ['https://[fe80::1]/push'],
    'ula ipv6' => ['https://[fc00::1]/push'],
    'ipv4-mapped ipv6 metadata' => ['https://[::ffff:169.254.169.254]/latest/meta-data'],
    'trailing-dot hostname' => ['https://fcm.googleapis.com./fcm/send/token-123'],
    'double trailing-dot hostname' => ['https://fcm.googleapis.com../push'],
    'leading-dot hostname' => ['https://.fcm.googleapis.com/push'],
]);

test('store push subscription action enforces endpoint ssrf guard directly', function () {
    $user = User::factory()->create();

    expect(fn () => app(StorePushSubscriptionAction::class)(
        $user,
        [
            'endpoint' => 'https://169.254.169.254/latest/meta-data',
            'keys' => [
                'p256dh' => 'test-p256dh-key',
                'auth' => 'test-auth-token',
            ],
            'content_encoding' => 'aes128gcm',
        ],
        'Pest'
    ))->toThrow(ValidationException::class);
});

test('push subscribe rejects DNS-resolved private or unresolved hosts and accepts valid public push endpoints', function () {
    $user = User::factory()->create();

    $this->app->instance(PushEndpointValidator::class, new PushEndpointValidator(
        static fn (string $host): array => match ($host) {
            'rebind.example.com' => ['127.0.0.1'],
            'metadata.example.com' => ['169.254.169.254'],
            'unresolved.example.com' => [],
            default => ['216.239.38.55'],
        }
    ));

    foreach ([
        'https://rebind.example.com/push/1',
        'https://metadata.example.com/push/1',
        'https://unresolved.example.com/push/1',
    ] as $blockedEndpoint) {
        $this->actingAs($user)
            ->postJson(route('push.subscribe'), [
                'endpoint' => $blockedEndpoint,
                'keys' => [
                    'p256dh' => 'test-p256dh-key',
                    'auth' => 'test-auth-token',
                ],
                'content_encoding' => 'aes128gcm',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['endpoint']);
    }

    $this->actingAs($user)
        ->postJson(route('push.subscribe'), [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/valid-token-123',
            'keys' => [
                'p256dh' => 'test-p256dh-key',
                'auth' => 'test-auth-token',
            ],
            'content_encoding' => 'aes128gcm',
        ])
        ->assertOk()
        ->assertJson(['success' => true]);

    expect(PushSubscription::query()->where('user_id', $user->id)->count())->toBe(1);
});

test('reminder and broadcast push services configure redirect-disabled webpush client and skip unsafe stored endpoints', function () {
    config([
        'services.webpush.public_key' => Base64Url::encode("\x04".str_repeat("\x11", 64)),
        'services.webpush.private_key' => Base64Url::encode(str_repeat("\x22", 32)),
        'services.webpush.subject' => 'mailto:security@example.test',
    ]);

    $user = User::factory()->create();

    PushSubscription::query()->create([
        'user_id' => $user->id,
        'endpoint' => 'http://169.254.169.254/latest/meta-data',
        'p256dh' => Base64Url::encode("\x04".str_repeat("\x33", 64)),
        'auth_token' => Base64Url::encode(str_repeat("\x44", 16)),
        'content_encoding' => 'aes128gcm',
        'user_agent' => 'Legacy',
    ]);

    $todolist = Todolist::query()->create([
        'user_id' => $user->id,
        'nama_item' => 'Cek reminder',
        'status' => false,
    ]);

    Reminder::query()->create([
        'user_id' => $user->id,
        'todolist_id' => $todolist->id,
        'waktu_reminder' => now()->addSeconds(30),
        'aktif' => true,
    ]);

    $reminderService = new class extends ReminderPushService
    {
        public function exposeWebPushClientConfig(): array
        {
            $webPush = $this->buildWebPush();
            $ref = new ReflectionProperty($webPush, 'client');
            $ref->setAccessible(true);
            $client = $ref->getValue($webPush);

            return $client->getConfig();
        }
    };

    $clientConfig = $reminderService->exposeWebPushClientConfig();
    expect($clientConfig['allow_redirects'] ?? null)->toBeFalse();

    $sentCount = app(ReminderPushService::class)->sendDueReminderPushes(now());
    expect($sentCount)->toBe(0);

    $broadcast = AffiliationBroadcast::query()->create([
        'title' => 'Info Keamanan',
        'body' => 'Konten pengumuman',
        'target_mode' => AffiliationBroadcast::TARGET_MODE_GLOBAL,
        'status' => AffiliationBroadcast::STATUS_PUBLISHED,
        'published_at' => now(),
        'send_push' => true,
    ]);

    $broadcastService = new class extends AffiliationBroadcastPushService
    {
        public function exposeWebPushClientConfig(): array
        {
            $webPush = $this->buildWebPush();
            $ref = new ReflectionProperty($webPush, 'client');
            $ref->setAccessible(true);
            $client = $ref->getValue($webPush);

            return $client->getConfig();
        }
    };

    $broadcastClientConfig = $broadcastService->exposeWebPushClientConfig();
    expect($broadcastClientConfig['allow_redirects'] ?? null)->toBeFalse();

    $result = app(AffiliationBroadcastPushService::class)->dispatchForBroadcast($broadcast);
    expect($result['success'])->toBe(0)
        ->and($result['failed'])->toBe(1);
});

test('guarded webpush handler stack pins exact request host and blocks trailing-dot endpoints before transport', function () {
    $validator = new PushEndpointValidator(static fn (string $host): array => ['216.239.38.55']);

    $method = new ReflectionMethod($validator, 'createGuardedHandlerStack');
    $method->setAccessible(true);
    /** @var \GuzzleHttp\HandlerStack $stack */
    $stack = $method->invoke($validator);

    $capturedOptions = null;
    $invoked = 0;
    $stack->setHandler(static function (\Psr\Http\Message\RequestInterface $request, array $options) use (&$capturedOptions, &$invoked) {
        $invoked++;
        $capturedOptions = $options;

        return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(201));
    });

    $handler = $stack->resolve();
    $validRequest = new \GuzzleHttp\Psr7\Request('POST', 'https://fcm.googleapis.com/push');
    $handler($validRequest, [])->wait();

    expect($invoked)->toBe(1)
        ->and($capturedOptions['curl'][CURLOPT_RESOLVE] ?? null)->toBe(['fcm.googleapis.com:443:216.239.38.55'])
        ->and($capturedOptions['allow_redirects'] ?? null)->toBeFalse();

    $trailingDotRequest = new \GuzzleHttp\Psr7\Request('POST', 'https://fcm.googleapis.com./push');
    $rejectedPromise = $handler($trailingDotRequest, []);
    expect($rejectedPromise)->toBeInstanceOf(\GuzzleHttp\Promise\PromiseInterface::class);
    expect(fn () => $rejectedPromise->wait())->toThrow(\GuzzleHttp\Exception\ConnectException::class);
    expect($invoked)->toBe(1);
});
