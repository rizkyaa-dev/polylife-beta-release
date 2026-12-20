<?php

namespace App\Services\Ai\Science\Tier0;

use InvalidArgumentException;

/** Immutable physical quantity normalized internally to SI base units. */
final readonly class Quantity
{
    public function __construct(
        public float $siValue,
        public DimensionVector $dimension,
        public ?string $displayUnit = null,
    ) {
        if (! is_finite($this->siValue)) {
            throw new InvalidArgumentException('Quantity value must be finite.');
        }
    }

    public static function scalar(float $value): self
    {
        return new self($value, DimensionVector::dimensionless());
    }

    public function add(self $other): self
    {
        if (! $this->dimension->equals($other->dimension)) {
            throw new InvalidArgumentException(sprintf(
                'Incompatible dimensions for addition: %s vs %s.',
                $this->dimension->formatSi(),
                $other->dimension->formatSi()
            ));
        }

        return new self($this->siValue + $other->siValue, $this->dimension);
    }

    public function sub(self $other): self
    {
        if (! $this->dimension->equals($other->dimension)) {
            throw new InvalidArgumentException(sprintf(
                'Incompatible dimensions for subtraction: %s vs %s.',
                $this->dimension->formatSi(),
                $other->dimension->formatSi()
            ));
        }

        return new self($this->siValue - $other->siValue, $this->dimension);
    }

    public function mul(self $other): self
    {
        return new self($this->siValue * $other->siValue, $this->dimension->add($other->dimension));
    }

    public function div(self $other): self
    {
        if ($other->siValue == 0.0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        return new self($this->siValue / $other->siValue, $this->dimension->sub($other->dimension));
    }

    public function pow(self $exponent): self
    {
        if (! $exponent->dimension->isDimensionless()) {
            throw new InvalidArgumentException('Exponent must be dimensionless.');
        }
        $exp = $exponent->siValue;
        $result = $this->siValue ** $exp;
        if (! is_finite($result)) {
            throw new InvalidArgumentException('Exponentiation produced a non-finite value.');
        }

        return new self($result, $this->dimension->scale($exp));
    }

    public function neg(): self
    {
        return new self(-$this->siValue, $this->dimension);
    }

    public function requireDimensionless(string $operation): float
    {
        if (! $this->dimension->isDimensionless()) {
            throw new InvalidArgumentException(sprintf(
                '%s requires a dimensionless argument, got %s.',
                $operation,
                $this->dimension->formatSi()
            ));
        }

        return $this->siValue;
    }

    public function unitString(): string
    {
        return $this->displayUnit ?? $this->dimension->formatSi();
    }
}
