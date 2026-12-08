<?php

namespace App\Services\Ai\Subscription;

use Illuminate\Support\Facades\Schema;

final class AiSubscriptionSchema
{
    private static ?bool $ready = null;

    public static function isReady(): bool
    {
        if (! app()->runningUnitTests() && self::$ready === true) {
            return true;
        }

        $ready = Schema::hasTable('ai_plans')
            && Schema::hasColumns('ai_plans', ['five_hour_token_limit', 'weekly_token_limit', 'monthly_token_limit', 'input_token_weight', 'output_token_weight'])
            && Schema::hasTable('user_ai_subscriptions')
            && Schema::hasTable('ai_payment_transactions')
            && Schema::hasTable('ai_role_entitlements')
            && Schema::hasTable('ai_affiliation_entitlements')
            && Schema::hasTable('ai_usage_ledgers')
            && Schema::hasColumns('ai_usage_ledgers', ['window_starts_at', 'window_ends_at'])
            && Schema::hasColumns('ai_chat_runs', ['usage_daily_key', 'usage_cycle_key', 'usage_window_keys', 'usage_chat_refunded']);

        if ($ready && ! app()->runningUnitTests()) {
            self::$ready = true;
        }

        return $ready;
    }

    public static function resetCache(): void
    {
        self::$ready = null;
    }
}
