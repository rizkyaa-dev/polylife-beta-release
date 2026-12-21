<?php

namespace App\Services\Ai\Enums;

enum ThinkingEffort: string
{
    case Off = 'off';
    case Low = 'low';
    case High = 'high';
    case Max = 'max';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::Low => 'Low',
            self::High => 'High',
            self::Max => 'Max',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Off => 'Respons paling cepat untuk percakapan ringan.',
            self::Low => 'Penalaran singkat untuk tugas sederhana.',
            self::High => 'Seimbang untuk sebagian besar tugas agentic.',
            self::Max => 'Penalaran terdalam dengan waktu respons lebih lama.',
        };
    }

    public function isEnabled(): bool
    {
        return $this !== self::Off;
    }

    public function deepSeekValue(): string
    {
        return $this === self::Off ? 'none' : $this->value;
    }

    public function rank(): int
    {
        return match ($this) {
            self::Off => 0,
            self::Low => 1,
            self::High => 2,
            self::Max => 3,
        };
    }

    public function exceeds(self $max): bool
    {
        return $this->rank() > $max->rank();
    }

    public function clampTo(self $max): self
    {
        return $this->exceeds($max) ? $max : $this;
    }

    public static function ecoRootCap(): self
    {
        return self::tryFrom((string) config('ai_eco.root_thinking_effort', self::Low->value))
            ?? self::Low;
    }

    public static function ecoSpecialistCap(): self
    {
        return self::tryFrom((string) config('ai_eco.specialist_thinking_effort', self::Low->value))
            ?? self::Low;
    }

    public static function codingCap(): self
    {
        return self::tryFrom((string) config('services.ai_coding_thinking_effort_cap', self::High->value))
            ?? self::High;
    }
}
