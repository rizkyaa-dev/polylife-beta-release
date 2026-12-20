<?php

namespace App\Services\Ai\Markdown;

use League\CommonMark\Parser\Inline\InlineParserInterface;
use League\CommonMark\Parser\Inline\InlineParserMatch;
use League\CommonMark\Parser\InlineParserContext;

final class MathInlineParser implements InlineParserInterface
{
    public function getMatchDefinition(): InlineParserMatch
    {
        return InlineParserMatch::oneOf('$$', '$', '\\(', '\\[');
    }

    public function parse(InlineParserContext $inlineContext): bool
    {
        $cursor = $inlineContext->getCursor();
        $open = $inlineContext->getFullMatch();
        $close = match ($open) {
            '\\(' => '\\)', '\\[' => '\\]', default => $open
        };
        $display = in_array($open, ['$$', '\\['], true);
        $remaining = $cursor->getRemainder();
        $offset = strlen($open);

        // Only examine a bounded expression; code spans/blocks are owned by CommonMark.
        while (($end = strpos($remaining, $close, $offset)) !== false && $end <= 8192) {
            $slashes = 0;
            for ($i = $end - 1; $i >= 0 && $remaining[$i] === '\\'; $i--) {
                $slashes++;
            }
            if ($slashes % 2 === 0) {
                $source = substr($remaining, strlen($open), $end - strlen($open));
                if (trim($source) === '' || (! $display && str_contains($source, "\n"))) {
                    return false;
                }
                // Avoid interpreting ordinary prices ("$10 and $20") or shell/code variables ("$USER=$HOME", "$a+$b") as math,
                // while still allowing digit-leading math expressions such as "$0 < x < 1$" or "$1 + 1 = 2$".
                if ($open === '$') {
                    $afterClose = substr($remaining, $end + strlen($close), 4);
                    $hasTrailingWordChar = $afterClose !== '' && preg_match('/^[\p{L}\p{N}_]/u', $afterClose) === 1;
                    $looksLikeCurrencyProse = preg_match('/^\d+(?:[.,]\d+)?\s/', $source) === 1
                        && preg_match('/[\\\\=<>+\-*\/^_{}()\[\]|~]|[\x{2200}-\x{22FF}\x{00D7}\x{00F7}\x{00B1}\x{2212}]/u', $source) !== 1;
                    if (ctype_space($source[0]) || ctype_space(substr($source, -1)) || $hasTrailingWordChar || $looksLikeCurrencyProse) {
                        return false;
                    }
                }
                $cursor->advanceBy(mb_strlen(substr($remaining, 0, $end + strlen($close))));
                $inlineContext->getContainer()->appendChild(new MathExpression($source, $display));

                return true;
            }
            $offset = $end + strlen($close);
        }

        return false;
    }
}
