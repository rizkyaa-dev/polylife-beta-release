<?php

namespace App\Services\Sync;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

final class SyncPullCursor
{
    // Each entity has its own limit. Advancing by a shared second can either
    // skip tied rows or replay the first page forever.
    private const PREFIX = 'page1.';

    /** @param array<string, array{int, int}> $positions */
    private function __construct(
        private Carbon $start,
        private bool $replay,
        private array $positions,
        private int $through,
    ) {}

    public static function read(mixed $value, bool $replay, array $types): self
    {
        if ($value !== null && ! is_string($value)) {
            throw self::invalid();
        }
        $raw = trim($value ?? '');
        if (! str_starts_with($raw, self::PREFIX)) {
            try {
                $start = $raw === '' ? self::time(0) : Carbon::parse($raw)->setTimezone(config('app.timezone'));
            } catch (\Exception) {
                throw self::invalid();
            }

            return new self($start, $replay, [], now()->getTimestamp());
        }

        $payload = base64_decode(strtr(substr($raw, strlen(self::PREFIX)), '-_', '+/'), true);
        $state = $payload === false ? null : json_decode($payload, true, 4);
        if (! is_array($state) || ! is_bool($state['replay'] ?? null)
            || ! self::validTime($state['start'] ?? null) || ! is_array($state['after'] ?? null)) {
            throw self::invalid();
        }
        foreach ($state['after'] as $type => $pair) {
            if (! in_array($type, $types, true) || ! is_array($pair) || count($pair) !== 2
                || ! self::validTime($pair[0] ?? null) || ! is_int($pair[1] ?? null) || $pair[1] < 1) {
                throw self::invalid();
            }
        }

        // A page issued before the upper bound was introduced can still resume.
        $through = $state['through'] ?? now()->getTimestamp();
        if (! self::validTime($through)) {
            throw self::invalid();
        }

        return new self(self::time($state['start']), $state['replay'], $state['after'], $through);
    }

    public function apply(Builder $query, string $type): void
    {
        // Freeze the window before the first entity scan, across all pages.
        // Later writes cannot move the shared cursor past an earlier scan.
        $query->where('updated_at', '<=', self::time($this->through))
            ->orderBy('updated_at')->orderBy('id');
        if (! isset($this->positions[$type])) {
            $query->where('updated_at', $this->replay ? '>=' : '>', $this->start);

            return;
        }

        [$seconds, $id] = $this->positions[$type];
        $time = self::time($seconds);
        $query->where(fn (Builder $q) => $q->where('updated_at', '>', $time)
            ->orWhere(fn (Builder $tie) => $tie->where('updated_at', $time)->where('id', '>', $id)));
    }

    public function advance(string $type, Carbon $time, int $id): void
    {
        $this->positions[$type] = [$time->getTimestamp(), $id];
    }

    public function encode(bool $hasMore): string
    {
        if (! $hasMore) {
            // Completed pulls retain the legacy ISO cursor and same-second replay semantics.
            $last = max([$this->start->getTimestamp(), ...array_column($this->positions, 0)]);

            return self::time($last)->toIso8601String();
        }

        $payload = json_encode([
            'start' => $this->start->getTimestamp(),
            'through' => $this->through,
            'replay' => $this->replay,
            'after' => $this->positions,
        ], JSON_THROW_ON_ERROR);

        return self::PREFIX.rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
    }

    private static function validTime(mixed $seconds): bool
    {
        return is_int($seconds) && $seconds >= 0 && $seconds <= 253402300799;
    }

    private static function time(int $seconds): Carbon
    {
        return Carbon::createFromTimestamp($seconds, config('app.timezone'));
    }

    private static function invalid(): ValidationException
    {
        return ValidationException::withMessages(['cursor' => 'Cursor sinkronisasi tidak valid.']);
    }
}
