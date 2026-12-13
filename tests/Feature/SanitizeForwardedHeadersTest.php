<?php

use App\Events\Security\UntrustedProxyHeadersDetected;
use App\Support\Security\ProxyTrustSettings;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;

beforeEach(function (): void {
    TrustProxies::flushState();

    config([
        'security.proxy.trusted_proxies' => [],
        'security.proxy.strip_untrusted_headers' => true,
    ]);

    Route::get('/__proxy-guard-check', function (Request $request) {
        return response()->json([
            'client_ip' => $request->getClientIp(),
            'scheme' => $request->getScheme(),
            'header_forwarded_for' => $request->headers->get('x-forwarded-for'),
            'server_forwarded_for' => $request->server->get('HTTP_X_FORWARDED_FOR'),
        ]);
    });
});

afterEach(function (): void {
    TrustProxies::flushState();
    Request::setTrustedHosts([]);
    config(['security.proxy.enforce_trusted_hosts' => null]);
});

it('strips spoofed proxy headers from untrusted sources and emits a security event', function () {
    Event::fake([UntrustedProxyHeadersDetected::class]);

    $response = $this
        ->withServerVariables([
            'REMOTE_ADDR' => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.24',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])
        ->get('/__proxy-guard-check');

    $response
        ->assertOk()
        ->assertJson([
            'client_ip' => '203.0.113.10',
            'scheme' => 'http',
            'header_forwarded_for' => null,
            'server_forwarded_for' => null,
        ]);

    Event::assertDispatched(
        UntrustedProxyHeadersDetected::class,
        fn (UntrustedProxyHeadersDetected $event): bool => $event->remoteAddress === '203.0.113.10'
            && $event->path === '/__proxy-guard-check'
            && ($event->headers['x-forwarded-for'] ?? null) === '198.51.100.24'
    );
});

it('preserves proxy headers for explicitly trusted proxies', function () {
    Event::fake([UntrustedProxyHeadersDetected::class]);

    config([
        'security.proxy.trusted_proxies' => ['10.10.10.10'],
    ]);

    TrustProxies::at(['10.10.10.10']);
    TrustProxies::withHeaders(ProxyTrustSettings::trustedHeaders());

    $response = $this
        ->withServerVariables([
            'REMOTE_ADDR' => '10.10.10.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.24',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])
        ->get('/__proxy-guard-check');

    $response
        ->assertOk()
        ->assertJson([
            'client_ip' => '198.51.100.24',
            'scheme' => 'https',
            'header_forwarded_for' => '198.51.100.24',
            'server_forwarded_for' => '198.51.100.24',
        ]);

    Event::assertNotDispatched(UntrustedProxyHeadersDetected::class);
});

it('does not treat wildcard proxy values as trusted proxies', function () {
    expect(ProxyTrustSettings::isTrustedProxy('203.0.113.10', ['*', '**']))
        ->toBeFalse();
});

it('only trusts valid explicit proxy ip values', function () {
    expect(ProxyTrustSettings::isTrustedProxy('10.10.10.12', ['invalid-proxy', '10.10.10.0/24']))
        ->toBeTrue()
        ->and(ProxyTrustSettings::isTrustedProxy('10.10.11.12', ['invalid-proxy', '10.10.10.0/24']))
        ->toBeFalse()
        ->and(ProxyTrustSettings::isTrustedProxy('2001:db8::1', ['2001:db8::/32']))
        ->toBeTrue();
});

it('ignores forwarded prefix, host, and port headers from trusted proxies when generating auth links', function () {
    config([
        'security.proxy.trusted_proxies' => ['10.10.10.10'],
    ]);

    TrustProxies::at(['10.10.10.10']);
    TrustProxies::withHeaders(ProxyTrustSettings::trustedHeaders());

    Route::get('/__auth-link-authority-check', function (Request $request) {
        return response()->json([
            'root' => $request->root(),
            'reset_url' => route('password.reset', ['token' => 'tok']),
            'verify_url' => URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), [
                'id' => 1,
                'hash' => sha1('u@example.com'),
            ]),
        ]);
    });

    $response = $this
        ->withServerVariables([
            'REMOTE_ADDR' => '10.10.10.10',
            'HTTP_HOST' => 'polylife.site',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.24',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PREFIX' => '@evil.example',
            'HTTP_X_FORWARDED_HOST' => 'evil.example',
            'HTTP_X_FORWARDED_PORT' => '8443',
        ])
        ->get('http://polylife.site/__auth-link-authority-check');

    $response->assertOk();

    $payload = $response->json();
    foreach (['root', 'reset_url', 'verify_url'] as $field) {
        expect($payload[$field])
            ->not->toContain('evil.example')
            ->not->toContain(':8443')
            ->toStartWith('https://polylife.site');
    }
});

it('enforces trusted hosts and restricts loopback hosts to loopback callers', function () {
    config([
        'app.url' => 'https://polylife.site',
        'security.proxy.enforce_trusted_hosts' => true,
    ]);

    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.1',
        'HTTP_HOST' => 'evil.example',
    ])->get('http://evil.example/__proxy-guard-check')->assertStatus(400);

    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.1',
        'HTTP_HOST' => 'polylife.site',
    ])->get('http://polylife.site/__proxy-guard-check')->assertOk();

    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.1',
        'HTTP_HOST' => 'www.polylife.site',
    ])->get('http://www.polylife.site/__proxy-guard-check')->assertOk();

    $this->withServerVariables([
        'REMOTE_ADDR' => '127.0.0.1',
        'HTTP_HOST' => '127.0.0.1',
    ])->get('http://127.0.0.1/__proxy-guard-check')->assertOk();

    $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.1',
        'HTTP_HOST' => '127.0.0.1',
    ])->get('http://127.0.0.1/__proxy-guard-check')->assertStatus(400);
});

it('resolves trusted proxies from config without calling TrustProxies::at() and rejects /0 CIDRs', function () {
    expect(ProxyTrustSettings::isTrustedProxy('203.0.113.10', ['0.0.0.0/0', '::/0']))
        ->toBeFalse()
        ->and(ProxyTrustSettings::parseTrustedProxies('0.0.0.0/0, ::/0, 10.0.0.1/32'))
        ->toBe(['10.0.0.1/32']);

    config([
        'security.proxy.trusted_proxies' => ['10.10.10.10'],
    ]);

    $response = $this
        ->withServerVariables([
            'REMOTE_ADDR' => '10.10.10.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.24',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ])
        ->get('/__proxy-guard-check');

    $response
        ->assertOk()
        ->assertJson([
            'client_ip' => '198.51.100.24',
            'scheme' => 'https',
        ]);
});
