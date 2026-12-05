<?php

namespace App\Rules;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeZone;
use Illuminate\Contracts\Validation\ValidationRule;
use Throwable;

final class AfterWorkspaceNowRule implements ValidationRule
{
    public function __construct(
        private readonly DateTimeZone $timezone,
        private readonly string $format = 'Y-m-d H:i:s'
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            $fail("The {$attribute} must be a date after now.");

            return;
        }

        try {
            $parsed = CarbonImmutable::createFromFormat('!'.$this->format, trim($value), $this->timezone);
        } catch (Throwable) {
            $parsed = false;
        }

        if (! $parsed instanceof CarbonImmutable || $parsed->format($this->format) !== trim($value)) {
            $fail("The {$attribute} must be a date after now.");

            return;
        }

        if (! $parsed->greaterThan(CarbonImmutable::now($this->timezone))) {
            $fail("The {$attribute} must be a date after now.");
        }
    }
}
