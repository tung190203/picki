<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatch_sessions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('name')->nullable();
            $table->string('code', 32)->unique(); // dùng cho link TV: picki.vn/tv/<code>-1
            $table->json('tournament_ids'); // [id] (1 giải) hoặc [id1, id2, id3] (nhiều hạng mục/giải dùng chung sân)
            $table->string('scenario', 32)->nullable(); // overlap | alternate | two_then_mix | dedicated | group_per_court
            $table->unsignedTinyInteger('match_duration_minutes')->default(15); // 15 hoặc 20
            $table->unsignedTinyInteger('court_count')->default(4); // 1..8
            $table->json('court_configs')->nullable(); // [{court_no, name, referee_user_id, category_tournament_id?}] — override riêng phiên, không sửa thiết lập gốc
            $table->json('court_queues')->nullable(); // { "1": [match_id, ...], "2": [...] }
            $table->json('court_active_matches')->nullable(); // { "1": match_id|null, ... }
            $table->json('last_call_banner')->nullable(); // { court_no, match_id, code, category, team_a, team_b, called_at }
            $table->timestamp('started_at')->nullable();
            $table->boolean('is_started')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_sessions');
    }
};
