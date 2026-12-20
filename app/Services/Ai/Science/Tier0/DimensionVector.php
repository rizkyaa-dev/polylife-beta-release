<?php

namespace App\Services\Ai\Science\Tier0;

use InvalidArgumentException;

/** Immutable SI 7-base dimension exponent vector [M, L, T, I, Theta, N, J]. */
final readonly class DimensionVector
{
    /** @var list<string> */
    public const SYMBOLS = ['kg', 'm', 's', 'A', 'K', 'mol', 'cd'];

    /** @var array<int, float> */
    public array $exponents;

    /** @param  array<int, int|float>  $exponents */
    public function __construct(array $exponents = [0, 0, 0, 0, 0, 0, 0])
    {
        if (count($exponents) !== 7) {
            throw new InvalidArgumentException('Dimension vector must have exactly 7 SI exponents.');
        }

        $normalized = [];
        foreach (array_values($exponents) as $value) {
            $float = (float) $value;
            if (! is_finite($float)) {
                throw new InvalidArgumentException('Dimension exponents must be finite.');
            }
            $normalized[] = abs($float) < 1e-12 ? 0.0 : $float;
        }
        $this->exponents = $normalized;
    }

    public static function dimensionless(): self
    {
        return new self([0, 0, 0, 0, 0, 0, 0]);
    }

    public function add(self $other): self
    {
        $result = [];
        for ($i = 0; $i < 7; $i++) {
            $result[] = $this->exponents[$i] + $other->exponents[$i];
        }

        return new self($result);
    }

    public function sub(self $other): self
    {
        $result = [];
        for ($i = 0; $i < 7; $i++) {
            $result[] = $this->exponents[$i] - $other->exponents[$i];
        }

        return new self($result);
    }

    public function scale(float $factor): self
    {
        $result = [];
        for ($i = 0; $i < 7; $i++) {
            $result[] = $this->exponents[$i] * $factor;
        }

        return new self($result);
    }

    public function isDimensionless(): bool
    {
        foreach ($this->exponents as $exp) {
            if (abs($exp) > 1e-9) {
                return false;
            }
        }

        return true;
    }

    public function equals(self $other): bool
    {
        for ($i = 0; $i < 7; $i++) {
            if (abs($this->exponents[$i] - $other->exponents[$i]) > 1e-9) {
                return false;
            }
        }

        return true;
    }

    public function formatSi(): string
    {
        $positive = [];
        $negative = [];
        for ($i = 0; $i < 7; $i++) {
            $exp = $this->exponents[$i];
            if (abs($exp) < 1e-9) {
                continue;
            }
            $symbol = self::SYMBOLS[$i];
            $abs = abs($exp);
            $expLabel = abs($abs - round($abs)) < 1e-9 ? (string) (int) round($abs) : rtrim(rtrim(sprintf('%.4f', $abs), '0'), '.');
            $term = $expLabel === '1' ? $symbol : "{$symbol}^{$expLabel}";
            if ($exp > 0) {
                $positive[] = $term;
            } else {
                $negative[] = $term;
            }
        }

        if ($positive === [] && $negative === []) {
            return '1';
        }
        $num = $positive === [] ? '1' : implode('*', $positive);
        if ($negative === []) {
            return $num;
        }

        return $num.'/'.implode('*', $negative);
    }

    /** @return array<int, float> */
    public function toArray(): array
    {
        return $this->exponents;
    }
}
