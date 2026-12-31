<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();

        if (Schema::hasTable('mini_participants') && Schema::hasColumn('mini_participants', 'payment_status')) {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `mini_participants` MODIFY COLUMN `payment_status` ENUM('pending', 'waiting_confirm', 'confirmed', 'cancelled') NOT NULL DEFAULT 'pending'");
            }

            // Backfill mini_participants đã nộp biên lai (status = paid) nhưng còn đang pending -> waiting_confirm
            if (Schema::hasTable('mini_participant_payments')) {
                DB::table('mini_participants')
                    ->where('payment_status', 'pending')
                    ->whereExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('mini_participant_payments')
                            ->whereColumn('mini_participant_payments.participant_id', 'mini_participants.id')
                            ->where('mini_participant_payments.status', 'paid');
                    })
                    ->update(['payment_status' => 'waiting_confirm']);
            }
        }

        if (Schema::hasTable('participants') && Schema::hasColumn('participants', 'payment_status')) {
            // Chuyển các bản ghi cũ đang dùng pay_pending -> waiting_confirm
            DB::table('participants')
                ->where('payment_status', 'pay_pending')
                ->update(['payment_status' => 'waiting_confirm']);

            // Backfill participants đã nộp biên lai (status = paid) nhưng còn đang pending -> waiting_confirm
            if (Schema::hasTable('tournament_participant_payments')) {
                DB::table('participants')
                    ->where('payment_status', 'pending')
                    ->whereExists(function ($q) {
                        $q->select(DB::raw(1))
                            ->from('tournament_participant_payments')
                            ->whereColumn('tournament_participant_payments.participant_id', 'participants.id')
                            ->where('tournament_participant_payments.status', 'paid');
                    })
                    ->update(['payment_status' => 'waiting_confirm']);
            }
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        if (Schema::hasTable('mini_participants') && Schema::hasColumn('mini_participants', 'payment_status')) {
            DB::table('mini_participants')
                ->where('payment_status', 'waiting_confirm')
                ->update(['payment_status' => 'pending']);

            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                DB::statement("ALTER TABLE `mini_participants` MODIFY COLUMN `payment_status` ENUM('pending', 'confirmed', 'cancelled') NOT NULL DEFAULT 'pending'");
            }
        }

        if (Schema::hasTable('participants') && Schema::hasColumn('participants', 'payment_status')) {
            DB::table('participants')
                ->where('payment_status', 'waiting_confirm')
                ->update(['payment_status' => 'pay_pending']);
        }
    }
};
