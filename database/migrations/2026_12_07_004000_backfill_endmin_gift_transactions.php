<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_ai_subscriptions') || ! Schema::hasTable('ai_payment_transactions')) {
            return;
        }

        DB::table('user_ai_subscriptions')
            ->where('source', 'endmin_grant')
            ->whereNull('payment_transaction_id')
            ->orderBy('id')
            ->chunkById(100, function ($subscriptions): void {
                foreach ($subscriptions as $sub) {
                    $createdAt = $sub->created_at ? Carbon::parse($sub->created_at) : now();
                    $paidAt = $sub->starts_at ? Carbon::parse($sub->starts_at) : $createdAt;
                    $orderId = 'PLAI-GIFT-'.$createdAt->format('YmdHis').'-'.$sub->user_id.'-S'.$sub->id;

                    $existingId = DB::table('ai_payment_transactions')
                        ->where('order_id', $orderId)
                        ->value('id');

                    $txId = $existingId ?: DB::table('ai_payment_transactions')->insertGetId([
                        'order_id' => $orderId,
                        'user_id' => $sub->user_id,
                        'plan_id' => $sub->plan_id,
                        'provider' => 'endmin_gift',
                        'amount_idr' => 0,
                        'status' => 'paid',
                        'payment_type' => 'gift',
                        'paid_at' => $paidAt,
                        'raw_notification' => json_encode([
                            'source' => 'endmin_grant',
                            'granted_by' => $sub->granted_by,
                            'notes' => $sub->notes,
                            'subscription_id' => $sub->id,
                        ], JSON_THROW_ON_ERROR),
                        'created_at' => $createdAt,
                        'updated_at' => $sub->updated_at ?? $createdAt,
                    ]);

                    DB::table('user_ai_subscriptions')
                        ->where('id', $sub->id)
                        ->update(['payment_transaction_id' => $txId]);
                }
            });
    }

    public function down(): void
    {
        // Pertahankan riwayat transaksi gift yang sudah dibuat.
    }
};
