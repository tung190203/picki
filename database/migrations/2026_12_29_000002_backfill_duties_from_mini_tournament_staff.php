<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mini_tournament_duties') || !Schema::hasTable('mini_tournament_staff')) {
            return;
        }

        $now = now();

        // 1. BTC cũ (role = 2) -> coordinator
        DB::statement("
            INSERT IGNORE INTO mini_tournament_duties (mini_tournament_id, user_id, duty, created_at, updated_at)
            SELECT mini_tournament_id, user_id, 'coordinator', ?, ?
            FROM mini_tournament_staff
            WHERE role = 2 AND user_id IS NOT NULL
        ", [$now, $now]);

        // 2. Trọng tài cũ (role = 3) -> referee
        DB::statement("
            INSERT IGNORE INTO mini_tournament_duties (mini_tournament_id, user_id, duty, created_at, updated_at)
            SELECT mini_tournament_id, user_id, 'referee', ?, ?
            FROM mini_tournament_staff
            WHERE role = 3 AND user_id IS NOT NULL
        ", [$now, $now]);

        // 3. Đồng admin cũ (role = 1 nhưng không phải người tạo kèo created_by) -> treasurer + coordinator
        DB::statement("
            INSERT IGNORE INTO mini_tournament_duties (mini_tournament_id, user_id, duty, created_at, updated_at)
            SELECT s.mini_tournament_id, s.user_id, 'treasurer', ?, ?
            FROM mini_tournament_staff s
            INNER JOIN mini_tournaments t ON t.id = s.mini_tournament_id
            WHERE s.role = 1 AND s.user_id IS NOT NULL AND s.user_id != t.created_by
        ", [$now, $now]);

        DB::statement("
            INSERT IGNORE INTO mini_tournament_duties (mini_tournament_id, user_id, duty, created_at, updated_at)
            SELECT s.mini_tournament_id, s.user_id, 'coordinator', ?, ?
            FROM mini_tournament_staff s
            INNER JOIN mini_tournaments t ON t.id = s.mini_tournament_id
            WHERE s.role = 1 AND s.user_id IS NOT NULL AND s.user_id != t.created_by
        ", [$now, $now]);
    }

    public function down(): void
    {
        // Backfill data migration — no destructive rollback
    }
};
