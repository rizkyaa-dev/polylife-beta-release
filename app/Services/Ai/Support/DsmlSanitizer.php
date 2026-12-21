<?php

namespace App\Services\Ai\Support;

final class DsmlSanitizer
{
    private const BLOCK_PATTERN = '/<[｜|]+\s*DSML\s*[｜|]+\s*calls\b.*?<\/[｜|]+\s*DSML\s*[｜|]+\s*calls>/isu';

    private const ORPHAN_INVOKE_PATTERN = '/<[｜|]+\s*DSML\s*[｜|]+\s*invoke\b.*?<\/[｜|]+\s*DSML\s*[｜|]+\s*(?:invoke|calls)>/isu';

    private const STRAY_TAG_PATTERN = '/<\/?[｜|]+\s*DSML\s*[｜|]+[^>]*>/isu';

    public static function contains(?string $text): bool
    {
        if ($text === null || $text === '') {
            return false;
        }

        return preg_match('/<\/?[｜|]+\s*DSML\s*[｜|]+/iu', $text) === 1;
    }

    public static function strip(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        if (! self::contains($text)) {
            return $text;
        }

        $cleaned = preg_replace(
            [self::BLOCK_PATTERN, self::ORPHAN_INVOKE_PATTERN, self::STRAY_TAG_PATTERN],
            '',
            $text
        ) ?? $text;

        return trim(preg_replace("/\n{3,}/u", "\n\n", $cleaned) ?? $cleaned);
    }
}
