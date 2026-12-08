<?php

namespace Database\Seeders;

use App\Models\AiPlan;
use App\Models\AiRoleEntitlement;
use Illuminate\Database\Seeder;

class AiSubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        foreach ((array) config('ai_subscription.default_plans', []) as $plan) {
            AiPlan::query()->updateOrCreate(
                ['code' => $plan['code']],
                [
                    'name' => $plan['name'],
                    'description' => $plan['description'] ?? null,
                    'price_idr' => (int) $plan['price_idr'],
                    'duration_days' => (int) $plan['duration_days'],
                    'daily_chat_limit' => $plan['daily_chat_limit'] ?? null,
                    'daily_token_limit' => $plan['daily_token_limit'] ?? null,
                    'cycle_token_limit' => $plan['cycle_token_limit'] ?? null,
                    'five_hour_token_limit' => $plan['five_hour_token_limit'] ?? null,
                    'weekly_token_limit' => $plan['weekly_token_limit'] ?? null,
                    'monthly_token_limit' => $plan['monthly_token_limit'] ?? null,
                    'input_token_weight' => $plan['input_token_weight'] ?? 0.5,
                    'output_token_weight' => $plan['output_token_weight'] ?? 2.0,
                    'allowed_modes' => $plan['allowed_modes'],
                    'max_thinking_effort' => $plan['max_thinking_effort'],
                    'sort_order' => (int) ($plan['sort_order'] ?? 0),
                    'is_active' => (bool) ($plan['is_active'] ?? true),
                    'is_public' => (bool) ($plan['is_public'] ?? true),
                ]
            );
        }

        $proId = AiPlan::query()->where('code', 'pro')->value('id');
        AiRoleEntitlement::query()->firstOrCreate(
            ['role_key' => 'super_admin'],
            [
                'plan_id' => $proId,
                'bypass_limits' => true,
                'is_active' => true,
                'notes' => 'Default full AI access for Super Admin',
            ]
        );
        AiRoleEntitlement::query()->firstOrCreate(
            ['role_key' => 'admin'],
            [
                'plan_id' => null,
                'bypass_limits' => false,
                'is_active' => false,
                'notes' => 'Optional AI override for Admin role',
            ]
        );
    }
}
