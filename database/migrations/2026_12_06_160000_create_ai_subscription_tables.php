<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->unsignedInteger('price_idr')->default(0);
            $table->unsignedSmallInteger('duration_days')->default(30);
            $table->unsignedInteger('daily_chat_limit')->nullable();
            $table->unsignedBigInteger('daily_token_limit')->nullable();
            $table->unsignedBigInteger('cycle_token_limit')->nullable();
            $table->json('allowed_modes');
            $table->string('max_thinking_effort', 16)->default('low');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->boolean('is_public')->default(true);
            $table->timestamps();
        });

        Schema::create('ai_payment_transactions', function (Blueprint $table): void {
            $table->id();
            $table->string('order_id', 64)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('ai_plans')->restrictOnDelete();
            $table->string('provider', 32)->default('midtrans');
            $table->unsignedInteger('amount_idr');
            $table->string('status', 24)->default('pending');
            $table->string('payment_type', 64)->nullable();
            $table->string('snap_token', 255)->nullable();
            $table->string('snap_redirect_url', 512)->nullable();
            $table->string('provider_transaction_id', 128)->nullable()->index();
            $table->string('provider_status_code', 16)->nullable();
            $table->string('fraud_status', 32)->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->json('raw_notification')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'created_at'], 'ai_payment_tx_user_status_created_idx');
        });

        Schema::create('user_ai_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('ai_plans')->restrictOnDelete();
            $table->string('status', 24)->default('active');
            $table->string('source', 32)->default('midtrans');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->unsignedBigInteger('token_limit_snapshot')->nullable();
            $table->unsignedInteger('daily_chat_limit_snapshot')->nullable();
            $table->unsignedBigInteger('daily_token_limit_snapshot')->nullable();
            $table->foreignId('payment_transaction_id')->nullable()->constrained('ai_payment_transactions')->nullOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'ends_at'], 'user_ai_subs_user_status_ends_idx');
        });

        Schema::create('ai_role_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->string('role_key', 32)->unique();
            $table->foreignId('plan_id')->nullable()->constrained('ai_plans')->nullOnDelete();
            $table->boolean('bypass_limits')->default(false);
            $table->unsignedInteger('custom_daily_chat_limit')->nullable();
            $table->unsignedBigInteger('custom_daily_token_limit')->nullable();
            $table->unsignedBigInteger('custom_cycle_token_limit')->nullable();
            $table->json('allowed_modes_override')->nullable();
            $table->string('max_thinking_effort_override', 16)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_affiliation_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('affiliation_template_id')->unique()->constrained('affiliation_templates')->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('ai_plans')->restrictOnDelete();
            $table->boolean('bypass_limits')->default(false);
            $table->unsignedInteger('custom_daily_chat_limit')->nullable();
            $table->unsignedBigInteger('custom_daily_token_limit')->nullable();
            $table->unsignedBigInteger('custom_cycle_token_limit')->nullable();
            $table->json('allowed_modes_override')->nullable();
            $table->string('max_thinking_effort_override', 16)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('ai_usage_ledgers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('period_type', 16);
            $table->string('period_key', 64);
            $table->unsignedInteger('chat_count')->default(0);
            $table->unsignedBigInteger('prompt_tokens')->default(0);
            $table->unsignedBigInteger('completion_tokens')->default(0);
            $table->unsignedBigInteger('total_tokens')->default(0);
            $table->timestamps();

            $table->unique(['user_id', 'period_type', 'period_key'], 'ai_usage_ledgers_user_period_unique');
        });

        Schema::table('ai_chat_runs', function (Blueprint $table): void {
            $table->string('usage_daily_key', 32)->nullable()->after('measured_model_calls');
            $table->string('usage_cycle_key', 64)->nullable()->after('usage_daily_key');
            $table->boolean('usage_chat_refunded')->default(false)->after('usage_cycle_key');
        });

        $now = now();
        $plans = config('ai_subscription.default_plans', []);
        foreach ($plans as $plan) {
            DB::table('ai_plans')->insert([
                'code' => $plan['code'],
                'name' => $plan['name'],
                'description' => $plan['description'] ?? null,
                'price_idr' => (int) $plan['price_idr'],
                'duration_days' => (int) $plan['duration_days'],
                'daily_chat_limit' => $plan['daily_chat_limit'],
                'daily_token_limit' => $plan['daily_token_limit'],
                'cycle_token_limit' => $plan['cycle_token_limit'],
                'allowed_modes' => json_encode($plan['allowed_modes'], JSON_THROW_ON_ERROR),
                'max_thinking_effort' => $plan['max_thinking_effort'],
                'sort_order' => (int) ($plan['sort_order'] ?? 0),
                'is_active' => (bool) ($plan['is_active'] ?? true),
                'is_public' => (bool) ($plan['is_public'] ?? true),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $proId = DB::table('ai_plans')->where('code', 'pro')->value('id');
        DB::table('ai_role_entitlements')->insert([
            [
                'role_key' => 'super_admin',
                'plan_id' => $proId,
                'bypass_limits' => true,
                'is_active' => true,
                'notes' => 'Default full AI access for Super Admin',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'role_key' => 'admin',
                'plan_id' => null,
                'bypass_limits' => false,
                'is_active' => false,
                'notes' => 'Optional AI override for Admin role',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::table('ai_chat_runs', function (Blueprint $table): void {
            $table->dropColumn(['usage_daily_key', 'usage_cycle_key', 'usage_chat_refunded']);
        });

        Schema::dropIfExists('ai_usage_ledgers');
        Schema::dropIfExists('ai_affiliation_entitlements');
        Schema::dropIfExists('ai_role_entitlements');
        Schema::dropIfExists('user_ai_subscriptions');
        Schema::dropIfExists('ai_payment_transactions');
        Schema::dropIfExists('ai_plans');
    }
};
