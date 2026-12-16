<?php

namespace App\Support\Security;

use Closure;
use GuzzleHttp\HandlerStack;
use Illuminate\Validation\ValidationException;
use Minishlink\WebPush\WebPush;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\IpUtils;

class PushEndpointValidator
{
    private const BLOCKED_HOSTNAMES = [
        'localhost',
        'localhost.localdomain',
        'ip6-localhost',
        'ip6-loopback',
    ];

    private const BLOCKED_HOST_SUFFIXES = [
        '.localhost',
        '.local',
        '.internal',
        '.localdomain',
        '.home.arpa',
        '.arpa',
    ];

    /**
     * Non-routable / special-purpose CIDRs rejected even when PHP's
     * filter_var flags let specific special blocks (e.g. CGNAT, IPv4-mapped) through.
     *
     * @var list<string>
     */
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/128',
        '::1/128',
        '::ffff:0:0/96',
        '64:ff9b::/96',
        '64:ff9b:1::/48',
        '100::/64',
        '2001::/23',
        '2001:db8::/32',
        'fc00::/7',
        'fe80::/10',
        'fec0::/10',
        'ff00::/8',
    ];

    private readonly ?Closure $dnsResolver;

    /**
     * @param  null|callable(string): list<string>  $dnsResolver
     */
    public function __construct(?callable $dnsResolver = null)
    {
        $this->dnsResolver = $dnsResolver !== null ? Closure::fromCallable($dnsResolver) : null;
    }

    /**
     * Validate endpoint URL syntax, scheme, port, host, and IP literals without performing DNS.
     *
     * @return array{host: string, port: int}
     *
     * @throws ValidationException
     */
    public function assertSafeStatic(string $endpoint): array
    {
        $trimmed = trim($endpoint);
        if ($trimmed === '' || $trimmed !== $endpoint || strlen($endpoint) > 2048 || preg_match('/[\x00-\x20\x7f]/', $endpoint)) {
            $this->fail('Endpoint subscription tidak valid.');
        }

        $parts = parse_url($endpoint);
        if (! is_array($parts)) {
            $this->fail('Endpoint subscription tidak valid.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme !== 'https') {
            $this->fail('Endpoint subscription wajib menggunakan HTTPS.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            $this->fail('Endpoint subscription tidak boleh mengandung kredensial atau fragment.');
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            $this->fail('Endpoint subscription hanya diizinkan pada port 443.');
        }

        $parsedHost = (string) ($parts['host'] ?? '');
        if ($parsedHost === '' || str_starts_with($parsedHost, '.') || str_ends_with($parsedHost, '.')) {
            $this->fail('Host endpoint subscription tidak valid.');
        }

        $rawHost = strtolower($parsedHost);

        $unbracketedHost = $this->stripIpBrackets($rawHost);
        if (filter_var($unbracketedHost, FILTER_VALIDATE_IP) !== false) {
            if (! $this->isPublicIp($unbracketedHost)) {
                $this->fail('Endpoint subscription mengarah ke alamat IP internal atau terlarang.');
            }

            return ['host' => $unbracketedHost, 'port' => 443];
        }

        if (! $this->isAllowedDomainHost($unbracketedHost)) {
            $this->fail('Host endpoint subscription tidak diizinkan.');
        }

        return ['host' => $unbracketedHost, 'port' => 443];
    }

    /**
     * Validate endpoint statically and resolve DNS records, ensuring every resolved IP is public.
     *
     * @return array{host: string, port: int, ips: non-empty-list<string>}
     *
     * @throws ValidationException
     */
    public function assertSafeWithDns(string $endpoint): array
    {
        ['host' => $host, 'port' => $port] = $this->assertSafeStatic($endpoint);

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ['host' => $host, 'port' => $port, 'ips' => [$host]];
        }

        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            $this->fail('Host endpoint subscription tidak dapat di-resolve.');
        }

        $publicIps = [];
        foreach ($ips as $ip) {
            if (! $this->isPublicIp($ip)) {
                $this->fail('Endpoint subscription mengarah ke jaringan internal atau terlarang.');
            }
            $publicIps[] = $ip;
        }

        // Prefer IPv4 addresses first when pinning CURLOPT_RESOLVE for dual-stack hosts.
        usort($publicIps, static function (string $left, string $right): int {
            $leftIsV6 = str_contains($left, ':') ? 1 : 0;
            $rightIsV6 = str_contains($right, ':') ? 1 : 0;

            return $leftIsV6 <=> $rightIsV6;
        });

        /** @var non-empty-list<string> $publicIps */
        return ['host' => $host, 'port' => $port, 'ips' => array_values(array_unique($publicIps))];
    }

    public function isSafeForDelivery(string $endpoint): bool
    {
        try {
            $this->assertSafeWithDns($endpoint);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    public function isPublicIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        if (inet_pton($ip) === false) {
            return false;
        }

        foreach (self::BLOCKED_CIDRS as $cidr) {
            if (IpUtils::checkIp($ip, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Build a hardened WebPush client with redirects disabled and per-request DNS pinning.
     *
     * @param  array<string, mixed>  $auth
     */
    public function createWebPush(array $auth, int $timeout = 10): WebPush
    {
        $clientOptions = [
            'allow_redirects' => false,
            'timeout' => $timeout,
            'connect_timeout' => 5,
            'handler' => $this->createGuardedHandlerStack(),
        ];

        $webPush = new WebPush($auth, [], $timeout, $clientOptions);
        $webPush->setAutomaticPadding(0);

        return $webPush;
    }

    private function createGuardedHandlerStack(): HandlerStack
    {
        $stack = HandlerStack::create();
        $validator = $this;

        $stack->push(static function (callable $handler) use ($validator): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $validator) {
                try {
                    $resolved = $validator->assertSafeWithDns((string) $request->getUri());
                } catch (ValidationException $exception) {
                    return \GuzzleHttp\Promise\Create::rejectionFor(
                        new \GuzzleHttp\Exception\ConnectException(
                            'Blocked unsafe push endpoint: '.$exception->getMessage(),
                            $request,
                            $exception
                        )
                    );
                }

                $requestHost = strtolower($validator->stripIpBrackets($request->getUri()->getHost()));
                if ($requestHost === '' || $requestHost !== $resolved['host']) {
                    return \GuzzleHttp\Promise\Create::rejectionFor(
                        new \GuzzleHttp\Exception\ConnectException(
                            'Blocked unsafe push endpoint: host mismatch.',
                            $request
                        )
                    );
                }

                $pinnedIp = $resolved['ips'][0];
                $curlOptions = is_array($options['curl'] ?? null) ? $options['curl'] : [];

                if (defined('CURLOPT_RESOLVE')) {
                    $formattedIp = str_contains($pinnedIp, ':') ? '['.$pinnedIp.']' : $pinnedIp;
                    $curlOptions[CURLOPT_RESOLVE] = ["{$resolved['host']}:{$resolved['port']}:{$formattedIp}"];
                }

                if (defined('CURLOPT_FOLLOWLOCATION')) {
                    $curlOptions[CURLOPT_FOLLOWLOCATION] = false;
                }

                $options['curl'] = $curlOptions;
                $options['allow_redirects'] = false;

                return $handler($request, $options);
            };
        }, 'ssrf_guard');

        return $stack;
    }

    private function isAllowedDomainHost(string $host): bool
    {
        if (strlen($host) > 253 || ! str_contains($host, '.')) {
            return false;
        }

        if (in_array($host, self::BLOCKED_HOSTNAMES, true)) {
            return false;
        }

        foreach (self::BLOCKED_HOST_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }

        return preg_match('/^[a-z0-9.-]+$/', $host) === 1
            && ! str_contains($host, '..')
            && ! str_starts_with($host, '-')
            && ! str_ends_with($host, '-');
    }

    private function stripIpBrackets(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }

        return $host;
    }

    private const DNS_CACHE_TTL_SECONDS = 60;

    private const DNS_CACHE_MAX_ENTRIES = 256;

    /** @var array<string, array{expires_at: int, ips: list<string>}> */
    private array $dnsCache = [];

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if ($this->dnsResolver !== null) {
            return array_values(array_filter(
                ($this->dnsResolver)($host),
                static fn (mixed $ip): bool => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false
            ));
        }

        $now = time();
        if (isset($this->dnsCache[$host]) && $this->dnsCache[$host]['expires_at'] > $now) {
            return $this->dnsCache[$host]['ips'];
        }

        $ips = [];

        $aRecords = @dns_get_record($host, DNS_A);
        if (is_array($aRecords)) {
            foreach ($aRecords as $record) {
                if (! empty($record['ip']) && is_string($record['ip'])) {
                    $ips[] = $record['ip'];
                }
            }
        }

        $aaaaRecords = @dns_get_record($host, DNS_AAAA);
        if (is_array($aaaaRecords)) {
            foreach ($aaaaRecords as $record) {
                if (! empty($record['ipv6']) && is_string($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        $uniqueIps = array_values(array_unique($ips));
        if ($uniqueIps !== []) {
            if (count($this->dnsCache) >= self::DNS_CACHE_MAX_ENTRIES) {
                $this->dnsCache = [];
            }
            $this->dnsCache[$host] = [
                'expires_at' => $now + self::DNS_CACHE_TTL_SECONDS,
                'ips' => $uniqueIps,
            ];
        }

        return $uniqueIps;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages([
            'endpoint' => $message,
        ]);
    }
}
