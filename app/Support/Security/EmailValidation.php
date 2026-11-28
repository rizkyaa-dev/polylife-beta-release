<?php

namespace App\Support\Security;

final class EmailValidation
{
    /**
     * Reject CR, LF, NUL, and ASCII control characters even inside RFC quoted-strings,
     * layered over RFC + PHP FILTER_VALIDATE_EMAIL checking without blocking reserved test TLDs.
     *
     * @param  array<int, mixed>  $extraRules
     * @return array<int, mixed>
     */
    public static function rules(bool $lowercase = false, array $extraRules = []): array
    {
        $rules = ['required', 'string'];

        if ($lowercase) {
            $rules[] = 'lowercase';
        }

        $rules[] = 'email:rfc,filter';
        $rules[] = 'not_regex:/[\r\n\x00-\x1f\x7f]/';
        $rules[] = 'max:255';

        return array_merge($rules, $extraRules);
    }
}
