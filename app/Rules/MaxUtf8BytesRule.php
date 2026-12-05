<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class MaxUtf8BytesRule implements ValidationRule
{
    public function __construct(
        private readonly int $maxBytes,
        private readonly ?string $message = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (strlen($value) > $this->maxBytes) {
            $fail($this->message ?? "Ukuran teks :attribute melebihi batas maksimal {$this->maxBytes} byte.");
        }
    }
}
