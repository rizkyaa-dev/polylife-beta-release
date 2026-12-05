<?php

namespace App\Services\Ai;

use App\Models\User;
use App\Support\Time\WorkspaceClock;
use Carbon\CarbonImmutable;
use DateTimeZone;

final class UserTimeContext
{
    public function __construct(private readonly ?WorkspaceClock $clock = null) {}

    public function timezone(User $user): DateTimeZone
    {
        return $this->workspaceClock()->timezone($user);
    }

    public function now(User $user): CarbonImmutable
    {
        return $this->workspaceClock()->nowImmutable($user);
    }

    public function parse(User $user, mixed $value): CarbonImmutable
    {
        $tz = $this->timezone($user);

        return CarbonImmutable::parse(trim((string) $value), $tz)->setTimezone($tz);
    }

    public function parseWallClock(User $user, mixed $rawValue): ?CarbonImmutable
    {
        $parsed = $this->workspaceClock()->parseWallClockFromRaw($rawValue, $user);

        return $parsed ? CarbonImmutable::instance($parsed) : null;
    }

    private function workspaceClock(): WorkspaceClock
    {
        return $this->clock ?? app(WorkspaceClock::class);
    }
}
