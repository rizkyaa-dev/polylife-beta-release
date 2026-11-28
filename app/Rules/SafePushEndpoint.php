<?php

namespace App\Rules;

use App\Support\Security\PushEndpointValidator;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\ValidationException;

class SafePushEndpoint implements ValidationRule
{
    public function __construct(private readonly ?PushEndpointValidator $validator = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('Endpoint subscription tidak valid.');

            return;
        }

        $validator = $this->validator ?? app(PushEndpointValidator::class);

        try {
            $validator->assertSafeWithDns($value);
        } catch (ValidationException $exception) {
            $message = $exception->errors()['endpoint'][0] ?? 'Endpoint subscription tidak valid.';
            $fail($message);
        }
    }
}
