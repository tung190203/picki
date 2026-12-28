<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mini_participants') || !Schema::hasColumn('mini_participants', 'match_tier')) {
            return;
        }

        // Mở rộng match_tier từ ENUM('A','B') sang VARCHAR(30) để chứa cả hạng A/B và màu hạng cũ (3.5/2.5/1.5/1.0)
        DB::statement('ALTER TABLE mini_participants MODIFY COLUMN match_tier VARCHAR(30) NULL');

        // Backfill dữ liệu màu hạng cũ đang lưu ở modified_score (3.5/2.5/1.5/1.0) sang match_tier
        DB::statement("
            UPDATE mini_participants
            SET match_tier = CASE
                WHEN modified_score = 3.50 THEN '3.5'
                WHEN modified_score = 2.50 THEN '2.5'
                WHEN modified_score = 1.50 THEN '1.5'
                WHEN modified_score = 1.00 THEN '1.0'
                ELSE match_tier
            END
            WHERE match_tier IS NULL
              AND modified_score IN (3.50, 2.50, 1.50, 1.00)
        ");
    }

    public function down(): void
    {
        // Keep VARCHAR(30) safely so non-enum values are not truncated on rollback
    }
};
