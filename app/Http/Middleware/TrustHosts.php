<?php

namespace App\Http\Middleware;

use App\Support\Security\ProxyTrustSettings;
use Illuminate\Http\Middleware\TrustHosts as BaseTrustHosts;
use Illuminate\Http\Request;

class TrustHosts extends BaseTrustHosts
{
    /**
     * @return array<int, string>
     */
    public function hosts(): array
    {
        if (is_null(static::$alwaysTrust)) {
            return ProxyTrustSettings::trustedHostPatterns();
        }

        return parent::hosts();
    }

    public function handle(Request $request, $next)
    {
        if ($this->shouldSpecifyTrustedHosts()) {
            $hosts = array_filter($this->hosts());

            $remoteAddress = trim((string) $request->server->get('REMOTE_ADDR'));
            if (in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
                $hosts[] = '^127\.0\.0\.1$';
                $hosts[] = '^localhost$';
                $hosts[] = '^\[::1\]$';
            }

            Request::setTrustedHosts(array_values(array_unique($hosts)));
        } else {
            Request::setTrustedHosts([]);
        }

        return $next($request);
    }

    protected function shouldSpecifyTrustedHosts(): bool
    {
        $override = config('security.proxy.enforce_trusted_hosts');
        if (is_bool($override)) {
            return $override;
        }

        return parent::shouldSpecifyTrustedHosts();
    }
}
