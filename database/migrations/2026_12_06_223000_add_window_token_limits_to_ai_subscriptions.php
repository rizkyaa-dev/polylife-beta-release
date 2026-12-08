<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_plans', function (Blueprint $table): void {
            $table->unsignedBigInteger('five_hour_token_limit')->nullable()->after('cycle_token_limit');
            $table->unsignedBigInteger('weekly_token_limit')->nullable()->after('five_hour_token_limit');
            $table->unsignedBigInteger('monthly_token_limit')->nullable()->after('weekly_token_limit');
        });

        Schema::table('user_ai_subscriptions', function (Blueprint $table): void {
            $table->unsignedBigInteger('five_hour_token_limit_snapshot')->nullable()->after('daily_token_limit_snapshot');
            $table->unsignedBigInteger('weekly_token_limit_snapshot')->nullable()->after('five_hour_token_limit_snapshot');
            $table->unsignedBigInteger('monthly_token_limit_snapshot')->nullable()->after('weekly_token_limit_snapshot');
        });

        Schema::table('ai_role_entitlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('custom_five_hour_token_limit')->nullable()->after('custom_cycle_token_limit');
            $table->unsignedBigInteger('custom_weekly_token_limit')->nullable()->after('custom_five_hour_token_limit');
            $table->unsignedBigInteger('custom_monthly_token_limit')->nullable()->after('custom_weekly_token_limit');
        });

        Schema::table('ai_affiliation_entitlements', function (Blueprint $table): void {
            $table->unsignedBigInteger('custom_five_hour_token_limit')->nullable()->after('custom_cycle_token_limit');
            $table->unsignedBigInteger('custom_weekly_token_limit')->nullable()->after('custom_five_hour_token_limit');
            $table->unsignedBigInteger('custom_monthly_token_limit')->nullable()->after('custom_weekly_token_limit');
        });

        Schema::table('ai_usage_ledgers', function (Blueprint $table): void {
            $table->timestamp('window_starts_at')->nullable()->after('total_tokens');
            $table->timestamp('window_ends_at')->nullable()->after('window_starts_at');
            $table->index(['user_id', 'period_type', 'window_ends_at'], 'ai_usage_ledgers_user_type_ends_idx');
        });

        Schema::table('ai_chat_runs', function (Blueprint $table): void {
            $table->json('usage_window_keys')->nullable()->after('usage_cycle_key');
        });

        $now = now();
        foreach ((array) config('ai_subscription.default_plans', []) as $plan) {
            DB::table('ai_plans')
                ->where('code', $plan['code'])
                ->update([
                    'description' => $plan['description'] ?? null,
                    'daily_chat_limit' => null,
                    'daily_token_limit' => null,
                    'cycle_token_limit' => null,
                    'five_hour_token_limit' => $plan['five_hour_token_limit'] ?? null,
                    'weekly_token_limit' => $plan['weekly_token_limit'] ?? null,
                    'monthly_token_limit' => $plan['monthly_token_limit'] ?? null,
                    'updated_at' => $now,
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('ai_chat_runs', function (Blueprint $table): void {
            $table->dropColumn('usage_window_keys');
        });

        Schema::table('ai_usage_ledgers', function (Blueprint $table): void {
            $table->dropIndex('ai_usage_ledgers_user_type_ends_idx');
            $table->dropColumn(['window_starts_at', 'window_ends_at']);
        });

        Schema::table('ai_affiliation_entitlements', function (Blueprint $table): void {
            $table->dropColumn(['custom_five_hour_token_limit', 'custom_weekly_token_limit', 'custom_monthly_token_limit']);
        });

        Schema::table('ai_role_entitlements', function (Blueprint $table): void {
            $table->dropColumn(['custom_five_hour_token_limit', 'custom_weekly_token_limit', 'custom_monthly_token_limit']);
        });

        Schema::table('user_ai_subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['five_hour_token_limit_snapshot', 'weekly_token_limit_snapshot', 'monthly_token_limit_snapshot']);
        });

        Schema::table('ai_plans', function (Blueprint $table): void {
            $table->dropColumn(['five_hour_token_limit', 'weekly_token_limit', 'monthly_token_limit']);
        });
    }
};
