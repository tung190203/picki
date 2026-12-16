<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            if (!Schema::hasColumn('matches', 'decided_by')) {
                $table->string('decided_by', 20)->nullable()->after('winner_id');
            }
            if (!Schema::hasColumn('matches', 'mlp_home_games_won')) {
                $table->unsignedTinyInteger('mlp_home_games_won')->nullable()->after('decided_by');
            }
            if (!Schema::hasColumn('matches', 'mlp_away_games_won')) {
                $table->unsignedTinyInteger('mlp_away_games_won')->nullable()->after('mlp_home_games_won');
            }
        });
    }

    public function down(): void
    {
        Schema::table('matches', function (Blueprint $table) {
            $cols = array_filter(
                ['decided_by', 'mlp_home_games_won', 'mlp_away_games_won'],
                fn ($c) => Schema::hasColumn('matches', $c)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
