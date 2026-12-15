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
            DB::statement("ALTER TABLE matches MODIFY COLUMN status ENUM('pending', 'pending_confirmation', 'completed', 'disputed') DEFAULT 'pending'");
            DB::statement("ALTER TABLE matches MODIFY COLUMN live_status ENUM('waiting', 'playing', 'paused', 'timeout', 'between_sets', 'finish', 'cancelled') DEFAULT 'waiting'");
        }

        Schema::table('matches', function (Blueprint $table) {
            if (!Schema::hasColumn('matches', 'dispatch_code')) {
                $table->string('dispatch_code', 32)->nullable()->after('name_of_match');
            }
            if (!Schema::hasColumn('matches', 'paused_at')) {
                $table->timestamp('paused_at')->nullable()->after('started_at');
            }
            if (!Schema::hasColumn('matches', 'submitted_by')) {
                $table->foreignId('submitted_by')->nullable()->after('referee_id')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('matches', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }
            if (!Schema::hasColumn('matches', 'confirmed_by')) {
                $table->foreignId('confirmed_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('matches', 'confirmed_at')) {
                $table->timestamp('confirmed_at')->nullable()->after('confirmed_by');
            }
            if (!Schema::hasColumn('matches', 'dispatch_note')) {
                $table->string('dispatch_note', 500)->nullable()->after('confirmed_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            if (Schema::hasColumn('matches', 'submitted_by')) {
                $table->dropForeign(['submitted_by']);
            }
            if (Schema::hasColumn('matches', 'confirmed_by')) {
                $table->dropForeign(['confirmed_by']);
            }
            $dropCols = array_values(array_filter([
                'dispatch_code', 'paused_at', 'submitted_by', 'submitted_at', 'confirmed_by', 'confirmed_at', 'dispatch_note',
            ], fn ($c) => Schema::hasColumn('matches', $c)));
            if (!empty($dropCols)) {
                $table->dropColumn($dropCols);
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::table('matches')->where('status', 'pending_confirmation')->update(['status' => 'pending']);
            DB::table('matches')->where('live_status', 'paused')->update(['live_status' => 'playing']);
            DB::statement("ALTER TABLE matches MODIFY COLUMN status ENUM('pending', 'completed', 'disputed') DEFAULT 'pending'");
            DB::statement("ALTER TABLE matches MODIFY COLUMN live_status ENUM('waiting', 'playing', 'timeout', 'between_sets', 'finish', 'cancelled') DEFAULT 'waiting'");
        }
    }
};
