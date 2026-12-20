<?php

namespace App\Services\Ai\Markdown;

use League\CommonMark\Node\Block\AbstractBlock;

final class MathBlock extends AbstractBlock
{
    public string $source = '';

    public bool $closed = false;
}
