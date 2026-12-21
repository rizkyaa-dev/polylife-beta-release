<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            // Add all three columns atomically and refuse a table copy on MySQL.
            DB::statement('ALTER TABLE user_profiles
                ADD COLUMN phone_encrypted TEXT NULL,
                ADD COLUMN birth_month_day_encrypted TEXT NULL,
                ADD COLUMN birth_year SMALLINT UNSIGNED NULL,
                ALGORITHM=INSTANT');

            return;
        }

        Schema::table('user_profiles', function (Blueprint $table) {
            $table->text('phone_encrypted')->nullable();
            $table->text('birth_month_day_encrypted')->nullable();
            $table->unsignedSmallInteger('birth_year')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('user_profiles')->whereNotNull('phone_encrypted')
            ->orWhereNotNull('birth_month_day_encrypted')->orWhereNotNull('birth_year')->exists()) {
            throw new RuntimeException('Restore encrypted profile data before removing its columns.');
        }

        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropColumn(['phone_encrypted', 'birth_month_day_encrypted', 'birth_year']);
        });
    }
};
