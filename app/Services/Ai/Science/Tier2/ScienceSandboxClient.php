<?php

namespace App\Services\Ai\Science\Tier2;

use App\Services\Ai\Science\Contracts\ScienceExecutionResult;
use App\Services\Ai\Science\Contracts\ScienceExecutionTier;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

/**
 * HTTP client adapter for the isolated Tier 2 Python scientific sandbox service.
 * Never executes Python on the Laravel host directly.
 */
final class ScienceSandboxClient
{
    public function __construct(
        private readonly ScienceSandboxContract $contract,
    ) {}

    public function isEnabled(): bool
    {
        $url = trim((string) config('ai_science.tier2.url', ''));

        return (bool) config('ai_science.tier2.enabled', false) && $url !== '';
    }

    /** @param  array<string, mixed>  $request */
    public function execute(array $request): ScienceExecutionResult
    {
        if (! $this->isEnabled()) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                error: 'Tier 2 scientific sandbox is disabled.',
            );
        }

        try {
            $payload = $this->contract->validateRequest($request);
        } catch (ValidationException $error) {
            return new ScienceExecutionResult(
                status: 'invalid_arguments',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                error: $error->getMessage(),
            );
        }

        $baseUrl = rtrim((string) config('ai_science.tier2.url', ''), '/');
        $token = (string) (config('ai_science.tier2.token') ?? '');
        $timeout = max(2, (int) ($payload['timeout_seconds'] ?? 30) + 5);
        $connectTimeout = max(1, min(10, (int) config('ai_science.tier2.connect_timeout_seconds', 3)));
        $retryOnBusy = (bool) config('ai_science.tier2.retry_on_busy', true);
        $busyDelayMs = max(0, min(1500, (int) config('ai_science.tier2.busy_retry_delay_ms', 350)));
        $verifyTls = (bool) config('ai_science.tier2.verify_tls', true);

        $headers = [];
        if ($token !== '') {
            $headers['X-Sandbox-Token'] = $token;
        }
        $requestId = $this->correlationRequestId();
        if ($requestId !== null) {
            $headers['X-Request-Id'] = $requestId;
        }

        $wirePayload = $payload;
        if (($wirePayload['inputs'] ?? []) === []) {
            $wirePayload['inputs'] = (object) [];
        }

        $maxAttempts = $retryOnBusy ? 2 : 1;
        $response = null;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $http = Http::connectTimeout($connectTimeout)
                    ->timeout($timeout)
                    ->acceptJson()
                    ->asJson()
                    ->withOptions(['verify' => $verifyTls]);

                if ($headers !== []) {
                    $http = $http->withHeaders($headers);
                }

                $response = $http->post("{$baseUrl}/execute", $wirePayload);
            } catch (ConnectionException) {
                return new ScienceExecutionResult(
                    status: 'unsupported',
                    tier: ScienceExecutionTier::Tier2Sandbox,
                    verificationStatus: 'none',
                    execution: ['requested_runner' => 'server_sandbox'],
                    error: 'Scientific sandbox service is unreachable; no local host execution was performed.',
                );
            }

            if (in_array($response->status(), [429, 503], true) && $attempt < $maxAttempts) {
                $delayMs = $this->boundedRetryDelayMs($response->header('Retry-After'), $busyDelayMs);
                if ($delayMs > 0) {
                    usleep($delayMs * 1000);
                }

                continue;
            }

            break;
        }

        if ($response === null || ! $response->successful()) {
            $httpStatus = $response?->status() ?? 0;
            $isBusy = in_array($httpStatus, [429, 503], true);

            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                execution: array_filter([
                    'requested_runner' => 'server_sandbox',
                    'http_status' => $httpStatus,
                    'retryable' => $isBusy ? true : null,
                    'sandbox_busy' => $isBusy ? true : null,
                ], static fn ($value) => $value !== null),
                error: $isBusy
                    ? 'Scientific sandbox is temporarily busy; retry shortly.'
                    : 'Scientific sandbox rejected or failed the request.',
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                error: 'Scientific sandbox returned an invalid JSON response.',
            );
        }

        try {
            $data = $this->contract->validateResponse($json);
        } catch (ValidationException $error) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                error: $error->getMessage(),
            );
        }

        if ($data['status'] !== 'computed') {
            return new ScienceExecutionResult(
                status: $data['status'] === 'timeout' ? 'unsupported' : 'invalid_arguments',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                execution: [
                    'requested_runner' => 'server_sandbox',
                    'sandbox_status' => $data['status'],
                    'duration_ms' => $data['duration_ms'] ?? null,
                ],
                error: $data['error'] ?? "Sandbox execution ended with status: {$data['status']}.",
            );
        }

        $executionMeta = [
            'requested_runner' => 'server_sandbox',
            'authoritative_runner' => 'server_sandbox',
            'backend_version' => $data['backend_version'] ?? ScienceSandboxContract::VERSION,
            'duration_ms' => $data['duration_ms'] ?? null,
            'units' => $data['units'] ?? [],
        ];
        $sandboxEngine = trim((string) $response->header('X-Sandbox-Engine'));
        if ($sandboxEngine !== '') {
            $executionMeta['sandbox_engine'] = $sandboxEngine;
        }
        $sandboxCache = trim((string) $response->header('X-Sandbox-Cache'));
        if ($sandboxCache !== '') {
            $executionMeta['sandbox_cache'] = $sandboxCache;
        }

        return new ScienceExecutionResult(
            status: 'computed',
            tier: ScienceExecutionTier::Tier2Sandbox,
            verificationStatus: 'server_sandbox_executed',
            values: $data['values'] ?? [],
            checks: $data['checks'] ?? [],
            artifacts: $data['artifacts'] ?? [],
            limitations: 'Executed inside isolated server Python sandbox; numerical integrity is server-executed, while physical model formulation remains unverified.',
            execution: $executionMeta,
        );
    }

    private function correlationRequestId(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }
        $candidate = trim((string) request()->headers->get('X-Request-Id', ''));
        if ($candidate === '' || ! preg_match('/^[A-Za-z0-9._:-]{1,128}$/', $candidate)) {
            return null;
        }

        return $candidate;
    }

    private function boundedRetryDelayMs(?string $retryAfterHeader, int $defaultDelayMs): int
    {
        if ($defaultDelayMs <= 0) {
            return 0;
        }
        $delayMs = $defaultDelayMs;
        if ($retryAfterHeader !== null && is_numeric(trim($retryAfterHeader))) {
            $headerMs = (int) round(((float) trim($retryAfterHeader)) * 1000);
            if ($headerMs > 0) {
                $delayMs = min($headerMs, $defaultDelayMs);
            }
        }
        $jitter = random_int(0, max(1, (int) round($delayMs * 0.2)));

        return min(1500, $delayMs + $jitter);
    }
}
