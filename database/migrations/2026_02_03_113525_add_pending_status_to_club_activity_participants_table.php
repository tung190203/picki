<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE club_activity_participants MODIFY COLUMN status ENUM('pending', 'invited', 'accepted', 'declined', 'attended', 'absent') NOT NULL DEFAULT 'invited'");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement("ALTER TABLE club_activity_participants MODIFY COLUMN status ENUM('invited', 'accepted', 'declined', 'attended', 'absent') NOT NULL DEFAULT 'invited'");
    }
};
