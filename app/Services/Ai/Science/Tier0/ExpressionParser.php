<?php

namespace App\Services\Ai\Science\Tier0;

use InvalidArgumentException;

/**
 * Bounded recursive-descent parser for mathematical expressions with optional units.
 * Never invokes eval(); returns a typed AST array.
 */
final class ExpressionParser
{
    /** @var array<int, array{type: string, value: string}> */
    private array $tokens = [];

    private int $pos = 0;

    private int $nodes = 0;

    public function __construct(
        private readonly UnitRegistry $units,
        private readonly int $maxLength = 512,
        private readonly int $maxDepth = 24,
        private readonly int $maxNodes = 256,
    ) {}

    /** @return array{ast: array<string, mixed>, target_unit: ?string} */
    public function parse(string $expression): array
    {
        $expr = trim($expression);
        if ($expr === '') {
            throw new InvalidArgumentException('Expression cannot be empty.');
        }
        if (strlen($expr) > $this->maxLength) {
            throw new InvalidArgumentException("Expression exceeds maximum length ({$this->maxLength}).");
        }

        $targetUnit = null;
        if (preg_match('/^(.*?)\s+(?:to|in)\s+([A-Za-zμΩ0-9*\/^()·⋅+-]+)\s*$/u', $expr, $match) === 1) {
            $candidateUnit = trim($match[2]);
            if ($this->units->isKnownUnitExpression($candidateUnit)) {
                $expr = trim($match[1]);
                $targetUnit = $candidateUnit;
            }
        }

        $expr = str_replace(['**', '×', '÷', '−', 'π'], ['^', '*', '/', '-', 'pi'], $expr);
        $this->tokens = $this->tokenize($expr);
        $this->pos = 0;
        $this->nodes = 0;

        $ast = $this->parseAdditive(0);
        if ($this->peek() !== null) {
            throw new InvalidArgumentException("Unexpected token '{$this->peek()['value']}' in expression.");
        }

        return ['ast' => $ast, 'target_unit' => $targetUnit];
    }

    /** @return array<int, array{type: string, value: string}> */
    private function tokenize(string $expr): array
    {
        $tokens = [];
        $len = strlen($expr);
        $i = 0;

        while ($i < $len) {
            $ch = $expr[$i];
            if (ctype_space($ch)) {
                $i++;

                continue;
            }
            if (preg_match('/\d+(?:\.\d+)?(?:[eE][+-]?\d+)?|\.\d+(?:[eE][+-]?\d+)?/', $expr, $m, 0, $i) === 1 && strpos($expr, $m[0], $i) === $i) {
                $tokens[] = ['type' => 'num', 'value' => $m[0]];
                $i += strlen($m[0]);

                continue;
            }
            if (preg_match('/[A-Za-z_μΩ][A-Za-z0-9_μΩ]*/u', $expr, $m, 0, $i) === 1 && strpos($expr, $m[0], $i) === $i) {
                $tokens[] = ['type' => 'ident', 'value' => $m[0]];
                $i += strlen($m[0]);

                continue;
            }
            if (str_contains('+-*/^(),!', $ch)) {
                $tokens[] = ['type' => 'op', 'value' => $ch];
                $i++;

                continue;
            }

            throw new InvalidArgumentException("Unsupported character '{$ch}' in expression.");
        }

        return $tokens;
    }

