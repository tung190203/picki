<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mini_participant_payments') && Schema::hasColumn('mini_participant_payments', 'user_id')) {
            DB::statement('ALTER TABLE mini_participant_payments MODIFY COLUMN user_id BIGINT UNSIGNED NULL');
        }
    }

    public function down(): void
    {
        // Keep nullable safely so existing guest payments without user_id are not broken
    }
};
