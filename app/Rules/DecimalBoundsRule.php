<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

final class DecimalBoundsRule implements ValidationRule
{
    private const MAX_SCIENTIFIC_EXPONENT = 20;

    public function __construct(
        private readonly string $min,
        private readonly string $max,
        private readonly ?string $minMessage = null,
        private readonly ?string $maxMessage = null,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $parsed = $this->parseDecimal($value);
        if ($parsed === null) {
            $fail('Format angka :attribute tidak valid.');

            return;
        }

        $minParsed = $this->parseDecimal($this->min);
        $maxParsed = $this->parseDecimal($this->max);

        if ($minParsed === null || $maxParsed === null) {
            $fail('Batas validasi :attribute tidak valid.');

            return;
        }

        if ($this->compare($parsed, $minParsed) < 0) {
            $fail($this->minMessage ?? "Nilai :attribute minimal {$this->min}.");

            return;
        }

        if ($this->compare($parsed, $maxParsed) > 0) {
            $fail($this->maxMessage ?? "Nilai :attribute maksimal {$this->max}.");
        }
    }

    /**
     * @return array{sign: int, int: string, frac: string}|null
     */
    private function parseDecimal(mixed $value): ?array
    {
        if (is_bool($value) || (! is_int($value) && ! is_float($value) && ! is_string($value))) {
            return null;
        }

        if (is_float($value) && (! is_finite($value))) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        if (preg_match('/^([+-]?)(?:(\d+)(?:\.(\d*))?|\.(\d+))(?:[eE]([+-]?\d+))?$/', $raw, $matches) !== 1) {
            return null;
        }

        $sign = ($matches[1] ?? '') === '-' ? -1 : 1;
        $intPart = $matches[2] !== '' ? $matches[2] : '0';
        $fracPart = ($matches[3] ?? '') !== '' ? $matches[3] : ($matches[4] ?? '');
        $exponentRaw = $matches[5] ?? '';
        $exponent = $exponentRaw !== '' ? (int) $exponentRaw : 0;

        if (abs($exponent) > self::MAX_SCIENTIFIC_EXPONENT) {
            return null;
        }

        $digits = $intPart.$fracPart;
        $decimalPos = strlen($intPart) + $exponent;

        if ($decimalPos <= 0) {
            $shiftedInt = '0';
            $shiftedFrac = str_repeat('0', -$decimalPos).$digits;
        } elseif ($decimalPos >= strlen($digits)) {
            $shiftedInt = $digits.str_repeat('0', $decimalPos - strlen($digits));
            $shiftedFrac = '';
        } else {
            $shiftedInt = substr($digits, 0, $decimalPos);
            $shiftedFrac = substr($digits, $decimalPos);
        }

        $normalizedInt = ltrim($shiftedInt, '0');
        $normalizedInt = $normalizedInt === '' ? '0' : $normalizedInt;
        $normalizedFrac = rtrim($shiftedFrac, '0');

        if ($normalizedInt === '0' && $normalizedFrac === '') {
            $sign = 1;
        }

        return [
            'sign' => $sign,
            'int' => $normalizedInt,
            'frac' => $normalizedFrac,
        ];
    }

    /**
     * @param  array{sign: int, int: string, frac: string}  $left
     * @param  array{sign: int, int: string, frac: string}  $right
     */
    private function compare(array $left, array $right): int
    {
        if ($left['sign'] !== $right['sign']) {
            return $left['sign'] <=> $right['sign'];
        }

        $magnitudeCmp = $this->compareMagnitude($left, $right);

        return $left['sign'] === 1 ? $magnitudeCmp : -$magnitudeCmp;
    }

    /**
     * @param  array{sign: int, int: string, frac: string}  $left
     * @param  array{sign: int, int: string, frac: string}  $right
     */
    private function compareMagnitude(array $left, array $right): int
    {
        $intLenCmp = strlen($left['int']) <=> strlen($right['int']);
        if ($intLenCmp !== 0) {
            return $intLenCmp;
        }

        $intCmp = strcmp($left['int'], $right['int']);
        if ($intCmp !== 0) {
            return $intCmp;
        }

        $maxFracLen = max(strlen($left['frac']), strlen($right['frac']));
        $leftFrac = str_pad($left['frac'], $maxFracLen, '0');
        $rightFrac = str_pad($right['frac'], $maxFracLen, '0');

        return strcmp($leftFrac, $rightFrac);
    }
}
