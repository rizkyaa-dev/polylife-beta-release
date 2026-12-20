<?php

namespace App\Services\Ai\Science\Tier0;

use InvalidArgumentException;

/** Evaluates bounded AST nodes produced by ExpressionParser with full SI dimensional checking. */
final class ExpressionEvaluator
{
    public function __construct(
        private readonly UnitRegistry $units,
        private readonly int $maxFactorial = 170,
    ) {}

    /** @return array<string, Quantity> */
    private function constants(): array
    {
        return [
            'pi' => Quantity::scalar(M_PI),
            'e' => Quantity::scalar(M_E),
            'c' => new Quantity(299792458.0, new DimensionVector([0, 1, -1, 0, 0, 0, 0]), 'm/s'),
            'G' => new Quantity(6.67430e-11, new DimensionVector([-1, 3, -2, 0, 0, 0, 0]), 'm^3/(kg*s^2)'),
            'h' => new Quantity(6.62607015e-34, new DimensionVector([1, 2, -1, 0, 0, 0, 0]), 'J*s'),
            'hbar' => new Quantity(6.62607015e-34 / (2 * M_PI), new DimensionVector([1, 2, -1, 0, 0, 0, 0]), 'J*s'),
            'k_B' => new Quantity(1.380649e-23, new DimensionVector([1, 2, -2, 0, -1, 0, 0]), 'J/K'),
            'N_A' => new Quantity(6.02214076e23, new DimensionVector([0, 0, 0, 0, 0, -1, 0]), '1/mol'),
            'R' => new Quantity(8.314462618, new DimensionVector([1, 2, -2, 0, -1, -1, 0]), 'J/(mol*K)'),
            'sigma' => new Quantity(5.670374419e-8, new DimensionVector([1, 0, -3, 0, -4, 0, 0]), 'W/(m^2*K^4)'),
            'eps0' => new Quantity(8.8541878128e-12, new DimensionVector([-1, -3, 4, 2, 0, 0, 0]), 'F/m'),
            'mu0' => new Quantity(1.25663706212e-6, new DimensionVector([1, 1, -2, -2, 0, 0, 0]), 'H/m'),
            'g0' => new Quantity(9.80665, new DimensionVector([0, 1, -2, 0, 0, 0, 0]), 'm/s^2'),
            'q_e' => new Quantity(1.602176634e-19, new DimensionVector([0, 0, 1, 1, 0, 0, 0]), 'C'),
        ];
    }

    /**
     * @param  array<string, mixed>  $ast
     * @param  array<string, int|float|string>  $variables
     */
    public function evaluate(array $ast, array $variables = [], ?string $targetUnit = null): Quantity
    {
        $resolvedVars = $this->resolveVariables($variables);
        $quantity = $this->evalNode($ast, $resolvedVars);

        if ($targetUnit !== null) {
            return $this->units->convert($quantity, $targetUnit);
        }

        return $quantity;
    }

