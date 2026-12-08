<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL commits each ALTER independently. One atomic ALTER per table can resume
        // if the second table is busy. INSTANT prevents an unexpected table copy.
        if (DB::getDriverName() === 'mysql') {
            if (! Schema::hasColumn('ai_usage_ledgers', 'bank_credit_ceiling')) {
                DB::statement('ALTER TABLE ai_usage_ledgers
                    ADD bank_source_limit BIGINT UNSIGNED NULL,
                    ADD bank_credit_ceiling BIGINT UNSIGNED NULL,
                    ADD bank_credited_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    ALGORITHM=INSTANT');
            }
            if (! Schema::hasColumn('ai_reset_banks', 'adjustment_debt_tokens')) {
                DB::statement('ALTER TABLE ai_reset_banks
                    ADD adjustment_debt_tokens BIGINT UNSIGNED NOT NULL DEFAULT 0, ALGORITHM=INSTANT');
            }

            return;
        }

        Schema::table('ai_usage_ledgers', function (Blueprint $table): void {
            $table->unsignedBigInteger('bank_source_limit')->nullable();
            $table->unsignedBigInteger('bank_credit_ceiling')->nullable();
            $table->unsignedBigInteger('bank_credited_tokens')->default(0);
        });
        Schema::table('ai_reset_banks', function (Blueprint $table): void {
            $table->unsignedBigInteger('adjustment_debt_tokens')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ai_reset_banks', function (Blueprint $table): void {
            $table->dropColumn('adjustment_debt_tokens');
        });
        Schema::table('ai_usage_ledgers', function (Blueprint $table): void {
            $table->dropColumn(['bank_source_limit', 'bank_credit_ceiling', 'bank_credited_tokens']);
        });
    }
};
