<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RequestCorrelationMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = trim((string) $request->header('X-Request-Id', ''));
        $requestId = ($incoming !== '' && strlen($incoming) <= 64 && preg_match('/^[A-Za-z0-9._-]+$/', $incoming) === 1)
            ? $incoming
            : (string) Str::uuid();

        $request->attributes->set('request_id', $requestId);
        Context::add([
            'request_id' => $requestId,
        ]);

        $startedAt = hrtime(true);

        /** @var Response $response */
        $response = $next($request);

        $durationMs = (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $response->headers->set('X-Request-Id', $requestId);
        $response->headers->set('X-Response-Time-Ms', (string) $durationMs);

        if ($request->path() !== 'up' && ($durationMs >= 1000 || $response->getStatusCode() >= 500)) {
            $level = $response->getStatusCode() >= 500 ? 'error' : 'warning';
            Log::log($level, 'http.request.slow_or_failed', [
                'request_id' => $requestId,
                'method' => $request->method(),
                'path' => '/'.$request->path(),
                'status' => $response->getStatusCode(),
                'duration_ms' => $durationMs,
                'user_id' => $request->user()?->id,
            ]);
        }

        return $response;
    }
}
