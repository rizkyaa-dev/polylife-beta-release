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
        $verifyTls = (bool) config('ai_science.tier2.verify_tls', true);

        try {
            $http = Http::timeout($timeout)
                ->acceptJson()
                ->asJson()
                ->withOptions(['verify' => $verifyTls]);

            if ($token !== '') {
                $http = $http->withHeaders(['X-Sandbox-Token' => $token]);
            }

            $wirePayload = $payload;
            if (($wirePayload['inputs'] ?? []) === []) {
                $wirePayload['inputs'] = (object) [];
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

        if (! $response->successful()) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier2Sandbox,
                verificationStatus: 'none',
                execution: ['requested_runner' => 'server_sandbox', 'http_status' => $response->status()],
                error: 'Scientific sandbox rejected or failed the request.',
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

        return new ScienceExecutionResult(
            status: 'computed',
            tier: ScienceExecutionTier::Tier2Sandbox,
            verificationStatus: 'server_sandbox_executed',
            values: $data['values'] ?? [],
            checks: $data['checks'] ?? [],
            artifacts: $data['artifacts'] ?? [],
            limitations: 'Executed inside isolated server Python sandbox; numerical integrity is server-executed, while physical model formulation remains unverified.',
            execution: [
                'requested_runner' => 'server_sandbox',
                'authoritative_runner' => 'server_sandbox',
                'backend_version' => $data['backend_version'] ?? ScienceSandboxContract::VERSION,
                'duration_ms' => $data['duration_ms'] ?? null,
                'units' => $data['units'] ?? [],
            ],
        );
    }
}
