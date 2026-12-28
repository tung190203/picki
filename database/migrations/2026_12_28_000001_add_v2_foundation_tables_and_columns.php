<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Mở rộng mini_tournaments (vòng đời tường minh, giao việc theo chuỗi, nhận diện, slug)
        Schema::table('mini_tournaments', function (Blueprint $table) {
            if (!Schema::hasColumn('mini_tournaments', 'lifecycle_status')) {
                $table->string('lifecycle_status', 20)->default('published')->after('status')->index();
            }
            if (!Schema::hasColumn('mini_tournaments', 'started_at_actual')) {
                $table->timestamp('started_at_actual')->nullable()->after('end_time');
            }
            if (!Schema::hasColumn('mini_tournaments', 'closed_at_actual')) {
                $table->timestamp('closed_at_actual')->nullable()->after('started_at_actual');
            }
            if (!Schema::hasColumn('mini_tournaments', 'close_reminder_sent_at')) {
                $table->timestamp('close_reminder_sent_at')->nullable()->after('closed_at_actual');
            }
            if (!Schema::hasColumn('mini_tournaments', 'invite_auto_join')) {
                $table->boolean('invite_auto_join')->default(true)->after('auto_approve');
            }
            if (!Schema::hasColumn('mini_tournaments', 'scoring_mode')) {
                $table->string('scoring_mode', 20)->default('owner_only')->after('invite_auto_join');
            }
            if (!Schema::hasColumn('mini_tournaments', 'treasurer_user_id')) {
                $table->foreignId('treasurer_user_id')->nullable()->after('scoring_mode')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('mini_tournaments', 'coordinator_user_id')) {
                $table->foreignId('coordinator_user_id')->nullable()->after('treasurer_user_id')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('mini_tournaments', 'branding')) {
                $table->json('branding')->nullable()->after('poster');
            }
            if (!Schema::hasColumn('mini_tournaments', 'series_occurrence_index')) {
                $table->unsignedInteger('series_occurrence_index')->nullable()->after('recurrence_series_id');
            }
            if (!Schema::hasColumn('mini_tournaments', 'is_series_customized')) {
                $table->boolean('is_series_customized')->default(false)->after('series_occurrence_index');
            }
            if (!Schema::hasColumn('mini_tournaments', 'public_slug')) {
                $table->string('public_slug', 80)->nullable()->unique()->after('name');
            }
        });

        // Backfill lifecycle_status từ status + is_session_started hiện có
        if (Schema::hasTable('mini_tournaments') && Schema::hasColumn('mini_tournaments', 'lifecycle_status')) {
            DB::table('mini_tournaments')->where('status', 1)->update(['lifecycle_status' => 'draft']);
            DB::table('mini_tournaments')->where('status', 2)->where('is_session_started', true)->update(['lifecycle_status' => 'playing']);
            DB::table('mini_tournaments')->where('status', 2)->where(fn ($q) => $q->whereNull('is_session_started')->orWhere('is_session_started', false))->update(['lifecycle_status' => 'published']);
            DB::table('mini_tournaments')->where('status', 3)->update(['lifecycle_status' => 'closed']);
            DB::table('mini_tournaments')->where('status', 4)->update(['lifecycle_status' => 'cancelled']);
        }

        // 2. Mở rộng mini_participants (tách trạng thái chỗ vs có mặt + SoftDeletes cho Undo 6s)
        Schema::table('mini_participants', function (Blueprint $table) {
            if (!Schema::hasColumn('mini_participants', 'slot_status')) {
                $table->string('slot_status', 20)->default('confirmed')->after('is_confirmed')->index();
            }
            if (!Schema::hasColumn('mini_participants', 'waitlist_position')) {
                $table->unsignedInteger('waitlist_position')->nullable()->after('slot_status');
            }
            if (!Schema::hasColumn('mini_participants', 'attendance_status')) {
                $table->string('attendance_status', 20)->default('not_arrived')->after('checked_in_at')->index();
            }
            if (!Schema::hasColumn('mini_participants', 'guest_scope')) {
                $table->string('guest_scope', 20)->default('event_only')->after('is_guest');
            }
            if (!Schema::hasColumn('mini_participants', 'guest_registered_via_web')) {
                $table->boolean('guest_registered_via_web')->default(false)->after('guest_scope');
            }
            if (!Schema::hasColumn('mini_participants', 'device_fingerprint')) {
                $table->string('device_fingerprint', 100)->nullable()->after('guest_registered_via_web');
            }
            if (!Schema::hasColumn('mini_participants', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // Backfill slot_status & attendance_status
        if (Schema::hasTable('mini_participants') && Schema::hasColumn('mini_participants', 'slot_status')) {
            DB::table('mini_participants')->whereNotNull('declined_at')->update(['slot_status' => 'left']);
            DB::table('mini_participants')->whereNull('declined_at')->where('is_confirmed', true)->update(['slot_status' => 'confirmed']);
            DB::table('mini_participants')->whereNull('declined_at')->where('is_confirmed', false)->where('is_invited', true)->update(['slot_status' => 'invited']);
            DB::table('mini_participants')->whereNull('declined_at')->where('is_confirmed', false)->where(fn ($q) => $q->whereNull('is_invited')->orWhere('is_invited', false))->update(['slot_status' => 'pending']);

            DB::table('mini_participants')->where('is_absent', true)->update(['attendance_status' => 'absent']);
            DB::table('mini_participants')->where('is_absent', false)->whereNotNull('checked_in_at')->update(['attendance_status' => 'arrived']);
        }

        // 3. Mở rộng mini_participant_payments (tiền mặt vs chuyển khoản, trả hộ, mức phải trả, nhắc 12h)
        Schema::table('mini_participant_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('mini_participant_payments', 'amount_due')) {
                $table->unsignedInteger('amount_due')->default(0)->after('amount');
            }
            if (!Schema::hasColumn('mini_participant_payments', 'amount_paid')) {
                $table->unsignedInteger('amount_paid')->default(0)->after('amount_due');
            }
            if (!Schema::hasColumn('mini_participant_payments', 'payment_method')) {
                $table->string('payment_method', 20)->nullable()->after('status');
            }
            if (!Schema::hasColumn('mini_participant_payments', 'paid_by_user_id')) {
                $table->foreignId('paid_by_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('mini_participant_payments', 'recorded_by')) {
                $table->foreignId('recorded_by')->nullable()->after('confirmed_by')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('mini_participant_payments', 'reminded_at')) {
                $table->timestamp('reminded_at')->nullable()->after('confirmed_at');
            }
        });

        if (Schema::hasTable('mini_participant_payments')) {
            DB::table('mini_participant_payments')
                ->where('amount_due', 0)
                ->where('amount', '>', 0)
                ->update(['amount_due' => DB::raw('amount')]);
            DB::table('mini_participant_payments')
                ->where('status', 'confirmed')
                ->where('amount_paid', 0)
                ->where('amount', '>', 0)
                ->update([
                    'amount_paid' => DB::raw('amount'),
                    'payment_method' => DB::raw("COALESCE(payment_method, IF(receipt_image IS NOT NULL, 'transfer', 'cash'))"),
                ]);
        }

        // 4. Bảng mới mini_tournament_refunds (Khoản hoàn độc lập)
        if (!Schema::hasTable('mini_tournament_refunds')) {
            Schema::create('mini_tournament_refunds', function (Blueprint $table) {
                $table->id();
                $table->foreignId('mini_tournament_id')->constrained('mini_tournaments')->cascadeOnDelete();
                $table->foreignId('participant_id')->nullable()->constrained('mini_participants')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('payment_id')->nullable()->constrained('mini_participant_payments')->nullOnDelete();
                $table->string('participant_name', 150);
                $table->unsignedInteger('amount');
                $table->string('payment_method', 20)->default('transfer'); // cash | transfer
                $table->string('reason', 30)->default('removed_by_host'); // removed_by_host | player_left | event_cancelled | overpayment
                $table->string('status', 20)->default('pending')->index(); // pending | refunded | kept
                $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('resolved_at')->nullable();
                $table->string('note', 500)->nullable();
                $table->timestamps();

                $table->index(['mini_tournament_id', 'status']);
            });
        }

        // 5. Mở rộng mini_matches (match_version chống ghi đè, báo sai điểm, SoftDeletes cho Undo 6s)
        Schema::table('mini_matches', function (Blueprint $table) {
            if (!Schema::hasColumn('mini_matches', 'match_version')) {
                $table->unsignedInteger('match_version')->default(1)->after('status');
            }
            if (!Schema::hasColumn('mini_matches', 'score_reported_by')) {
                $table->foreignId('score_reported_by')->nullable()->after('match_version')->constrained('users')->nullOnDelete();
            }
            if (!Schema::hasColumn('mini_matches', 'score_reported_at')) {
                $table->timestamp('score_reported_at')->nullable()->after('score_reported_by');
            }
            if (!Schema::hasColumn('mini_matches', 'score_report_note')) {
                $table->string('score_report_note', 500)->nullable()->after('score_reported_at');
            }
            if (!Schema::hasColumn('mini_matches', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // 6. Bảng mới mini_tournament_audit_logs (Nhật ký kiểm toán kèo)
        if (!Schema::hasTable('mini_tournament_audit_logs')) {
            Schema::create('mini_tournament_audit_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('mini_tournament_id')->constrained('mini_tournaments')->cascadeOnDelete();
                $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('action', 50)->index();
                $table->string('target_type', 50)->nullable();
                $table->unsignedBigInteger('target_id')->nullable();
                $table->json('before_data')->nullable();
                $table->json('after_data')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['mini_tournament_id', 'created_at']);
            });
        }

        // 7. Bảng mới api_idempotency_keys (Chống bấm trùng)
        if (!Schema::hasTable('api_idempotency_keys')) {
            Schema::create('api_idempotency_keys', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id')->default(0);
                $table->string('idempotency_key', 64);
                $table->string('method', 10);
                $table->string('path', 255);
                $table->unsignedSmallInteger('status_code');
                $table->mediumText('response_body');
                $table->timestamp('expires_at')->index();
                $table->timestamps();

                $table->unique(['user_id', 'idempotency_key']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('api_idempotency_keys');
        Schema::dropIfExists('mini_tournament_audit_logs');
        Schema::dropIfExists('mini_tournament_refunds');

        Schema::table('mini_matches', function (Blueprint $table) {
            foreach (['score_reported_by'] as $fk) {
                if (Schema::hasColumn('mini_matches', $fk)) {
                    $table->dropForeign([$fk]);
                }
            }
            $cols = array_values(array_filter(['match_version', 'score_reported_by', 'score_reported_at', 'score_report_note', 'deleted_at'], fn ($c) => Schema::hasColumn('mini_matches', $c)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('mini_participant_payments', function (Blueprint $table) {
            foreach (['paid_by_user_id', 'recorded_by'] as $fk) {
                if (Schema::hasColumn('mini_participant_payments', $fk)) {
                    $table->dropForeign([$fk]);
                }
            }
            $cols = array_values(array_filter(['amount_due', 'amount_paid', 'payment_method', 'paid_by_user_id', 'recorded_by', 'reminded_at'], fn ($c) => Schema::hasColumn('mini_participant_payments', $c)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('mini_participants', function (Blueprint $table) {
            $cols = array_values(array_filter(['slot_status', 'waitlist_position', 'attendance_status', 'guest_scope', 'guest_registered_via_web', 'device_fingerprint', 'deleted_at'], fn ($c) => Schema::hasColumn('mini_participants', $c)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('mini_tournaments', function (Blueprint $table) {
            foreach (['treasurer_user_id', 'coordinator_user_id'] as $fk) {
                if (Schema::hasColumn('mini_tournaments', $fk)) {
                    $table->dropForeign([$fk]);
                }
            }
            $cols = array_values(array_filter([
                'lifecycle_status', 'started_at_actual', 'closed_at_actual', 'close_reminder_sent_at',
                'invite_auto_join', 'scoring_mode', 'treasurer_user_id', 'coordinator_user_id',
                'branding', 'series_occurrence_index', 'is_series_customized', 'public_slug',
            ], fn ($c) => Schema::hasColumn('mini_tournaments', $c)));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
