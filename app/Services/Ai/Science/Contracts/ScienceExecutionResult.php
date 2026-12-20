<?php

namespace App\Services\Ai\Science\Contracts;

final readonly class ScienceExecutionResult
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<int, array<string, mixed>>  $checks
     * @param  array<int, array<string, mixed>>  $artifacts
     * @param  array<string, mixed>  $execution
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $status,
        public ScienceExecutionTier $tier,
        public string $verificationStatus,
        public array $values = [],
        public ?string $unit = null,
        public ?string $dimension = null,
        public array $checks = [],
        public array $artifacts = [],
        public string $limitations = '',
        public array $execution = [],
        public array $metadata = [],
        public ?string $error = null,
    ) {}

    /** @return array<string, mixed> */
    public function toToolPayload(): array
    {
        $isSuccess = in_array($this->status, ['computed', 'client_computed'], true);

        return [
            'status' => $this->status,
            'tier' => $this->tier->value,
            'version' => ScienceRuntime::version(),
            'model_verification' => $this->status === 'computed' ? 'server_executed' : 'unverified',
            'result' => $isSuccess ? [
                'status' => $this->status,
                'values' => $this->values,
                ...($this->unit !== null ? ['unit' => $this->unit] : []),
                ...($this->dimension !== null ? ['dimension' => $this->dimension] : []),
                'reported_checks' => $this->checks,
                ...($this->artifacts !== [] ? ['artifacts' => $this->artifacts] : []),
                'verification' => ['status' => $this->verificationStatus],
                'limitations' => $this->limitations,
            ] : null,
            'execution' => array_merge([
                'tier' => $this->tier->value,
                'verification_method' => $this->verificationStatus,
            ], $this->execution),
            ...($this->error !== null ? ['error' => $this->error] : []),
            ...($this->metadata !== [] ? ['metadata' => $this->metadata] : []),
        ];
    }
}
