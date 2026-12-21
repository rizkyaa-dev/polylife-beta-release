<?php

namespace App\Services\Ai\Science\Tier0;

use App\Services\Ai\Science\Contracts\ScienceExecutionResult;
use App\Services\Ai\Science\Contracts\ScienceExecutionTier;
use InvalidArgumentException;

/** Pure-PHP Tier 0 entry point for fast, zero-dependency scientific expressions & unit conversion. */
final class Tier0ExpressionRunner
{
    public function __construct(
        private readonly UnitRegistry $units,
    ) {}

    public function isEnabled(): bool
    {
        return (bool) config('ai_science.tier0.enabled', false);
    }

    /**
     * @param  array<string, int|float|string>  $variables
     */
    public function evaluate(string $expression, array $variables = [], ?string $targetUnit = null, string $outputKey = 'value'): ScienceExecutionResult
    {
        if (! $this->isEnabled()) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier0Expression,
                verificationStatus: 'none',
                error: 'Tier 0 expression engine is disabled.',
            );
        }

        $parser = new ExpressionParser(
            units: $this->units,
            maxLength: (int) config('ai_science.tier0.max_expression_length', 512),
            maxDepth: (int) config('ai_science.tier0.max_depth', 24),
            maxNodes: (int) config('ai_science.tier0.max_nodes', 256),
        );
        $evaluator = new ExpressionEvaluator(
            units: $this->units,
            maxFactorial: (int) config('ai_science.tier0.max_factorial', 170),
        );

        try {
            $parsed = $parser->parse($expression);
            $effectiveTarget = $targetUnit ?? $parsed['target_unit'];
            $result = $evaluator->evaluate($parsed['ast'], $variables, $effectiveTarget);
            $unit = $result->unitString();
            $dimension = $result->dimension->formatSi();

            return new ScienceExecutionResult(
                status: 'computed',
                tier: ScienceExecutionTier::Tier0Expression,
                verificationStatus: 'server_evaluated_expression',
                values: [$outputKey => $result->siValue],
                unit: $unit,
                dimension: $dimension,
                checks: [[
                    'name' => 'dimensional_consistency',
                    'passed' => true,
                    'residual' => 0.0,
                ]],
                limitations: 'Deterministic float64 expression evaluation with SI dimensional checks; physical model formulation remains unverified.',
                execution: [
                    'requested_runner' => 'server_tier0',
                    'authoritative_runner' => 'server_tier0',
                    'expression' => $expression,
                ],
            );
        } catch (InvalidArgumentException $error) {
            $message = $error->getMessage();
            if ((bool) config('ai_science.tier2.enabled', false)) {
                $message .= ' Hint: Tier 0 supports only a single scalar/unit expression (no = or ;); use python_code for multi-step, symbolic, or dimensionless-to-unit calculations.';
            }

            return new ScienceExecutionResult(
                status: 'invalid_arguments',
                tier: ScienceExecutionTier::Tier0Expression,
                verificationStatus: 'none',
                error: $message,
                execution: ['requested_runner' => 'server_tier0'],
            );
        }
    }
}