    /** @return array<string, mixed> */
    private function parseAdditive(int $depth): array
    {
        $this->assertDepth($depth);
        $left = $this->parseMultiplicative($depth + 1);

        while (($tok = $this->peek()) !== null && $tok['type'] === 'op' && in_array($tok['value'], ['+', '-'], true)) {
            $op = $this->consume()['value'];
            $right = $this->parseMultiplicative($depth + 1);
            $left = $this->node(['type' => 'binary', 'op' => $op, 'left' => $left, 'right' => $right]);
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseMultiplicative(int $depth): array
    {
        $this->assertDepth($depth);
        $left = $this->parseUnary($depth + 1);

        while (($tok = $this->peek()) !== null && $tok['type'] === 'op' && in_array($tok['value'], ['*', '/'], true)) {
            $op = $this->consume()['value'];
            $right = $this->parseUnary($depth + 1);
            $left = $this->node(['type' => 'binary', 'op' => $op, 'left' => $left, 'right' => $right]);
        }

        return $left;
    }

    /** @return array<string, mixed> */
    private function parseUnary(int $depth): array
    {
        $this->assertDepth($depth);
        $tok = $this->peek();
        if ($tok !== null && $tok['type'] === 'op' && in_array($tok['value'], ['+', '-'], true)) {
            $op = $this->consume()['value'];
            $operand = $this->parseUnary($depth + 1);

            return $op === '-' ? $this->node(['type' => 'neg', 'operand' => $operand]) : $operand;
        }

        return $this->parsePower($depth + 1);
    }

    /** @return array<string, mixed> */
    private function parsePower(int $depth): array
    {
        $this->assertDepth($depth);
        $base = $this->parsePostfix($depth + 1);

        if (($tok = $this->peek()) !== null && $tok['type'] === 'op' && $tok['value'] === '^') {
            $this->consume();
            $exponent = $this->parseUnary($depth + 1);

            return $this->node(['type' => 'binary', 'op' => '^', 'left' => $base, 'right' => $exponent]);
        }

        return $base;
    }

    /** @return array<string, mixed> */
    private function parsePostfix(int $depth): array
    {
        $node = $this->parsePrimary($depth + 1);
        while (($tok = $this->peek()) !== null && $tok['type'] === 'op' && $tok['value'] === '!') {
            $this->consume();
            $node = $this->node(['type' => 'fact', 'operand' => $node]);
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function parsePrimary(int $depth): array
    {
        $this->assertDepth($depth);
        $tok = $this->peek();
        if ($tok === null) {
            throw new InvalidArgumentException('Unexpected end of expression.');
        }

        if ($tok['type'] === 'op' && $tok['value'] === '(') {
            $this->consume();
            $inner = $this->parseAdditive($depth + 1);
            $close = $this->consume();
            if ($close === null || $close['value'] !== ')') {
                throw new InvalidArgumentException('Unclosed parenthesis in expression.');
            }

            return $inner;
        }

        if ($tok['type'] === 'num') {
            $value = (float) $this->consume()['value'];
            $unit = $this->consumeInlineUnitIfPresent();

            return $this->node(['type' => 'num', 'value' => $value, 'unit' => $unit]);
        }

        if ($tok['type'] === 'ident') {
            $name = $this->consume()['value'];
            if (($next = $this->peek()) !== null && $next['type'] === 'op' && $next['value'] === '(') {
                $this->consume();
                $args = [];
                if (($maybeClose = $this->peek()) === null || $maybeClose['value'] !== ')') {
                    do {
                        $args[] = $this->parseAdditive($depth + 1);
                        if (($comma = $this->peek()) !== null && $comma['value'] === ',') {
                            $this->consume();
                        } else {
                            break;
                        }
                    } while (true);
                }
                $close = $this->consume();
                if ($close === null || $close['value'] !== ')') {
                    throw new InvalidArgumentException("Unclosed function call '{$name}'.");
                }

                return $this->node(['type' => 'call', 'name' => strtolower($name), 'args' => $args]);
            }

            return $this->node(['type' => 'ident', 'name' => $name]);
        }

        throw new InvalidArgumentException("Unexpected token '{$tok['value']}' in expression.");
    }

    private function consumeInlineUnitIfPresent(): ?string
    {
        $tok = $this->peek();
        if ($tok === null || $tok['type'] !== 'ident' || ! $this->units->isKnownUnitExpression($tok['value'])) {
            return null;
        }

        // Do not swallow trailing unit keywords ("to"/"in").
        if (in_array(strtolower($tok['value']), ['to', 'in'], true)) {
            return null;
        }

        // Support simple inline compound units like "9.81 m/s^2" when followed by exponent/denominator.
        $saved = $this->pos;
        $buffer = $this->consume()['value'];

        while (($next = $this->peek()) !== null && $next['type'] === 'op' && $next['value'] === '^') {
            $this->consume();
            $sign = '';
            if (($s = $this->peek()) !== null && $s['type'] === 'op' && in_array($s['value'], ['+', '-'], true)) {
                $sign = $this->consume()['value'];
            }
            $expTok = $this->peek();
            if ($expTok === null || $expTok['type'] !== 'num') {
                $this->pos = $saved;

                return null;
            }
            $buffer .= '^'.$sign.$this->consume()['value'];
        }

        if (($slash = $this->peek()) !== null && $slash['type'] === 'op' && $slash['value'] === '/') {
            $afterSlash = $this->tokens[$this->pos + 1] ?? null;
            if ($afterSlash !== null && $afterSlash['type'] === 'ident' && $this->units->isKnownUnitExpression($afterSlash['value'])) {
                $this->consume();
                $buffer .= '/'.$this->consume()['value'];
                if (($caret = $this->peek()) !== null && $caret['type'] === 'op' && $caret['value'] === '^') {
                    $this->consume();
                    $sign = '';
                    if (($s = $this->peek()) !== null && $s['type'] === 'op' && in_array($s['value'], ['+', '-'], true)) {
                        $sign = $this->consume()['value'];
                    }
                    $expTok = $this->peek();
                    if ($expTok !== null && $expTok['type'] === 'num') {
                        $buffer .= '^'.$sign.$this->consume()['value'];
                    }
                }
            }
        }

        if (! $this->units->isKnownUnitExpression($buffer)) {
            $this->pos = $saved;

            return null;
        }

        return $buffer;
    }

    /** @return array{type: string, value: string}|null */
    private function peek(): ?array
    {
        return $this->tokens[$this->pos] ?? null;
    }

    /** @return array{type: string, value: string}|null */
    private function consume(): ?array
    {
        return $this->tokens[$this->pos++] ?? null;
    }

    /** @param  array<string, mixed>  $node
     *  @return array<string, mixed> */
    private function node(array $node): array
    {
        if (++$this->nodes > $this->maxNodes) {
            throw new InvalidArgumentException("Expression exceeds maximum AST nodes ({$this->maxNodes}).");
        }

        return $node;
    }

    private function assertDepth(int $depth): void
    {
        if ($depth > $this->maxDepth) {
            throw new InvalidArgumentException("Expression exceeds maximum nesting depth ({$this->maxDepth}).");
        }
    }
}
