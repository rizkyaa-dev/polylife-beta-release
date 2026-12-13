<?php

namespace App\Http\Middleware;

use App\Support\Security\ProxyTrustSettings;
use Illuminate\Http\Middleware\TrustProxies as BaseTrustProxies;
use Illuminate\Http\Request;

class TrustProxies extends BaseTrustProxies
{
    /**
     * @return array<int, string>
     */
    protected function proxies(): array
    {
        if (static::$alwaysTrustProxies !== null) {
            return is_array(static::$alwaysTrustProxies)
                ? ProxyTrustSettings::sanitizeTrustedProxies(static::$alwaysTrustProxies)
                : ProxyTrustSettings::parseTrustedProxies((string) static::$alwaysTrustProxies);
        }

        $configured = config('security.proxy.trusted_proxies', []);

        return is_array($configured)
            ? ProxyTrustSettings::sanitizeTrustedProxies($configured)
            : ProxyTrustSettings::parseTrustedProxies(is_string($configured) ? $configured : null);
    }

    protected function headers(): int
    {
        return static::$alwaysTrustHeaders ?? ProxyTrustSettings::trustedHeaders();
    }

    protected function setTrustedProxyIpAddresses(Request $request): void
    {
        $trustedIps = $this->proxies();
        if ($trustedIps === []) {
            return;
        }

        $this->setTrustedProxyIpAddressesToSpecificIps($request, $trustedIps);
    }
}
