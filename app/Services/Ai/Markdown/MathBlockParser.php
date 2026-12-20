<?php

namespace App\Services\Ai\Markdown;

use League\CommonMark\Node\Block\AbstractBlock;
use League\CommonMark\Parser\Block\AbstractBlockContinueParser;
use League\CommonMark\Parser\Block\BlockContinue;
use League\CommonMark\Parser\Block\BlockContinueParserInterface;
use League\CommonMark\Parser\Cursor;

final class MathBlockParser extends AbstractBlockContinueParser
{
    private const MAX_BYTES = 8192;

    private MathBlock $block;

    /** @var list<string> */
    private array $lines = [];

    private int $byteLength = 0;

    private bool $firstLine = true;

    private bool $closed = false;

    public function __construct()
    {
        $this->block = new MathBlock;
    }

    public function getBlock(): AbstractBlock
    {
        return $this->block;
    }

    public function tryContinue(Cursor $cursor, BlockContinueParserInterface $activeBlockParser): ?BlockContinue
    {
        if (! $cursor->isIndented() && preg_match('/^[ \t]*\$\$[ \t]*$/', substr($cursor->getLine(), $cursor->getNextNonSpacePosition())) === 1) {
            $this->closed = true;

            return BlockContinue::finished();
        }

        if ($this->byteLength >= self::MAX_BYTES) {
            return BlockContinue::none();
        }

        return BlockContinue::at($cursor);
    }

    public function addLine(string $line): void
    {
        if ($this->firstLine) {
            $this->firstLine = false;

            return;
        }

        $this->lines[] = $line;
        $this->byteLength += strlen($line) + 1;
    }

    public function closeBlock(): void
    {
        $this->block->source = implode("\n", $this->lines);
        $this->block->closed = $this->closed;
    }
}
