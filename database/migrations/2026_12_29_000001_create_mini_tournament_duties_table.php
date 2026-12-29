<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('mini_tournament_duties')) {
            Schema::create('mini_tournament_duties', function (Blueprint $table) {
                $table->id();
                $table->foreignId('mini_tournament_id')->constrained('mini_tournaments')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('duty', 30); // treasurer | coordinator | referee
                $table->timestamps();

                $table->unique(['mini_tournament_id', 'user_id', 'duty'], 'mt_duties_unique');
                $table->index(['mini_tournament_id', 'duty'], 'mt_duties_event_duty_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mini_tournament_duties');
    }
};
