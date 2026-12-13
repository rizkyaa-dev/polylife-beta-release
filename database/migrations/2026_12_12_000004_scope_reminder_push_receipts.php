<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reminder_push_logs', function (Blueprint $table) {
            $table->bigInteger('deadline_epoch')->nullable();
            $table->json('delivered_subscription_ids')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reminder_push_logs', function (Blueprint $table) {
            $table->dropColumn(['deadline_epoch', 'delivered_subscription_ids']);
        });
    }
};
