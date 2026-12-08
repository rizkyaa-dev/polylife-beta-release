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
            $table->decimal('input_token_weight', 6, 2)->default(0.50)->after('monthly_token_limit');
            $table->decimal('output_token_weight', 6, 2)->default(2.00)->after('input_token_weight');
        });

        DB::table('ai_plans')->update([
            'input_token_weight' => 0.50,
            'output_token_weight' => 2.00,
        ]);
    }

    public function down(): void
    {
        Schema::table('ai_plans', function (Blueprint $table): void {
            $table->dropColumn(['input_token_weight', 'output_token_weight']);
        });
    }
};