    /**
     * @param  array<string, int|float|string>  $variables
     * @return array<string, Quantity>
     */
    private function resolveVariables(array $variables): array
    {
        $resolved = $this->constants();
        foreach ($variables as $name => $raw) {
            if (! is_string($name) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                throw new InvalidArgumentException("Invalid variable name: {$name}");
            }
            if (is_int($raw) || is_float($raw)) {
                $resolved[$name] = Quantity::scalar((float) $raw);
            } elseif (is_string($raw) && preg_match('/^\s*([+-]?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)\s*(.+)?\s*$/u', $raw, $m) === 1) {
                $value = (float) $m[1];
                $unit = trim($m[2] ?? '');
                $resolved[$name] = $unit === '' ? Quantity::scalar($value) : $this->units->toQuantity($value, $unit);
            } else {
                throw new InvalidArgumentException("Invalid value for variable '{$name}'.");
            }
        }

        return $resolved;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, Quantity>  $vars
     */
    private function evalNode(array $node, array $vars): Quantity
    {
        return match ($node['type']) {
            'num' => $node['unit'] !== null
                ? $this->units->toQuantity((float) $node['value'], (string) $node['unit'])
                : Quantity::scalar((float) $node['value']),
            'ident' => $vars[$node['name']] ?? throw new InvalidArgumentException("Unknown variable or constant: {$node['name']}"),
            'neg' => $this->evalNode($node['operand'], $vars)->neg(),
            'fact' => $this->factorial($this->evalNode($node['operand'], $vars)),
            'binary' => $this->evalBinary($node['op'], $this->evalNode($node['left'], $vars), $this->evalNode($node['right'], $vars)),
            'call' => $this->evalCall($node['name'], array_map(fn (array $arg): Quantity => $this->evalNode($arg, $vars), $node['args'])),
            default => throw new InvalidArgumentException("Unsupported AST node type: {$node['type']}"),
        };
    }

    private function evalBinary(string $op, Quantity $left, Quantity $right): Quantity
    {
        return match ($op) {
            '+' => $left->add($right),
            '-' => $left->sub($right),
            '*' => $left->mul($right),
            '/' => $left->div($right),
            '^' => $left->pow($right),
            default => throw new InvalidArgumentException("Unsupported operator: {$op}"),
        };
    }

    private function factorial(Quantity $q): Quantity
    {
        $n = $q->requireDimensionless('factorial');
        if ($n < 0 || abs($n - round($n)) > 1e-9 || $n > $this->maxFactorial) {
            throw new InvalidArgumentException("Factorial requires an integer between 0 and {$this->maxFactorial}.");
        }
        $acc = 1.0;
        for ($i = 2; $i <= (int) round($n); $i++) {
            $acc *= $i;
        }

        return Quantity::scalar($acc);
    }

    /** @param  list<Quantity>  $args */
    private function evalCall(string $name, array $args): Quantity
    {
        $unary = fn (string $fn): float => count($args) === 1
            ? $args[0]->requireDimensionless($fn)
            : throw new InvalidArgumentException("{$fn}() expects exactly 1 argument.");

        $result = match ($name) {
            'sin' => Quantity::scalar(sin($unary($name))),
            'cos' => Quantity::scalar(cos($unary($name))),
            'tan' => Quantity::scalar(tan($unary($name))),
            'asin' => Quantity::scalar(asin($unary($name))),
            'acos' => Quantity::scalar(acos($unary($name))),
            'atan' => Quantity::scalar(atan($unary($name))),
            'sinh' => Quantity::scalar(sinh($unary($name))),
            'cosh' => Quantity::scalar(cosh($unary($name))),
            'tanh' => Quantity::scalar(tanh($unary($name))),
            'exp' => Quantity::scalar(exp($unary($name))),
            'ln', 'log' => Quantity::scalar(log($unary($name))),
            'log10' => Quantity::scalar(log10($unary($name))),
            'log2' => Quantity::scalar(log2($unary($name))),
            'floor' => Quantity::scalar(floor($unary($name))),
            'ceil' => Quantity::scalar(ceil($unary($name))),
            'round' => Quantity::scalar(round($unary($name))),
            'sqrt' => count($args) === 1 ? $args[0]->pow(Quantity::scalar(0.5)) : throw new InvalidArgumentException('sqrt() expects 1 argument.'),
            'cbrt' => count($args) === 1 ? new Quantity($args[0]->siValue < 0 ? -((-$args[0]->siValue) ** (1 / 3)) : ($args[0]->siValue ** (1 / 3)), $args[0]->dimension->scale(1 / 3)) : throw new InvalidArgumentException('cbrt() expects 1 argument.'),
            'abs' => count($args) === 1 ? new Quantity(abs($args[0]->siValue), $args[0]->dimension) : throw new InvalidArgumentException('abs() expects 1 argument.'),
            'pow' => count($args) === 2 ? $args[0]->pow($args[1]) : throw new InvalidArgumentException('pow() expects 2 arguments.'),
            'atan2' => count($args) === 2 ? Quantity::scalar(atan2($args[0]->requireDimensionless('atan2'), $args[1]->requireDimensionless('atan2'))) : throw new InvalidArgumentException('atan2() expects 2 arguments.'),
            'hypot' => count($args) === 2 ? $args[0]->pow(Quantity::scalar(2))->add($args[1]->pow(Quantity::scalar(2)))->pow(Quantity::scalar(0.5)) : throw new InvalidArgumentException('hypot() expects 2 arguments.'),
            'min' => $this->reduceSameDim($args, fn (float $a, float $b): float => min($a, $b), $name),
            'max' => $this->reduceSameDim($args, fn (float $a, float $b): float => max($a, $b), $name),
            'sum' => $this->reduceSameDim($args, fn (float $a, float $b): float => $a + $b, $name),
            'mean', 'avg' => $this->reduceSameDim($args, fn (float $a, float $b): float => $a + $b, $name)->div(Quantity::scalar(count($args))),
            default => throw new InvalidArgumentException("Unsupported function: {$name}()"),
        };

        if (! is_finite($result->siValue)) {
            throw new InvalidArgumentException("Function {$name}() produced a non-finite result.");
        }

        return $result;
    }

    /**
     * @param  list<Quantity>  $args
     * @param  callable(float, float): float  $reducer
     */
    private function reduceSameDim(array $args, callable $reducer, string $name): Quantity
    {
        if ($args === []) {
            throw new InvalidArgumentException("{$name}() expects at least 1 argument.");
        }
        $dim = $args[0]->dimension;
        $acc = $args[0]->siValue;
        for ($i = 1; $i < count($args); $i++) {
            if (! $dim->equals($args[$i]->dimension)) {
                throw new InvalidArgumentException("{$name}() requires all arguments to share the same dimension.");
            }
            $acc = $reducer($acc, $args[$i]->siValue);
        }

        return new Quantity($acc, $dim);
    }
}
