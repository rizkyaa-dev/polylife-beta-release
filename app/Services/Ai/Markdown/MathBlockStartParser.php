<?php

namespace App\Services\Ai\Markdown;

use League\CommonMark\Parser\Block\BlockStart;
use League\CommonMark\Parser\Block\BlockStartParserInterface;
use League\CommonMark\Parser\Cursor;
use League\CommonMark\Parser\MarkdownParserStateInterface;

final class MathBlockStartParser implements BlockStartParserInterface
{
    public function tryStart(Cursor $cursor, MarkdownParserStateInterface $parserState): ?BlockStart
    {
        if ($cursor->isIndented() || $cursor->getNextNonSpaceCharacter() !== '$') {
            return BlockStart::none();
        }

        $fence = $cursor->matchInPlace('/\G[ \t]*\$\$[ \t]*$/');
        if ($fence === null) {
            return BlockStart::none();
        }

        return BlockStart::of(new MathBlockParser)->at($cursor);
    }
}
