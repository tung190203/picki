<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatch_logs', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('dispatch_session_id')->constrained('dispatch_sessions')->cascadeOnDelete();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name', 120)->nullable();
            $table->string('event_type', 32); // scenario_applied | match_called | announced | moved_up | court_transferred | match_paused | match_resumed | result_submitted | result_confirmed
            $table->unsignedBigInteger('match_id')->nullable()->index();
            $table->unsignedTinyInteger('court_no')->nullable();
            $table->text('message');
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['dispatch_session_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_logs');
    }
};
