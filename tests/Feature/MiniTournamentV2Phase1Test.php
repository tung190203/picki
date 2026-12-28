<?php

namespace Tests\Feature;

use App\Enums\PaymentStatusEnum;
use App\Events\MiniTournamentUpdated;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\CompetitionLocation;
use App\Models\MiniMatch;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTeam;
use App\Models\MiniTeamMember;
use App\Models\MiniTournament;
use App\Models\MiniTournamentAuditLog;
use App\Models\MiniTournamentMessage;
use App\Models\MiniTournamentRefund;
use App\Models\MiniTournamentStaff;
use App\Models\Sport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\TestCase;

class MiniTournamentV2Phase1Test extends TestCase
{
    use DatabaseTransactions;

    private Sport $sport;

    private CompetitionLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $this->location = CompetitionLocation::first() ?? CompetitionLocation::create([
            'name' => 'Sân Test V2',
            'address' => '123 Test Street',
        ]);
    }

    private function makeUser(string $name, bool $isGuest = false): User
    {
        static $idx = 1;

        return User::create([
            'full_name' => $name,
            'email' => 'v2_p1_' . ($idx++) . '_' . uniqid() . '@picki.test',
            'password' => bcrypt('password'),
            'gender' => 1,
            'is_guest' => $isGuest,
        ]);
    }

    private function makeTournament(User $owner, array $overrides = []): MiniTournament
    {
        $t = MiniTournament::create(array_merge([
            'created_by' => $owner->id,
            'sport_id' => $this->sport->id,
            'competition_location_id' => $this->location->id,
            'name' => 'Kèo V2 Test',
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'start_time' => now()->addHours(2),
            'end_time' => now()->addHours(4),
            'duration' => 120,
            'max_players' => 8,
            'has_fee' => true,
            'fee_amount' => 100000,
            'auto_split_fee' => false,
            'qr_code_url' => null,
            'status' => MiniTournament::STATUS_DRAFT,
            'lifecycle_status' => MiniTournament::LIFECYCLE_DRAFT,
            'match_format' => MiniTournament::MATCH_FORMAT_PARTNER_ROTATION,
        ], $overrides));

        MiniTournamentStaff::create([
            'mini_tournament_id' => $t->id,
            'user_id' => $owner->id,
            'role' => MiniTournamentStaff::ROLE_ADMIN,
        ]);

        return $t;
    }

    private function addParticipant(MiniTournament $t, ?User $user, array $overrides = []): MiniParticipant
    {
        return MiniParticipant::create(array_merge([
            'mini_tournament_id' => $t->id,
            'user_id' => $user?->id,
            'is_confirmed' => true,
            'slot_status' => MiniParticipant::SLOT_CONFIRMED,
            'attendance_status' => MiniParticipant::ATTENDANCE_NOT_ARRIVED,
            'payment_status' => PaymentStatusEnum::PENDING,
        ], $overrides));
    }

    public function test_split_info_fee_branding_and_publish_series_without_qr(): void
    {
        $owner = $this->makeUser('Owner A');
        $seriesId = (string) Str::uuid();

        $t1 = $this->makeTournament($owner, [
            'name' => 'Buổi 1',
            'recurrence_series_id' => $seriesId,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
        ]);
        $t2 = $this->makeTournament($owner, [
            'name' => 'Buổi 2',
            'recurrence_series_id' => $seriesId,
            'start_time' => now()->addDays(8),
            'end_time' => now()->addDays(8)->addHours(2),
        ]);

        // 1. Update fee without QR -> must succeed
        $this->actingAs($owner, 'api')
            ->patchJson("/api/mini-tournaments/{$t1->id}/fee", [
                'has_fee' => true,
                'fee_amount' => 120000,
                'qr_code_url' => null,
            ])
            ->assertOk();

        // 2. Update branding -> must succeed
        $this->actingAs($owner, 'api')
            ->patchJson("/api/mini-tournaments/{$t1->id}/branding", [
                'mode' => 'custom',
                'preset' => 'emerald',
                'bg_color' => '#10B981',
                'show_club_logo' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.branding.preset', 'emerald');

        // 3. Publish first occurrence in series without QR -> publishes BOTH t1 and t2
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t1->id}/publish")
            ->assertOk();

        $this->assertEquals(MiniTournament::LIFECYCLE_PUBLISHED, $t1->fresh()->lifecycle_status);
        $this->assertEquals(MiniTournament::LIFECYCLE_PUBLISHED, $t2->fresh()->lifecycle_status);

        // 4. Cannot shrink max_players below confirmed participants
        $p1 = $this->addParticipant($t1, $owner);
        $p2 = $this->addParticipant($t1, $this->makeUser('P2'));
        $p3 = $this->addParticipant($t1, $this->makeUser('P3'));

        $this->actingAs($owner, 'api')
            ->patchJson("/api/mini-tournaments/{$t1->id}/info", ['max_players' => 2])
            ->assertStatus(422);

        // 5. Unpublish works when published, blocked when playing
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t1->id}/unpublish")
            ->assertOk();
        $this->assertEquals(MiniTournament::LIFECYCLE_DRAFT, $t1->fresh()->lifecycle_status);

        $t1->update(['lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING]);
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t1->id}/unpublish")
            ->assertStatus(422);
    }

    public function test_close_reopen_and_cancel_series_with_auto_refund(): void
    {
        $owner = $this->makeUser('Owner B');
        $player = $this->makeUser('Player Paid');
        $seriesId = (string) Str::uuid();

        $t1 = $this->makeTournament($owner, [
            'name' => 'Buổi đã thu tiền 0 trận',
            'recurrence_series_id' => $seriesId,
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
            'status' => MiniTournament::STATUS_OPEN,
            'start_time' => now()->subHour(), // đã qua giờ bắt đầu
        ]);
        $t2 = $this->makeTournament($owner, [
            'name' => 'Buổi đã có trận xác nhận',
            'recurrence_series_id' => $seriesId,
            'lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING,
            'status' => MiniTournament::STATUS_OPEN,
            'start_time' => now()->addDays(7),
        ]);

        $p1 = $this->addParticipant($t1, $player);
        MiniParticipantPayment::create([
            'mini_tournament_id' => $t1->id,
            'participant_id' => $p1->id,
            'user_id' => $player->id,
            'amount' => 100000,
            'amount_due' => 100000,
            'amount_paid' => 100000,
            'status' => MiniParticipantPayment::STATUS_CONFIRMED,
            'payment_method' => MiniParticipantPayment::METHOD_TRANSFER,
        ]);

        // t2 has 1 completed match
        MiniMatch::create([
            'mini_tournament_id' => $t2->id,
            'status' => MiniMatch::STATUS_COMPLETED,
            'is_bye' => false,
        ]);

        // Cancel entire_series -> t1 cancelled + refund created; t2 skipped because has confirmed match
        $res = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t1->id}/cancel", ['scope' => 'entire_series'])
            ->assertOk();

        $res->assertJsonPath('data.cancelled_count', 1)
            ->assertJsonPath('data.refunds_created', 1);

        $this->assertEquals(MiniTournament::LIFECYCLE_CANCELLED, $t1->fresh()->lifecycle_status);
        $this->assertEquals(MiniTournament::LIFECYCLE_PLAYING, $t2->fresh()->lifecycle_status);
        $this->assertDatabaseHas('mini_tournament_refunds', [
            'mini_tournament_id' => $t1->id,
            'participant_id' => $p1->id,
            'amount' => 100000,
            'reason' => MiniTournamentRefund::REASON_EVENT_CANCELLED,
            'status' => MiniTournamentRefund::STATUS_PENDING,
        ]);

        // Close session on t2 (even with unplayed match & unpaid player) + reopen
        $unplayed = MiniMatch::create([
            'mini_tournament_id' => $t2->id,
            'status' => MiniMatch::STATUS_PENDING,
            'is_bye' => false,
        ]);

        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t2->id}/close-session")
            ->assertOk()
            ->assertJsonPath('data.dropped_unplayed_matches', 1);

        $this->assertEquals(MiniTournament::LIFECYCLE_CLOSED, $t2->fresh()->lifecycle_status);
        $this->assertSoftDeleted('mini_matches', ['id' => $unplayed->id]);
        $this->assertTrue(MiniTournamentMessage::where('mini_tournament_id', $t2->id)->exists());

        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t2->id}/reopen-session")
            ->assertOk();
        $this->assertEquals(MiniTournament::LIFECYCLE_PLAYING, $t2->fresh()->lifecycle_status);
    }

    public function test_delegation_across_series_blocks_guest_and_logs_audit(): void
    {
        $owner = $this->makeUser('Owner C');
        $treasurer = $this->makeUser('Treasurer');
        $guest = $this->makeUser('Guest User', true);
        $seriesId = (string) Str::uuid();

        $t1 = $this->makeTournament($owner, ['recurrence_series_id' => $seriesId]);
        $t2 = $this->makeTournament($owner, ['recurrence_series_id' => $seriesId]);

        // Guest cannot be assigned
        $this->actingAs($owner, 'api')
            ->patchJson("/api/mini-tournaments/{$t1->id}/delegation", [
                'treasurer_user_id' => $guest->id,
            ])
            ->assertStatus(422);

        // Real user assigned -> synced to both t1 & t2
        $this->actingAs($owner, 'api')
            ->patchJson("/api/mini-tournaments/{$t1->id}/delegation", [
                'treasurer_user_id' => $treasurer->id,
                'scoring_mode' => MiniTournament::SCORING_MODE_CLUB_MEMBERS,
            ])
            ->assertOk()
            ->assertJsonPath('data.updated_series_count', 2);

        $this->assertEquals($treasurer->id, $t2->fresh()->treasurer_user_id);
        $this->assertEquals(MiniTournament::SCORING_MODE_CLUB_MEMBERS, $t2->fresh()->scoring_mode);

        // Audit log viewable by owner
        $this->actingAs($owner, 'api')
            ->getJson("/api/mini-tournaments/{$t1->id}/audit-logs")
            ->assertOk();
        $this->assertTrue(MiniTournamentAuditLog::where('mini_tournament_id', $t1->id)->where('action', 'role_assigned')->exists());
    }

    public function test_attendance_waitlist_promotion_remove_refund_and_undo(): void
    {
        $owner = $this->makeUser('Owner D');
        $u1 = $this->makeUser('Player 1');
        $u2 = $this->makeUser('Waitlist 1');

        $t = $this->makeTournament($owner, [
            'max_players' => 2,
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
            'status' => MiniTournament::STATUS_OPEN,
        ]);

        $pOwner = $this->addParticipant($t, $owner);
        $p1 = $this->addParticipant($t, $u1);
        $pWait = $this->addParticipant($t, $u2, [
            'is_confirmed' => false,
            'slot_status' => MiniParticipant::SLOT_WAITLIST,
            'waitlist_position' => 1,
        ]);

        // Mark p1 absent BEFORE playing -> auto-promotes pWait
        $this->actingAs($owner, 'api')
            ->patchJson("/api/mini-tournaments/{$t->id}/participants/{$p1->id}/attendance", [
                'attendance_status' => MiniParticipant::ATTENDANCE_ABSENT,
            ])
            ->assertOk()
            ->assertJsonPath('data.promoted_waitlist_participant.id', $pWait->id);

        $this->assertEquals(MiniParticipant::SLOT_CONFIRMED, $pWait->fresh()->slot_status);

        // Owner cannot be removed
        $this->actingAs($owner, 'api')
            ->deleteJson("/api/mini-tournaments/{$t->id}/participants/{$pOwner->id}")
            ->assertStatus(422);

        // Paid participant removed -> auto-creates refund + undo_token -> undo restores participant & removes pending refund
        MiniParticipantPayment::create([
            'mini_tournament_id' => $t->id,
            'participant_id' => $p1->id,
            'user_id' => $u1->id,
            'amount' => 100000,
            'amount_due' => 100000,
            'amount_paid' => 100000,
            'status' => MiniParticipantPayment::STATUS_CONFIRMED,
            'payment_method' => MiniParticipantPayment::METHOD_CASH,
        ]);

        $delRes = $this->actingAs($owner, 'api')
            ->deleteJson("/api/mini-tournaments/{$t->id}/participants/{$p1->id}")
            ->assertOk();

        $undoToken = $delRes->json('data.undo_token');
        $refundId = $delRes->json('data.refund.id');
        $this->assertNotEmpty($undoToken);
        $this->assertNotEmpty($refundId);
        $this->assertSoftDeleted('mini_participants', ['id' => $p1->id]);

        // Undo remove
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/participants/undo", ['undo_token' => $undoToken])
            ->assertOk();

        $this->assertNotSoftDeleted('mini_participants', ['id' => $p1->id]);
        $this->assertDatabaseMissing('mini_tournament_refunds', ['id' => $refundId]);
    }

    public function test_ledger_idempotency_approve_split_remind_and_refund(): void
    {
        $owner = $this->makeUser('Owner E');
        $u1 = $this->makeUser('Player Cash');
        $u2 = $this->makeUser('Player Transfer');
        $u3 = $this->makeUser('Player Exempt');

        $t = $this->makeTournament($owner, [
            'has_fee' => true,
            'auto_split_fee' => true,
            'fee_amount' => 250000, // 250k / 3 = 83,333 -> round up 84,000
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
            'status' => MiniTournament::STATUS_OPEN,
        ]);

        $p1 = $this->addParticipant($t, $u1);
        $p2 = $this->addParticipant($t, $u2);
        $p3 = $this->addParticipant($t, $u3);

        // Idempotency test on record-payment
        $idempKey = (string) Str::uuid();
        $first = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/record-payment", [
                'participant_ids' => [$p1->id],
                'payment_method' => 'cash',
                'amount_paid' => 90000,
            ], ['Idempotency-Key' => $idempKey])
            ->assertOk();

        $second = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/record-payment", [
                'participant_ids' => [$p1->id],
                'payment_method' => 'cash',
                'amount_paid' => 90000,
            ], ['Idempotency-Key' => $idempKey])
            ->assertOk()
            ->assertHeader('X-Idempotent-Replay', 'true');

        $this->assertEquals($first->json('data.payment_ids'), $second->json('data.payment_ids'));

        // Exempt p3
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/exempt", ['participant_ids' => [$p3->id]])
            ->assertOk();

        // Transfer approval is idempotent (calling twice returns 200 both times!)
        $transferPayment = MiniParticipantPayment::create([
            'mini_tournament_id' => $t->id,
            'participant_id' => $p2->id,
            'user_id' => $u2->id,
            'amount' => 84000,
            'amount_due' => 84000,
            'amount_paid' => 84000,
            'status' => MiniParticipantPayment::STATUS_PAID,
            'payment_method' => MiniParticipantPayment::METHOD_TRANSFER,
        ]);

        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/approve-transfer/{$transferPayment->id}")
            ->assertOk()
            ->assertJsonPath('data.already_confirmed', false);

        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/approve-transfer/{$transferPayment->id}")
            ->assertOk()
            ->assertJsonPath('data.already_confirmed', true);

        // Recalculate split: 250,000 / 3 = 83,333 -> 84,000; p1 paid 90,000 -> balance_diff = +6,000
        $splitRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/recalculate-split")
            ->assertOk()
            ->assertJsonPath('data.fee_per_person', 84000);

        $p1Adj = collect($splitRes->json('data.adjustments'))->firstWhere('participant_id', $p1->id);
        $this->assertEquals(6000, $p1Adj['balance_diff']);

        // Remind cooldown 12h
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/remind", ['participant_ids' => [$p1->id]])
            ->assertOk()
            ->assertJsonPath('data.reminded.0', $p1->id);

        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/remind", ['participant_ids' => [$p1->id]])
            ->assertOk()
            ->assertJsonCount(1, 'data.cooldown_skipped');

        // Ledger summary check
        $this->actingAs($owner, 'api')
            ->getJson("/api/mini-tournaments/{$t->id}/ledger")
            ->assertOk()
            ->assertJsonPath('data.summary.cash_total', 90000)
            ->assertJsonPath('data.summary.transfer_total', 84000)
            ->assertJsonPath('data.summary.total_held', 174000);
    }

    public function test_flexible_scoring_draw_version_conflict_report_and_cron_reminder(): void
    {
        $owner = $this->makeUser('Owner F');
        $u1 = $this->makeUser('P1');
        $u2 = $this->makeUser('P2');
        $u3 = $this->makeUser('P3');
        $u4 = $this->makeUser('P4');

        $t = $this->makeTournament($owner, [
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
            'status' => MiniTournament::STATUS_OPEN,
            'end_time' => now()->subHours(3), // 3 hours past end_time
        ]);

        $this->addParticipant($t, $u1);
        $this->addParticipant($t, $u2);
        $this->addParticipant($t, $u3);
        $this->addParticipant($t, $u4);

        $team1 = MiniTeam::create(['name' => 'T1', 'mini_tournament_id' => $t->id]);
        MiniTeamMember::create(['mini_team_id' => $team1->id, 'user_id' => $u1->id]);
        MiniTeamMember::create(['mini_team_id' => $team1->id, 'user_id' => $u2->id]);

        $team2 = MiniTeam::create(['name' => 'T2', 'mini_tournament_id' => $t->id]);
        MiniTeamMember::create(['mini_team_id' => $team2->id, 'user_id' => $u3->id]);
        MiniTeamMember::create(['mini_team_id' => $team2->id, 'user_id' => $u4->id]);

        $match = MiniMatch::create([
            'mini_tournament_id' => $t->id,
            'team1_id' => $team1->id,
            'team2_id' => $team2->id,
            'status' => MiniMatch::STATUS_PENDING,
            'round_number' => 1,
            'is_bye' => false,
            'match_version' => 1,
        ]);

        // 1. Confirm a DRAW score (10-10) -> accepted, is_draw = true, leaderboard counts 1 match + 1 draw
        $drawRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-matches/{$match->id}/score", [
                'mode' => 'confirm',
                'match_version' => 1,
                'sets' => [['set_number' => 1, 'team1_score' => 10, 'team2_score' => 10]],
            ])
            ->assertOk()
            ->assertJsonPath('data.is_draw', true)
            ->assertJsonPath('data.match_version', 2);

        $lb = collect($drawRes->json('data.leaderboard.leaderboard'));
        $this->assertEquals(1, $lb->firstWhere('user_id', $u1->id)['total_matches']);
        $this->assertEquals(1, $lb->firstWhere('user_id', $u1->id)['draws']);

        // 2. Stale match_version=1 -> 409 VERSION_CONFLICT
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-matches/{$match->id}/score", [
                'mode' => 'confirm',
                'match_version' => 1,
                'sets' => [['set_number' => 1, 'team1_score' => 17, 'team2_score' => 15]],
            ])
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'VERSION_CONFLICT');

        // 3. Force overwrite with arbitrary over-cap score 17-15 -> succeeds & updates leaderboard immediately
        $editRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-matches/{$match->id}/score", [
                'mode' => 'confirm',
                'match_version' => 1,
                'force_overwrite' => true,
                'sets' => [['set_number' => 1, 'team1_score' => 17, 'team2_score' => 15]],
            ])
            ->assertOk()
            ->assertJsonPath('data.match_version', 3);

        $lbAfter = collect($editRes->json('data.leaderboard.leaderboard'));
        $this->assertEquals(1, $lbAfter->firstWhere('user_id', $u1->id)['wins']);
        $this->assertEquals(2, $lbAfter->firstWhere('user_id', $u1->id)['total_point_diff']);

        // 4. Participant reports wrong score -> waiting_confirm
        $this->actingAs($u3, 'api')
            ->postJson("/api/mini-matches/{$match->id}/report-score", ['note' => 'Sai điểm set 1'])
            ->assertOk();
        $this->assertEquals(MiniMatch::STATUS_WAITING_CONFIRM, $match->fresh()->status);

        // 5. Cron 2h unclosed reminder -> sends 1 notification, sets close_reminder_sent_at, NEVER auto-closes
        $this->assertEquals(MiniTournament::LIFECYCLE_PLAYING, $t->fresh()->lifecycle_status);
        $this->artisan('mini-tournaments:remind-unclosed')->assertExitCode(0);

        $t->refresh();
        $this->assertNotNull($t->close_reminder_sent_at);
        $this->assertEquals(MiniTournament::LIFECYCLE_PLAYING, $t->lifecycle_status);
    }

    public function test_man_3a_candidates_man_5_preview_leave_batch_guests_reject_transfer_save_v2_and_realtime(): void
    {
        Event::fake([MiniTournamentUpdated::class]);

        $owner = $this->makeUser('Owner G');
        $prevPlayer = $this->makeUser('Prev Session Player');
        $clubPlayer = $this->makeUser('Club Member Player');
        $waitPlayer = $this->makeUser('Waitlist Player');

        $club = Club::create([
            'name' => 'CLB V2 Test',
            'created_by' => $owner->id,
            'is_public' => true,
        ]);
        ClubMember::create([
            'club_id' => $club->id,
            'user_id' => $clubPlayer->id,
            'membership_status' => 'joined',
            'status' => 'active',
        ]);

        $seriesId = (string) Str::uuid();
        $prevT = $this->makeTournament($owner, [
            'name' => 'Buổi trước',
            'club_id' => $club->id,
            'recurrence_series_id' => $seriesId,
            'start_time' => now()->subDays(7),
            'end_time' => now()->subDays(7)->addHours(2),
            'lifecycle_status' => MiniTournament::LIFECYCLE_CLOSED,
            'status' => MiniTournament::STATUS_CLOSED,
        ]);
        $this->addParticipant($prevT, $prevPlayer);

        $t = $this->makeTournament($owner, [
            'name' => 'Buổi hiện tại',
            'club_id' => $club->id,
            'recurrence_series_id' => $seriesId,
            'start_time' => now()->addHours(4),
            'end_time' => now()->addHours(6),
            'max_players' => 2,
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
            'status' => MiniTournament::STATUS_OPEN,
        ]);

        // Màn 3A: candidates trả đủ 2 nhóm previous_session & same_club (không trùng người)
        $candRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-participants/candidates/{$t->id}", [
                'search' => '',
                'filters' => ['no_conflict' => true],
            ])
            ->assertOk();

        $groups = collect($candRes->json('data.groups'))->keyBy('key');
        $this->assertTrue($groups->has('previous_session'));
        $this->assertTrue($groups->has('same_club'));
        $this->assertEquals($prevPlayer->id, $groups['previous_session']['items'][0]['user']['id']);
        $this->assertEquals($clubPlayer->id, $groups['same_club']['items'][0]['user']['id']);

        // Series endpoint returns both occurrences
        $this->actingAs($owner, 'api')
            ->getJson("/api/mini-tournaments/{$t->id}/series")
            ->assertOk()
            ->assertJsonCount(2, 'data.occurrences');

        // Batch add guests (event_only, auto-increment max_players when full)
        $pOwner = $this->addParticipant($t, $owner);
        $p1 = $this->addParticipant($t, $prevPlayer);
        $pWait = $this->addParticipant($t, $waitPlayer, [
            'is_confirmed' => false,
            'slot_status' => MiniParticipant::SLOT_WAITLIST,
            'waitlist_position' => 1,
        ]);

        $batchRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/guests/batch", [
                'guest_scope' => 'event_only',
                'guests' => [
                    ['name' => 'Khách Minh', 'gender' => 1, 'estimated_level' => 2.5],
                    ['name' => 'Khách Lan', 'gender' => 2, 'estimated_level' => 2.2],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.max_players', 4);

        $guest1Id = $batchRes->json('data.guests.0.id');
        $guest2Id = $batchRes->json('data.guests.1.id');

        // Màn 5: schedule/preview cho 4 người -> tính ở server
        $previewRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/schedule/preview", [
                'match_format' => MiniTournament::MATCH_FORMAT_PARTNER_ROTATION,
                'minutes_per_match' => 15,
            ])
            ->assertOk();
        $this->assertGreaterThan(0, $previewRes->json('data.rounds_count'));
        $this->assertGreaterThan(0, $previewRes->json('data.matches_count'));

        // Màn 7: save-v2 dùng participant_id (kể cả guest không có user_id) + note + disable_scoring
        $saveRes = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/matches/save-v2", [
                'team1' => [$pOwner->id, $guest1Id],
                'team2' => [$p1->id, $guest2Id],
                'note' => 'Trận giao hữu thử vợt',
                'disable_scoring' => true,
                'action' => 'confirm',
                'sets' => [['set_number' => 1, 'team1_score' => 11, 'team2_score' => 7]],
            ])
            ->assertOk();

        $savedMatchId = $saveRes->json('data.match.id');
        $this->assertDatabaseHas('mini_matches', [
            'id' => $savedMatchId,
            'note' => 'Trận giao hữu thử vợt',
            'disable_scoring' => 1,
            'status' => MiniMatch::STATUS_COMPLETED,
        ]);

        // Reject transfer (giữ nút Từ chối ảnh chuyển khoản)
        $transfer = MiniParticipantPayment::create([
            'mini_tournament_id' => $t->id,
            'participant_id' => $p1->id,
            'user_id' => $prevPlayer->id,
            'amount' => 100000,
            'amount_due' => 100000,
            'amount_paid' => 100000,
            'status' => MiniParticipantPayment::STATUS_PAID,
            'payment_method' => MiniParticipantPayment::METHOD_TRANSFER,
        ]);

        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/ledger/reject-transfer/{$transfer->id}", [
                'admin_note' => 'Ảnh mờ không rõ số tiền',
            ])
            ->assertOk();
        $this->assertEquals(MiniParticipantPayment::STATUS_REJECTED, $transfer->fresh()->status);

        // Leave: p1 đã đóng tiền -> tự sinh khoản hoàn + tự đẩy dự bị #1 lên thay (khi chưa playing)
        $t->refresh();
        $t->update(['lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED]);
        $transfer->update(['status' => MiniParticipantPayment::STATUS_CONFIRMED, 'amount_paid' => 100000]);

        $leaveRes = $this->actingAs($prevPlayer, 'api')
            ->postJson("/api/mini-tournaments/{$t->id}/leave")
            ->assertOk();
        $this->assertNotNull($leaveRes->json('data.refund.id'));
        $this->assertEquals($pWait->id, $leaveRes->json('data.promoted_waitlist_participant_id'));

        // Realtime broadcast was dispatched!
        Event::assertDispatched(MiniTournamentUpdated::class);
    }
}
