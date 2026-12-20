<?php

namespace App\Services\Ai\Science\Tier1;

use App\Services\Ai\Science\Contracts\ScienceExecutionResult;
use App\Services\Ai\Science\Contracts\ScienceExecutionTier;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Contract & validator for optional lazy-loaded browser Pyodide execution (Tier 1). */
final class PyodideContract
{
    public const VERSION = 'pyodide-1';

    public function isEnabled(): bool
    {
        return (bool) config('ai_science.tier1.enabled', false)
            && config('ai_science.tier1.engine', 'pyodide') === 'pyodide';
    }

    /** @param  array<string, mixed>  $program
     *  @return array<string, mixed> */
    public function validateProgram(array $program, array $outputNames = []): array
    {
        $maxSource = max(1024, (int) config('ai_science.tier1.max_source_bytes', 24000));
        $maxInput = max(1024, (int) config('ai_science.tier1.max_input_bytes', 16384));

        $validated = Validator::make($program, [
            'source' => ['required', 'string', 'min:1'],
            'inputs' => ['present', 'array'],
            'packages' => ['sometimes', 'array', 'max:8'],
            'packages.*' => ['string', 'in:numpy,scipy,sympy,pint,mpmath,pandas'],
            'checks' => ['required', 'array', 'min:1', 'max:8'],
            'checks.*' => ['string', 'max:200'],
        ])->validate();

        if (strlen($validated['source']) > $maxSource) {
            throw ValidationException::withMessages(['program.source' => 'Pyodide program exceeds configured byte limit.']);
        }
        $encodedInputs = json_encode($validated['inputs'], JSON_THROW_ON_ERROR);
        if (strlen($encodedInputs) > $maxInput) {
            throw ValidationException::withMessages(['program.inputs' => 'Pyodide inputs exceed configured byte limit.']);
        }

        $validated['version'] = self::VERSION;
        $validated['index_url'] = (string) config('ai_science.tier1.pyodide_index_url', '/vendor/pyodide/');
        $validated['timeout_ms'] = max(1000, min(60000, (int) config('ai_science.tier1.timeout_ms', 30000)));
        if ($outputNames !== []) {
            $validated['output_names'] = array_values($outputNames);
        }
        $validated['hash'] = hash('sha256', json_encode($validated, JSON_THROW_ON_ERROR));

        return $validated;
    }

    /**
     * Validate a client-reported Pyodide result envelope without promoting trust.
     *
     * @param  array<string, mixed>  $plan
     * @param  array<string, mixed>|null  $candidate
     */
    public function receipt(array $plan, ?array $candidate, ?string $failure): ScienceExecutionResult
    {
        $maxOutput = max(1024, (int) config('ai_science.tier1.max_output_bytes', 65536));
        $baseExec = [
            'requested_runner' => 'browser_pyodide',
            'reported_runner' => 'pyodide-wasm',
            'authoritative_runner' => null,
            'program_hash' => $plan['program']['hash'] ?? null,
            'client_failure' => $failure,
        ];

        if ($failure !== null || $candidate === null) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier1Pyodide,
                verificationStatus: 'none',
                execution: $baseExec,
                error: $failure ?? 'Pyodide client unavailable.',
            );
        }

        $data = Validator::make($candidate, [
            'values' => ['required', 'array', 'min:1', 'max:64'],
            'units' => ['sometimes', 'array', 'max:64'],
            'checks' => ['present', 'array', 'max:8'],
            'checks.*' => ['array:name,passed,residual'],
            'checks.*.name' => ['required', 'string', 'max:200'],
            'checks.*.passed' => ['required', 'boolean'],
            'checks.*.residual' => ['sometimes', 'numeric'],
            'artifacts' => ['sometimes', 'array', 'max:4'],
        ])->validate();

        if (strlen(json_encode($data, JSON_THROW_ON_ERROR)) > $maxOutput) {
            throw ValidationException::withMessages(['result' => 'Pyodide result exceeds configured byte limit.']);
        }

        if (isset($plan['program']['output_names'])) {
            $actual = array_keys($data['values']);
            $expected = $plan['program']['output_names'];
            sort($actual);
            sort($expected);
            if ($actual !== $expected) {
                throw ValidationException::withMessages(['result.values' => 'Pyodide output names do not match the requested contract.']);
            }
        }

        if ($data['checks'] === [] || array_filter($data['checks'], fn (array $c): bool => ! (bool) $c['passed']) !== []) {
            return new ScienceExecutionResult(
                status: 'unsupported',
                tier: ScienceExecutionTier::Tier1Pyodide,
                verificationStatus: 'none',
                execution: $baseExec + ['reported_check_status' => $data['checks'] === [] ? 'missing' : 'failed'],
                error: 'Pyodide checks missing or failed.',
            );
        }

        return new ScienceExecutionResult(
            status: 'client_computed',
            tier: ScienceExecutionTier::Tier1Pyodide,
            verificationStatus: 'client_reported_only',
            values: $data['values'],
            checks: $data['checks'],
            artifacts: $data['artifacts'] ?? [],
            limitations: 'Executed in browser Pyodide WASM; result and checks are client-reported and not independently verified by the server.',
            execution: $baseExec,
        );
    }
}
