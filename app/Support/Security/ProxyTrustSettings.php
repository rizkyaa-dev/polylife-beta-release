<?php

namespace App\Support\Security;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

final class ProxyTrustSettings
{
    /**
     * Headers commonly used to override client/network metadata.
     *
     * @var array<int, string>
     */
    private const PROXY_HEADERS = [
        'forwarded',
        'x-forwarded-for',
        'x-forwarded-host',
        'x-forwarded-port',
        'x-forwarded-proto',
        'x-forwarded-prefix',
        'x-forwarded-server',
        'x-real-ip',
        'front-end-https',
    ];

    /**
     * Resolve immutable proxy security config from environment.
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'trusted_proxies' => self::trustedProxies(),
            'trusted_hosts' => self::parseTrustedHosts(self::nullableStringEnv('SECURITY_TRUSTED_HOSTS')),
            'enforce_trusted_hosts' => null,
            'strip_untrusted_headers' => self::booleanEnv('SECURITY_STRIP_UNTRUSTED_PROXY_HEADERS', true),
            'log_channel' => self::nullableStringEnv('SECURITY_PROXY_LOG_CHANNEL'),
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function trustedProxies(): array
    {
        return self::parseTrustedProxies(self::nullableStringEnv('TRUSTED_PROXIES'));
    }

    public static function trustedHeaders(): int
    {
        return Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_PROTO;
    }

    /**
     * @return array<int, string>
     */
    public static function trustedHostPatterns(): array
    {
        $hosts = [];
        $appHost = strtolower(trim((string) parse_url((string) config('app.url'), PHP_URL_HOST)));
        if (self::isValidHostName($appHost)) {
            $hosts[] = $appHost;

            $isIp = filter_var($appHost, FILTER_VALIDATE_IP) !== false;
            if (! $isIp && $appHost !== 'localhost' && str_contains($appHost, '.')) {
                if (str_starts_with($appHost, 'www.')) {
                    $apex = substr($appHost, 4);
                    if (self::isValidHostName($apex)) {
                        $hosts[] = $apex;
                    }
                } else {
                    $hosts[] = 'www.'.$appHost;
                }
            }
        }

        $configured = config('security.proxy.trusted_hosts', []);
        if (is_array($configured)) {
            foreach ($configured as $host) {
                $normalized = strtolower(trim((string) $host));
                if (self::isValidHostName($normalized)) {
                    $hosts[] = $normalized;
                }
            }
        }

        return array_values(array_map(
            static fn (string $host): string => '^'.preg_quote($host, '/').'$',
            array_values(array_unique($hosts))
        ));
    }

    public static function isTrustedHost(?string $host): bool
    {
        $normalized = strtolower(trim((string) $host));
        if ($normalized === '') {
            return false;
        }

        foreach (self::trustedHostPatterns() as $pattern) {
            if (preg_match('/'.$pattern.'/i', $normalized) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, string>|null  $trustedProxies
     */
    public static function isTrustedProxy(?string $ipAddress, ?array $trustedProxies = null): bool
    {
        $candidate = trim((string) $ipAddress);
        if ($candidate === '') {
            return false;
        }

        $trustedProxies ??= self::trustedProxies();

        foreach ($trustedProxies as $trustedProxy) {
            if (! self::isAllowedProxyValue($trustedProxy)) {
                continue;
            }

            if (IpUtils::checkIp($candidate, $trustedProxy)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    public static function proxyHeaderNames(): array
    {
        return self::PROXY_HEADERS;
    }

    /**
     * @return array<int, string>
     */
    public static function parseTrustedProxies(?string $rawValue): array
    {
        $raw = trim((string) $rawValue);
        if ($raw === '') {
            return [];
        }

        $items = preg_split('/[\s,]+/', $raw) ?: [];

        return self::sanitizeTrustedProxies($items);
    }

    /**
     * @param  array<int, mixed>  $proxies
     * @return array<int, string>
     */
    public static function sanitizeTrustedProxies(array $proxies): array
    {
        $normalized = [];
        foreach ($proxies as $proxy) {
            if (! is_string($proxy)) {
                continue;
            }

            $trimmed = trim($proxy);
            if (self::isAllowedProxyValue($trimmed)) {
                $normalized[] = $trimmed;
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function isAllowedProxyValue(string $proxy): bool
    {
        $normalizedProxy = trim($proxy);
        if ($normalizedProxy === '' || in_array($normalizedProxy, ['*', '**', 'REMOTE_ADDR'], true)) {
            return false;
        }

        [$ipAddress, $prefix] = array_pad(explode('/', $normalizedProxy, 2), 2, null);
        if (! filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return false;
        }

        if ($prefix === null) {
            return true;
        }

        if ($prefix === '' || ! ctype_digit($prefix)) {
            return false;
        }

        $prefixLength = (int) $prefix;
        $maxPrefixLength = filter_var($ipAddress, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 128 : 32;

        return $prefixLength >= 1 && $prefixLength <= $maxPrefixLength;
    }

    private static function nullableStringEnv(string $key): ?string
    {
        $value = env($key);
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    private static function booleanEnv(string $key, bool $default): bool
    {
        $value = env($key);
        if ($value === null) {
            return $default;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return $parsed ?? $default;
    }

    /**
     * @return array<int, string>
     */
    private static function parseTrustedHosts(?string $rawValue): array
    {
        $raw = trim((string) $rawValue);
        if ($raw === '') {
            return [];
        }

        $items = preg_split('/[\s,]+/', $raw) ?: [];
        $hosts = [];
        foreach ($items as $item) {
            $normalized = strtolower(trim($item));
            if (self::isValidHostName($normalized)) {
                $hosts[] = $normalized;
            }
        }

        return array_values(array_unique($hosts));
    }

    private static function isValidHostName(string $host): bool
    {
        return $host !== ''
            && strlen($host) <= 253
            && preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*$/', $host) === 1;
    }
}
