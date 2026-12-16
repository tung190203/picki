<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            if (!Schema::hasColumn('tournaments', 'play_format')) {
                $table->string('play_format', 20)->default('double')->after('participant')->index();
            }
        });

        // Chuyển dữ liệu cũ theo SPEC MLP Mục 7.1:
        // cá nhân -> single; đội 2 người -> double; đội >= 3 người -> team_rally.
        // Không giải cũ nào thành team_mlp.
        DB::table('tournaments')
            ->whereIn('participant', ['user', 'single'])
            ->update(['play_format' => 'single']);

        DB::table('tournaments')
            ->whereNotIn('participant', ['user', 'single'])
            ->where('player_per_team', '>=', 3)
            ->update(['play_format' => 'team_rally']);

        DB::table('tournaments')
            ->whereNotIn('participant', ['user', 'single'])
            ->where(function ($q) {
                $q->whereNull('player_per_team')->orWhere('player_per_team', '<', 3);
            })
            ->update(['play_format' => 'double']);
    }

    public function down(): void
    {
        Schema::table('tournaments', function (Blueprint $table) {
            if (Schema::hasColumn('tournaments', 'play_format')) {
                $table->dropColumn('play_format');
            }
        });
    }
};
