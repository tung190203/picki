<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('match_mlp_games', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_match_id')->constrained('matches')->cascadeOnDelete();
            $table->unsignedTinyInteger('game_no'); // 1..4 (hoặc 1..5), game cuối là dreambreaker nếu bật
            $table->string('game_type', 20); // women | men | mixed | dreambreaker
            $table->json('home_player_ids')->nullable(); // 2 ID (hoặc thứ tự 4 ID cho DB)
            $table->json('away_player_ids')->nullable();
            $table->unsignedSmallInteger('score_a')->default(0);
            $table->unsignedSmallInteger('score_b')->default(0);
            $table->foreignId('winner_team_id')->nullable()->constrained('teams')->nullOnDelete();
            $table->string('status', 20)->default('pending'); // pending | playing | done | skipped
            $table->foreignId('referee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['parent_match_id', 'game_no']);
            $table->index(['parent_match_id', 'status']);
        });

        Schema::create('match_mlp_game_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('match_mlp_game_id')->constrained('match_mlp_games')->cascadeOnDelete();
            $table->unsignedInteger('seq');
            $table->string('event_type', 30); // cfg | lineup | rally | gameSave | dbOrder | ...
            $table->json('payload')->nullable();
            $table->unsignedBigInteger('client_ts')->nullable();
            $table->timestamps();

            $table->unique(['match_mlp_game_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('match_mlp_game_events');
        Schema::dropIfExists('match_mlp_games');
    }
};
