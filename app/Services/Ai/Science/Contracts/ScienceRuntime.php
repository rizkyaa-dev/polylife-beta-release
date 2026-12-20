<?php

namespace App\Services\Ai\Science\Contracts;

final class ScienceRuntime
{
    public const VERSION = 'science-tiers-1';

    public static function version(): string
    {
        return (string) config('ai_science.version', self::VERSION);
    }
}
