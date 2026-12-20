<?php

namespace App\Services\Ai\Subscription;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class AiSubscriptionSchema
{
    private const CACHE_KEY = 'ai.subscription.schema_ready.v1';

    private const READY_TTL_SECONDS = 3600;

    private static ?bool $ready = null;

    public static function isReady(): bool
    {
        $usePersistentCache = ! app()->runningUnitTests();

        if ($usePersistentCache && self::$ready === true) {
            return true;
        }

        if ($usePersistentCache) {
            try {
                if (Cache::get(self::CACHE_KEY) === true) {
                    self::$ready = true;

                    return true;
                }
            } catch (\Throwable) {
                // Fall back to direct schema inspection if the cache store is unavailable.
            }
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

        if ($ready && $usePersistentCache) {
            self::$ready = true;

            try {
                Cache::put(self::CACHE_KEY, true, self::READY_TTL_SECONDS);
            } catch (\Throwable) {
                // Request-scoped cache remains populated even when persistence fails.
            }
        }

        return $ready;
    }

    public static function resetCache(): void
    {
        self::$ready = null;

        try {
            Cache::forget(self::CACHE_KEY);
        } catch (\Throwable) {
            // Safe to ignore when cache store is unavailable during reset.
        }
    }
}
