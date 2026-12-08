<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_usage_ledgers')) {
            Schema::table('ai_usage_ledgers', function (Blueprint $table): void {
                if (! Schema::hasColumn('ai_usage_ledgers', 'reset_at')) {
                    $table->timestamp('reset_at')->nullable()->after('window_ends_at');
                }
                if (! Schema::hasColumn('ai_usage_ledgers', 'bank_settled_at')) {
                    $table->timestamp('bank_settled_at')->nullable()->after('reset_at');
                }
                $table->index(['user_id', 'period_type', 'bank_settled_at', 'window_ends_at'], 'ai_usage_ledgers_bank_settle_idx');
            });
        }

        Schema::create('ai_reset_banks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('balance_tokens')->default(0);
            $table->timestamp('last_settled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_reset_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('window_type', 16);
            $table->unsignedBigInteger('token_cost');
            $table->string('status', 16)->default('available');
            $table->timestamp('claimed_at');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->unsignedBigInteger('refunded_tokens')->default(0);
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at'], 'ai_reset_tickets_user_status_exp_idx');
        });

        Schema::create('ai_reset_bank_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('event_type', 32);
            $table->string('window_type', 16)->nullable();
            $table->bigInteger('tokens_delta')->default(0);
            $table->foreignId('ticket_id')->nullable()->constrained('ai_reset_tickets')->nullOnDelete();
            $table->json('meta')->nullable();
            $table->timestamp('created_at');

            $table->index(['user_id', 'created_at'], 'ai_reset_bank_events_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_reset_bank_events');
        Schema::dropIfExists('ai_reset_tickets');
        Schema::dropIfExists('ai_reset_banks');

        if (Schema::hasTable('ai_usage_ledgers')) {
            Schema::table('ai_usage_ledgers', function (Blueprint $table): void {
                $table->dropIndex('ai_usage_ledgers_bank_settle_idx');
                if (Schema::hasColumn('ai_usage_ledgers', 'bank_settled_at')) {
                    $table->dropColumn('bank_settled_at');
                }
                if (Schema::hasColumn('ai_usage_ledgers', 'reset_at')) {
                    $table->dropColumn('reset_at');
                }
            });
        }
    }
};
