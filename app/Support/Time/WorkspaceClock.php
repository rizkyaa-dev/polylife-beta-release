<?php

namespace App\Support\Time;

use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DateTimeZone;
use Illuminate\Support\Carbon;
use Throwable;

final class WorkspaceClock
{
    public function timezone(?User $user = null): DateTimeZone
    {
        $candidate = trim((string) ($user?->profile?->timezone ?: config('app.dashboard_timezone', 'Asia/Jakarta')));

        try {
            return new DateTimeZone($candidate !== '' ? $candidate : 'Asia/Jakarta');
        } catch (Throwable) {
            return new DateTimeZone('Asia/Jakarta');
        }
    }

    public function now(?User $user = null): Carbon
    {
        return Carbon::now($this->timezone($user));
    }

    public function nowImmutable(?User $user = null): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone($user));
    }

    /**
     * Interpret a raw database wall-clock value (stored in user/workspace local time)
     * into a timezone-aware Carbon instance without shifting wall-clock digits.
     */
    public function parseWallClockFromRaw(mixed $rawValue, ?User $user = null): ?Carbon
    {
        if ($rawValue === null || $rawValue === '') {
            return null;
        }

        $tz = $this->timezone($user);

        if ($rawValue instanceof CarbonInterface) {
            if ($rawValue->getTimezone()->getName() === $tz->getName()) {
                return Carbon::instance($rawValue);
            }

            return Carbon::createFromFormat('!Y-m-d H:i:s', $rawValue->format('Y-m-d H:i:s'), $tz);
        }

        $value = trim((string) $rawValue);
        if ($value === '') {
            return null;
        }

        if (preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $value) === 1) {
            try {
                return Carbon::parse($value, $tz)->setTimezone($tz);
            } catch (Throwable) {
                return null;
            }
        }

        foreach (['!Y-m-d H:i:s.u', '!Y-m-d H:i:s', '!Y-m-d H:i'] as $format) {
            try {
                $parsed = Carbon::createFromFormat($format, $value, $tz);
                if ($parsed !== false) {
                    return $parsed;
                }
            } catch (Throwable) {
                // Try next format
            }
        }

        try {
            return Carbon::parse($value, $tz)->setTimezone($tz);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Parse an external input (ISO 8601 with Z/+offset, or naive wall-clock)
     * and normalize it to the user's/workspace's wall-clock timezone.
     */
    public function parseInputToWallClock(mixed $value, ?User $user = null): Carbon
    {
        $tz = $this->timezone($user);

        if ($value instanceof CarbonInterface) {
            return Carbon::instance($value)->setTimezone($tz);
        }

        return Carbon::parse(trim((string) $value), $tz)->setTimezone($tz);
    }

    public function parseStrictMonth(mixed $yearMonth, DateTimeZone|string|null $timezone = null): ?Carbon
    {
        if (! is_string($yearMonth) && ! is_numeric($yearMonth)) {
            return null;
        }

        $trimmed = trim((string) $yearMonth);
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $trimmed) !== 1) {
            return null;
        }

        $tz = $this->resolveZone($timezone);

        try {
            $parsed = Carbon::createFromFormat('!Y-m', $trimmed, $tz);
            if (! $parsed || $parsed->format('Y-m') !== $trimmed) {
                return null;
            }

            return $parsed->startOfMonth();
        } catch (Throwable) {
            return null;
        }
    }

    public function parseStrictDate(mixed $ymd, DateTimeZone|string|null $timezone = null): ?Carbon
    {
        if (! is_string($ymd)) {
            return null;
        }

        $trimmed = trim($ymd);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) !== 1) {
            return null;
        }

        $tz = $this->resolveZone($timezone);

        try {
            $parsed = Carbon::createFromFormat('!Y-m-d', $trimmed, $tz);
            if (! $parsed || $parsed->format('Y-m-d') !== $trimmed) {
                return null;
            }

            return $parsed->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    private function resolveZone(DateTimeZone|string|null $timezone): DateTimeZone
    {
        if ($timezone instanceof DateTimeZone) {
            return $timezone;
        }

        if (is_string($timezone) && trim($timezone) !== '') {
            try {
                return new DateTimeZone(trim($timezone));
            } catch (Throwable) {
                // Fall through to default
            }
        }

        return $this->timezone(null);
    }
}
