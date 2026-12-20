<?php

namespace App\Services\Ai\Science\Routing;

use App\Services\Ai\Science\Contracts\ScienceExecutionTier;
use App\Services\Ai\Science\Tier0\Tier0ExpressionRunner;
use App\Services\Ai\Science\Tier1\PyodideContract;
use App\Services\Ai\Science\Tier2\ScienceSandboxClient;

/**
 * Single-hop modular router deciding the optimal scientific compute tier.
 * Avoids double-billing by selecting one tier upfront from enabled policy flags and request shape.
 */
final class ScienceTierRouter
{
    public function __construct(
        private readonly Tier0ExpressionRunner $tier0,
        private readonly PyodideContract $tier1,
        private readonly ScienceSandboxClient $tier2,
    ) {}

    /** @param  array<string, mixed>  $request */
    public function select(array $request, bool $hasClientRunner, bool $clientSupportsPyodide = false): ScienceExecutionTier
    {
        $hasExpression = is_string($request['expression'] ?? null) && trim($request['expression']) !== '';
        $hasPythonCode = is_string($request['python_code'] ?? null) && trim($request['python_code']) !== '';
        $preferTier0 = (bool) config('ai_science.routing.prefer_tier0', true);

        if ($preferTier0 && $hasExpression && ! $hasPythonCode && $this->tier0->isEnabled()) {
            return ScienceExecutionTier::Tier0Expression;
        }

        if ($this->tier2->isEnabled() && ($hasPythonCode || ! $hasClientRunner || ($request['tier_hint'] ?? null) === 'heavy')) {
            return ScienceExecutionTier::Tier2Sandbox;
        }

        if ($this->tier1->isEnabled() && $hasClientRunner && $clientSupportsPyodide) {
            return ScienceExecutionTier::Tier1Pyodide;
        }

        if ((bool) config('ai_science.routing.fallback_to_client_script', true)
            && $hasClientRunner
            && config('services.ai_science_browser_enabled', false)
            && config('services.ai_science_dynamic_enabled', false)) {
            return ScienceExecutionTier::ClientScript;
        }

        if ($this->tier2->isEnabled()) {
            return ScienceExecutionTier::Tier2Sandbox;
        }

        return ScienceExecutionTier::Unsupported;
    }

    /** @return array<string, bool> */
    public function activeCapabilities(): array
    {
        return [
            'tier0_expression' => $this->tier0->isEnabled(),
            'tier1_pyodide' => $this->tier1->isEnabled(),
            'tier2_sandbox' => $this->tier2->isEnabled(),
            'client_script' => (bool) config('services.ai_science_browser_enabled', false)
                && (bool) config('services.ai_science_dynamic_enabled', false),
        ];
    }
}
