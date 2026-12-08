<?php

namespace App\Services\Ai\Exceptions;

use Carbon\CarbonInterface;
use RuntimeException;

class AiEntitlementException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        public readonly int $httpStatus,
        string $message
    ) {
        parent::__construct($message);
    }

    public static function dailyChatLimitExceeded(int $limit): self
    {
        return new self(
            'daily_chat_limit_exceeded',
            402,
            "Kuota {$limit} chat harian pada paket Free telah habis. Upgrade ke Plus atau Pro untuk melanjutkan."
        );
    }

    public static function dailyTokenLimitExceeded(): self
    {
        return new self(
            'daily_token_limit_exceeded',
            402,
            'Batas penggunaan token harian pada paket saat ini telah habis. Upgrade paket untuk kuota lebih besar.'
        );
    }

    public static function cycleTokenLimitExceeded(): self
    {
        return new self(
            'cycle_token_limit_exceeded',
            402,
            'Kuota token siklus langganan AI Anda telah habis. Perpanjang atau tingkatkan paket untuk melanjutkan.'
        );
    }

    public static function fiveHourTokenLimitExceeded(?CarbonInterface $resetsAt = null): self
    {
        $resetText = self::formatResetTime($resetsAt);

        return new self(
            'five_hour_token_limit_exceeded',
            402,
            $resetText !== null
                ? "Batas token sesi 5 jam telah habis. Kuota akan reset pada {$resetText} WIB, atau upgrade ke Pro untuk bebas batas 5 jam."
                : 'Batas token sesi 5 jam telah habis. Tunggu reset 5 jam berikutnya atau upgrade ke Pro.'
        );
    }

    public static function weeklyTokenLimitExceeded(?CarbonInterface $resetsAt = null): self
    {
        $resetText = self::formatResetTime($resetsAt, withDate: true);

        return new self(
            'weekly_token_limit_exceeded',
            402,
            $resetText !== null
                ? "Kuota token mingguan Anda telah habis. Reset berikutnya pada {$resetText} WIB."
                : 'Kuota token mingguan Anda telah habis. Tunggu reset mingguan atau upgrade paket.'
        );
    }

    public static function monthlyTokenLimitExceeded(?CarbonInterface $resetsAt = null): self
    {
        $resetText = self::formatResetTime($resetsAt, withDate: true);

        return new self(
            'monthly_token_limit_exceeded',
            402,
            $resetText !== null
                ? "Kuota token bulanan Anda telah habis. Reset berikutnya pada {$resetText} WIB atau upgrade paket untuk kuota lebih besar."
                : 'Kuota token bulanan Anda telah habis. Upgrade paket untuk melanjutkan.'
        );
    }

    public static function modeNotAllowed(string $planName): self
    {
        return new self(
            'mode_not_allowed',
            403,
            "Mode Default belum tersedia pada paket {$planName}. Gunakan Mode Eco atau upgrade ke paket Plus/Pro."
        );
    }

    public static function thinkingEffortNotAllowed(string $maxLabel, string $planName): self
    {
        return new self(
            'thinking_effort_not_allowed',
            403,
            "Tingkat penalaran maksimal untuk paket {$planName} adalah {$maxLabel}. Upgrade paket untuk membuka tingkat lebih tinggi."
        );
    }

    private static function formatResetTime(?CarbonInterface $resetsAt, bool $withDate = false): ?string
    {
        if ($resetsAt === null) {
            return null;
        }

        $timezone = (string) config('ai_subscription.timezone', 'Asia/Jakarta');

        return $resetsAt->copy()->timezone($timezone)->format($withDate ? 'd M Y H:i' : 'H:i');
    }
}
