<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catatan_deletions', function (Blueprint $table) {
            // Preserve only the sync identity, never note contents or a foreign key to the removed row.
            $table->unsignedBigInteger('id')->primary();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->uuid('sync_uuid');
            $table->unsignedBigInteger('server_version');
            $table->timestamp('updated_at');
            $table->unique(['user_id', 'sync_uuid']);
            $table->index(['user_id', 'updated_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catatan_deletions');
    }
};
