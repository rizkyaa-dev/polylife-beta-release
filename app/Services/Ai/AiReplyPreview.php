<?php

namespace App\Services\Ai;

use App\Models\AiChatRun;
use Closure;
use Illuminate\Support\Facades\Cache;

final class AiReplyPreview
{
    public static function observer(AiChatRun $run, int $attempt, bool|Closure $allowCodeFences = false): Closure
    {
        $key = self::key($run, $attempt);
        $published = null;
        $nextUpdateAt = 0.0;

        return static function (?string $text) use ($key, $allowCodeFences, &$published, &$nextUpdateAt): void {
            if ($text === null) {
                if ($published !== null) {
                    Cache::forget($key);
                }
                $published = null;
                $nextUpdateAt = 0.0;

                return;
            }

            $now = hrtime(true) / 1_000_000_000;
            if ($now < $nextUpdateAt) {
                return;
            }

            // Leave fenced code blocks to the final response when delegation validation applies.
            $streamCodeFences = $allowCodeFences instanceof Closure ? (bool) $allowCodeFences() : $allowCodeFences;
            $visible = $streamCodeFences
                ? $text
                : (preg_split('/(?:```|~~~)/', $text, 2)[0] ?? '');
            $preview = mb_substr($visible, 0, 16_000);
            if (trim($preview) === '' || $preview === $published) {
                return;
            }

            Cache::put($key, $preview, 120);
            $published = $preview;
            $nextUpdateAt = $now + 0.12;
        };
    }

    public static function read(AiChatRun $run): ?string
    {
        return Cache::get(self::key($run, (int) $run->attempts));
    }

    private static function key(AiChatRun $run, int $attempt): string
    {
        return "ai:run:{$run->id}:{$attempt}:reply-preview";
    }
}
