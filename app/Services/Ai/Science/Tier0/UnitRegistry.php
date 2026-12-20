<?php

namespace App\Services\Ai\Science\Tier0;

use InvalidArgumentException;

/**
 * Extensible SI & compound unit registry with prefix resolution and affine temperature handling.
 * Supports expressions like "m/s", "kg*m/s^2", "kJ/(mol*K)", "MPa", "cm^-3", "degC", "degF".
 */
final class UnitRegistry
{
    /** @var array<string, array{scale: float, offset: float, dim: array<int, int|float>, prefixable: bool}> */
    private const BASE_UNITS = [
        // SI base
        'g' => ['scale' => 1e-3, 'offset' => 0.0, 'dim' => [1, 0, 0, 0, 0, 0, 0], 'prefixable' => true],
        'm' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 1, 0, 0, 0, 0, 0], 'prefixable' => true],
        's' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 1, 0, 0, 0, 0], 'prefixable' => true],
        'A' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 1, 0, 0, 0], 'prefixable' => true],
        'K' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 1, 0, 0], 'prefixable' => true],
        'mol' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 1, 0], 'prefixable' => true],
        'cd' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 0, 1], 'prefixable' => true],
        // Derived SI
        'Hz' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, -1, 0, 0, 0, 0], 'prefixable' => true],
        'N' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 1, -2, 0, 0, 0, 0], 'prefixable' => true],
        'Pa' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, -1, -2, 0, 0, 0, 0], 'prefixable' => true],
        'J' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 2, -2, 0, 0, 0, 0], 'prefixable' => true],
        'W' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 2, -3, 0, 0, 0, 0], 'prefixable' => true],
        'C' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 1, 1, 0, 0, 0], 'prefixable' => true],
        'V' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 2, -3, -1, 0, 0, 0], 'prefixable' => true],
        'F' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [-1, -2, 4, 2, 0, 0, 0], 'prefixable' => true],
        'ohm' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 2, -3, -2, 0, 0, 0], 'prefixable' => true],
        'S' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [-1, -2, 3, 2, 0, 0, 0], 'prefixable' => true],
        'Wb' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 2, -2, -1, 0, 0, 0], 'prefixable' => true],
        'T' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 0, -2, -1, 0, 0, 0], 'prefixable' => true],
        'H' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [1, 2, -2, -2, 0, 0, 0], 'prefixable' => true],
        'rad' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 0, 0], 'prefixable' => true],
        'sr' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 0, 0], 'prefixable' => false],
        'B' => ['scale' => 1.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 0, 0], 'prefixable' => true],
        // Common non-SI / engineering units
        'L' => ['scale' => 1e-3, 'offset' => 0.0, 'dim' => [0, 3, 0, 0, 0, 0, 0], 'prefixable' => true],
        'l' => ['scale' => 1e-3, 'offset' => 0.0, 'dim' => [0, 3, 0, 0, 0, 0, 0], 'prefixable' => true],
        'eV' => ['scale' => 1.602176634e-19, 'offset' => 0.0, 'dim' => [1, 2, -2, 0, 0, 0, 0], 'prefixable' => true],
        'cal' => ['scale' => 4.184, 'offset' => 0.0, 'dim' => [1, 2, -2, 0, 0, 0, 0], 'prefixable' => true],
        'bar' => ['scale' => 1e5, 'offset' => 0.0, 'dim' => [1, -1, -2, 0, 0, 0, 0], 'prefixable' => true],
        'atm' => ['scale' => 101325.0, 'offset' => 0.0, 'dim' => [1, -1, -2, 0, 0, 0, 0], 'prefixable' => false],
        'mmHg' => ['scale' => 133.322387415, 'offset' => 0.0, 'dim' => [1, -1, -2, 0, 0, 0, 0], 'prefixable' => false],
        'torr' => ['scale' => 133.322368421, 'offset' => 0.0, 'dim' => [1, -1, -2, 0, 0, 0, 0], 'prefixable' => false],
        'psi' => ['scale' => 6894.757293168, 'offset' => 0.0, 'dim' => [1, -1, -2, 0, 0, 0, 0], 'prefixable' => false],
        'min' => ['scale' => 60.0, 'offset' => 0.0, 'dim' => [0, 0, 1, 0, 0, 0, 0], 'prefixable' => false],
        'h' => ['scale' => 3600.0, 'offset' => 0.0, 'dim' => [0, 0, 1, 0, 0, 0, 0], 'prefixable' => false],
        'hr' => ['scale' => 3600.0, 'offset' => 0.0, 'dim' => [0, 0, 1, 0, 0, 0, 0], 'prefixable' => false],
        'day' => ['scale' => 86400.0, 'offset' => 0.0, 'dim' => [0, 0, 1, 0, 0, 0, 0], 'prefixable' => false],
        't' => ['scale' => 1000.0, 'offset' => 0.0, 'dim' => [1, 0, 0, 0, 0, 0, 0], 'prefixable' => false],
        'lb' => ['scale' => 0.45359237, 'offset' => 0.0, 'dim' => [1, 0, 0, 0, 0, 0, 0], 'prefixable' => false],
        'in' => ['scale' => 0.0254, 'offset' => 0.0, 'dim' => [0, 1, 0, 0, 0, 0, 0], 'prefixable' => false],
        'ft' => ['scale' => 0.3048, 'offset' => 0.0, 'dim' => [0, 1, 0, 0, 0, 0, 0], 'prefixable' => false],
        'mi' => ['scale' => 1609.344, 'offset' => 0.0, 'dim' => [0, 1, 0, 0, 0, 0, 0], 'prefixable' => false],
        'deg' => ['scale' => M_PI / 180.0, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 0, 0], 'prefixable' => false],
        'percent' => ['scale' => 0.01, 'offset' => 0.0, 'dim' => [0, 0, 0, 0, 0, 0, 0], 'prefixable' => false],
        'Wh' => ['scale' => 3600.0, 'offset' => 0.0, 'dim' => [1, 2, -2, 0, 0, 0, 0], 'prefixable' => true],
        'TNT' => ['scale' => 4.184e9, 'offset' => 0.0, 'dim' => [1, 2, -2, 0, 0, 0, 0], 'prefixable' => true],
        // Affine temperature units (only allowed standalone)
        'degC' => ['scale' => 1.0, 'offset' => 273.15, 'dim' => [0, 0, 0, 0, 1, 0, 0], 'prefixable' => false],
        'degF' => ['scale' => 5.0 / 9.0, 'offset' => 273.15 - (32.0 * 5.0 / 9.0), 'dim' => [0, 0, 0, 0, 1, 0, 0], 'prefixable' => false],
    ];

    /** @var array<string, float> */
    private const SI_PREFIXES = [
        'da' => 1e1,
        'Y' => 1e24, 'Z' => 1e21, 'E' => 1e18, 'P' => 1e15, 'T' => 1e12,
        'G' => 1e9, 'M' => 1e6, 'k' => 1e3, 'h' => 1e2,
        'd' => 1e-1, 'c' => 1e-2, 'm' => 1e-3, 'u' => 1e-6, 'μ' => 1e-6,
        'n' => 1e-9, 'p' => 1e-12, 'f' => 1e-15, 'a' => 1e-18,
    ];

    public function isKnownUnitExpression(string $unit): bool
    {
        try {
            $this->parseUnit($unit);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function toQuantity(float $value, string $unit): Quantity
    {
        $parsed = $this->parseUnit($unit);
        $siValue = $value * $parsed['scale'] + $parsed['offset'];

        return new Quantity($siValue, $parsed['dim'], trim($unit));
    }

    public function convert(Quantity $quantity, string $targetUnit): Quantity
    {
        $target = $this->parseUnit($targetUnit);
        if (! $quantity->dimension->equals($target['dim'])) {
            throw new InvalidArgumentException(sprintf(
                'Cannot convert %s to %s (incompatible dimensions).',
                $quantity->dimension->formatSi(),
                $targetUnit
            ));
        }
        $converted = ($quantity->siValue - $target['offset']) / $target['scale'];

        return new Quantity($converted, $target['dim'], trim($targetUnit));
    }

    /** @return array{scale: float, offset: float, dim: DimensionVector} */
    public function parseUnit(string $raw): array
    {
        $unit = trim(str_replace(['·', '⋅', 'Ω'], ['*', '*', 'ohm'], $raw));
        if ($unit === '' || $unit === '1') {
            return ['scale' => 1.0, 'offset' => 0.0, 'dim' => DimensionVector::dimensionless()];
        }

        // Handle standalone affine temperature units explicitly.
        if (isset(self::BASE_UNITS[$unit]) && self::BASE_UNITS[$unit]['offset'] !== 0.0) {
            $def = self::BASE_UNITS[$unit];

            return ['scale' => $def['scale'], 'offset' => $def['offset'], 'dim' => new DimensionVector($def['dim'])];
        }

        $pos = 0;
        $len = strlen($unit);
        $result = $this->parseProduct($unit, $pos, $len);
        if ($pos !== $len) {
            throw new InvalidArgumentException("Invalid unit expression: {$raw}");
        }

        return $result;
    }

    /** @return array{scale: float, offset: float, dim: DimensionVector} */
    private function parseProduct(string $unit, int &$pos, int $len): array
    {
        $scale = 1.0;
        $dim = DimensionVector::dimensionless();
        $first = true;

        while ($pos < $len) {
            $op = '*';
            if (! $first) {
                $ch = $unit[$pos];
                if ($ch === '*' || $ch === '/') {
                    $op = $ch;
                    $pos++;
                } elseif ($ch === ')') {
                    break;
                } else {
                    throw new InvalidArgumentException("Unexpected token in unit expression: {$unit}");
                }
            }
            $first = false;

            $factor = $this->parsePower($unit, $pos, $len);
            if ($op === '*') {
                $scale *= $factor['scale'];
                $dim = $dim->add($factor['dim']);
            } else {
                $scale /= $factor['scale'];
                $dim = $dim->sub($factor['dim']);
            }
        }

        return ['scale' => $scale, 'offset' => 0.0, 'dim' => $dim];
    }

    /** @return array{scale: float, offset: float, dim: DimensionVector} */
    private function parsePower(string $unit, int &$pos, int $len): array
    {
        if ($pos >= $len) {
            throw new InvalidArgumentException("Unexpected end of unit expression: {$unit}");
        }

        if ($unit[$pos] === '(') {
            $pos++;
            $inner = $this->parseProduct($unit, $pos, $len);
            if ($pos >= $len || $unit[$pos] !== ')') {
                throw new InvalidArgumentException("Unclosed parenthesis in unit expression: {$unit}");
            }
            $pos++;
        } else {
            if (! preg_match('/[A-Za-zμ]+/u', $unit, $match, 0, $pos) || strpos($unit, $match[0], $pos) !== $pos) {
                throw new InvalidArgumentException("Expected unit symbol in: {$unit}");
            }
            $symbol = $match[0];
            $pos += strlen($symbol);
            $atom = $this->resolveAtom($symbol);
            if ($atom['offset'] !== 0.0) {
                throw new InvalidArgumentException("Affine unit '{$symbol}' cannot be used in compound units.");
            }
            $inner = ['scale' => $atom['scale'], 'offset' => 0.0, 'dim' => $atom['dim']];
        }

        $exp = 1.0;
        if ($pos < $len && $unit[$pos] === '^') {
            $pos++;
            if (! preg_match('/[+-]?\d+(?:\.\d+)?/', $unit, $expMatch, 0, $pos) || strpos($unit, $expMatch[0], $pos) !== $pos) {
                throw new InvalidArgumentException("Invalid unit exponent in: {$unit}");
            }
            $exp = (float) $expMatch[0];
            $pos += strlen($expMatch[0]);
        }

        return [
            'scale' => $inner['scale'] ** $exp,
            'offset' => 0.0,
            'dim' => $inner['dim']->scale($exp),
        ];
    }

    /** @return array{scale: float, offset: float, dim: DimensionVector} */
    private function resolveAtom(string $symbol): array
    {
        if (isset(self::BASE_UNITS[$symbol])) {
            $def = self::BASE_UNITS[$symbol];

            return ['scale' => $def['scale'], 'offset' => $def['offset'], 'dim' => new DimensionVector($def['dim'])];
        }

        foreach (self::SI_PREFIXES as $prefix => $multiplier) {
            if (str_starts_with($symbol, $prefix)) {
                $base = substr($symbol, strlen($prefix));
                if ($base !== '' && isset(self::BASE_UNITS[$base]) && self::BASE_UNITS[$base]['prefixable']) {
                    $def = self::BASE_UNITS[$base];

                    return [
                        'scale' => $def['scale'] * $multiplier,
                        'offset' => 0.0,
                        'dim' => new DimensionVector($def['dim']),
                    ];
                }
            }
        }

        throw new InvalidArgumentException("Unknown unit symbol: {$symbol}");
    }
}
