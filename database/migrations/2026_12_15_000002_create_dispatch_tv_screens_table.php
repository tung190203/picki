<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatch_tv_screens', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('dispatch_session_id')->constrained('dispatch_sessions')->cascadeOnDelete();
            $table->unsignedTinyInteger('screen_no'); // 1..3
            $table->string('slug', 64)->unique(); // <session.code>-<screen_no>
            $table->string('display_mode', 32)->default('courts_all'); // courts_all | courts_first_half | courts_second_half | standings_all | standings_single | bracket | upcoming_schedule
            $table->unsignedBigInteger('category_tournament_id')->nullable(); // dùng khi display_mode = standings_single
            $table->timestamps();

            $table->unique(['dispatch_session_id', 'screen_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispatch_tv_screens');
    }
};
