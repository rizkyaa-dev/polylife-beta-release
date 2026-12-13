<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A previous release can still write orders during rollout. Never infer
        // their checkout terms or ancestry from today's mutable plan.
        if (! Schema::hasColumn('ai_payment_transactions', 'duration_days_snapshot')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE ai_payment_transactions ADD duration_days_snapshot SMALLINT UNSIGNED NULL, ALGORITHM=INSTANT');
            } else {
                Schema::table('ai_payment_transactions', function (Blueprint $table): void {
                    $table->unsignedSmallInteger('duration_days_snapshot')->nullable();
                });
            }
        }

        if (! Schema::hasColumn('user_ai_subscriptions', 'renewed_from_id')) {
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE user_ai_subscriptions ADD renewed_from_id BIGINT UNSIGNED NULL, ALGORITHM=INSTANT');
            } else {
                Schema::table('user_ai_subscriptions', function (Blueprint $table): void {
                    $table->unsignedBigInteger('renewed_from_id')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::table('user_ai_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('renewed_from_id');
        });
        Schema::table('ai_payment_transactions', function (Blueprint $table): void {
            $table->dropColumn('duration_days_snapshot');
        });
    }
};
