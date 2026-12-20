<?php

namespace App\Services\Ai\Science\Tier2;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Contract & bounds validator for isolated server Python scientific sandbox (Tier 2). */
final class ScienceSandboxContract
{
    public const VERSION = 'python-sandbox-1';

    /** @param  array<string, mixed>  $request
     *  @return array<string, mixed> */
    public function validateRequest(array $request): array
    {
        $maxSource = max(1024, (int) config('ai_science.tier2.max_source_bytes', 32000));
        $maxInput = max(1024, (int) config('ai_science.tier2.max_input_bytes', 65536));
        $maxTimeout = max(1, min(120, (int) config('ai_science.tier2.timeout_seconds', 30)));

        $data = Validator::make($request, [
            'code' => ['required', 'string', 'min:1'],
            'inputs' => ['sometimes', 'array'],
            'timeout_seconds' => ['sometimes', 'integer', 'min:1', "max:{$maxTimeout}"],
            'generate_plots' => ['sometimes', 'boolean'],
        ])->validate();

        if (strlen($data['code']) > $maxSource) {
            throw ValidationException::withMessages(['code' => 'Sandbox Python source exceeds configured byte limit.']);
        }
        $inputs = $data['inputs'] ?? [];
        if ($inputs !== [] && array_is_list($inputs)) {
            throw ValidationException::withMessages(['inputs' => 'Sandbox inputs must be a key-value map.']);
        }
        if (strlen(json_encode($inputs, JSON_THROW_ON_ERROR)) > $maxInput) {
            throw ValidationException::withMessages(['inputs' => 'Sandbox inputs exceed configured byte limit.']);
        }

        return [
            'version' => self::VERSION,
            'code' => $data['code'],
            'inputs' => $inputs,
            'timeout_seconds' => (int) ($data['timeout_seconds'] ?? $maxTimeout),
            'generate_plots' => (bool) ($data['generate_plots'] ?? false),
        ];
    }

    /** @param  array<string, mixed>  $response
     *  @return array<string, mixed> */
    public function validateResponse(array $response): array
    {
        $maxOutput = max(4096, (int) config('ai_science.tier2.max_output_bytes', 131072));
        if (strlen(json_encode($response, JSON_THROW_ON_ERROR)) > $maxOutput) {
            throw ValidationException::withMessages(['sandbox_response' => 'Sandbox response exceeds configured byte limit.']);
        }

        return Validator::make($response, [
            'status' => ['required', 'in:computed,error,timeout'],
            'values' => ['sometimes', 'array', 'max:128'],
            'units' => ['sometimes', 'array', 'max:128'],
            'checks' => ['sometimes', 'array', 'max:16'],
            'artifacts' => ['sometimes', 'array', 'max:8'],
            'stdout' => ['sometimes', 'string', 'max:16384'],
            'stderr' => ['sometimes', 'string', 'max:16384'],
            'error' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'duration_ms' => ['sometimes', 'integer', 'min:0'],
            'backend_version' => ['sometimes', 'string', 'max:128'],
        ])->validate();
    }
}
