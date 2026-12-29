<?php

namespace Tests\Feature;

use App\Http\Resources\MiniTournamentResource;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\CompetitionLocation;
use App\Models\MiniMatch;
use App\Models\MiniParticipant;
use App\Models\MiniTeam;
use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use App\Models\Sport;
use App\Models\User;
use App\Notifications\MiniTournamentJoinRequestNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MiniTournamentV2Phase2CompatibilityTest extends TestCase
{
    use DatabaseTransactions;

    private Sport $sport;

    private CompetitionLocation $location;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $this->location = CompetitionLocation::first() ?? CompetitionLocation::create([
            'name' => 'Sân Test V2 Compat',
            'address' => '456 Compat Street',
        ]);
    }

    private function makeUser(string $name): User
    {
        static $idx = 1;

        return User::create([
            'full_name' => $name,
            'email' => 'v2_p2_' . ($idx++) . '_' . uniqid() . '@picki.test',
            'password' => bcrypt('password'),
            'gender' => 1,
        ]);
    }

    private function makeTournament(User $owner, array $overrides = []): MiniTournament
    {
        $t = MiniTournament::create(array_merge([
            'created_by' => $owner->id,
            'sport_id' => $this->sport->id,
            'competition_location_id' => $this->location->id,
            'name' => 'Kèo Compat Test',
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'start_time' => now()->addHours(3),
            'end_time' => now()->addHours(5),
            'duration' => 120,
            'max_players' => 2,
            'has_fee' => false,
            'status' => MiniTournament::STATUS_OPEN,
            'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
            'auto_approve' => true,
            'invite_auto_join' => true,
        ], $overrides));

        MiniTournamentStaff::create([
            'mini_tournament_id' => $t->id,
            'user_id' => $owner->id,
            'role' => MiniTournamentStaff::ROLE_ADMIN,
        ]);

        return $t;
    }

    public function test_join_and_confirm_overflow_into_waitlist_and_coalesce_join_notifications(): void
    {
        $owner = $this->makeUser('Owner W');
        $u1 = $this->makeUser('Join 1');
        $u2 = $this->makeUser('Join 2');
        $u3 = $this->makeUser('Join 3 Waitlist');

        // 1. Auto-approve tournament full at max_players=2 -> 3rd player auto-enters waitlist
        $t = $this->makeTournament($owner, ['max_players' => 2, 'auto_approve' => true]);
        MiniParticipant::create(['mini_tournament_id' => $t->id, 'user_id' => $owner->id, 'is_confirmed' => true, 'slot_status' => MiniParticipant::SLOT_CONFIRMED]);
        MiniParticipant::create(['mini_tournament_id' => $t->id, 'user_id' => $u1->id, 'is_confirmed' => true, 'slot_status' => MiniParticipant::SLOT_CONFIRMED]);

        $this->actingAs($u3, 'api')
            ->postJson("/api/mini-participants/join/{$t->id}")
            ->assertStatus(201)
            ->assertJsonPath('data.slot_status', MiniParticipant::SLOT_WAITLIST)
            ->assertJsonPath('data.waitlist_position', 1);

        // 2. Manual-approve tournament: 2 users join within 10 mins -> coalesced into 1 unread notification
        $tManual = $this->makeTournament($owner, ['max_players' => 1, 'auto_approve' => false]);
        MiniParticipant::create(['mini_tournament_id' => $tManual->id, 'user_id' => $owner->id, 'is_confirmed' => true, 'slot_status' => MiniParticipant::SLOT_CONFIRMED]);

        $this->actingAs($u1, 'api')->postJson("/api/mini-participants/join/{$tManual->id}")->assertStatus(201);
        $this->actingAs($u2, 'api')->postJson("/api/mini-participants/join/{$tManual->id}")->assertStatus(201);

        $notifs = DB::table('notifications')
            ->where('notifiable_id', $owner->id)
            ->where('type', MiniTournamentJoinRequestNotification::class)
            ->get()
            ->filter(fn ($row) => (int) (json_decode((string) $row->data, true)['mini_tournament_id'] ?? 0) === $tManual->id)
            ->values();

        $this->assertCount(1, $notifs);
        $notifData = json_decode((string) $notifs->first()->data, true);
        $this->assertEquals(2, $notifData['coalesced_count']);

        // 3. Confirm pending participant when already full -> goes to waitlist instead of failing
        $p1 = MiniParticipant::where('mini_tournament_id', $tManual->id)->where('user_id', $u1->id)->first();
        $this->actingAs($owner, 'api')
            ->postJson("/api/mini-participants/confirm/{$p1->id}")
            ->assertOk()
            ->assertJsonPath('data.slot_status', MiniParticipant::SLOT_WAITLIST);
    }

    public function test_invite_respects_invite_auto_join_for_acquaintances_only(): void
    {
        $owner = $this->makeUser('Owner Inv');
        $clubMate = $this->makeUser('Club Mate');
        $stranger = $this->makeUser('Stranger');

        $club = Club::create(['name' => 'CLB Invite', 'created_by' => $owner->id, 'is_public' => true]);
        ClubMember::create(['club_id' => $club->id, 'user_id' => $clubMate->id, 'membership_status' => 'joined', 'status' => 'active']);

        $t = $this->makeTournament($owner, [
            'club_id' => $club->id,
            'max_players' => 5,
            'invite_auto_join' => true,
        ]);

        $res = $this->actingAs($owner, 'api')
            ->postJson("/api/mini-participants/invite/{$t->id}", [
                'user_ids' => [$clubMate->id, $stranger->id],
            ])
            ->assertStatus(201);

        $res->assertJsonPath('data.joined_user_ids.0', $clubMate->id)
            ->assertJsonPath('data.invited_user_ids.0', $stranger->id);
    }

    public function test_private_masking_cancelled_share_link_collapse_series_and_store_publish_without_qr(): void
    {
        $owner = $this->makeUser('Owner S');
        $outsider = $this->makeUser('Outsider');

        // 1. Store with status=1, has_fee=true, no QR -> giữ nguyên draft (tôn trọng status: 1)
        $storeRes = $this->actingAs($owner, 'api')
            ->postJson('/api/mini-tournaments/store', [
                'sport_id' => $this->sport->id,
                'name' => 'Kèo Không QR Giữ Nháp',
                'play_mode' => 'casual',
                'format' => 'double',
                'gender' => MiniTournament::MIXED,
                'status' => MiniTournament::STATUS_DRAFT,
                'main_phone' => '0909123456',
                'start_time' => now()->addDays(2)->format('Y-m-d H:i:s'),
                'duration' => 120,
                'max_players' => 8,
                'has_fee' => true,
                'use_club_fund' => false,
                'fee_amount' => 100000,
            ])
            ->assertSuccessful();

        $createdId = $storeRes->json('data.id');
        $created = MiniTournament::find($createdId);
        $this->assertEquals(MiniTournament::LIFECYCLE_DRAFT, $created->lifecycle_status);
        $this->assertEquals(MiniTournament::STATUS_DRAFT, (int) $created->status);

        // 2. Cancelled public tournament can still be opened via show (share link)
        $cancelled = $this->makeTournament($owner, [
            'name' => 'Kèo Đã Huỷ',
            'status' => MiniTournament::STATUS_CANCELLED,
            'lifecycle_status' => MiniTournament::LIFECYCLE_CANCELLED,
            'is_private' => false,
        ]);
        $this->actingAs($outsider, 'api')
            ->getJson("/api/mini-tournaments/{$cancelled->id}")
            ->assertOk()
            ->assertJsonPath('data.lifecycle_status', MiniTournament::LIFECYCLE_CANCELLED);

        // 3. Private tournament masks sensitive fields for outsiders in MiniTournamentResource
        $privateT = $this->makeTournament($owner, [
            'is_private' => true,
            'main_phone' => '0909123456',
            'zalo_link' => 'https://zalo.me/g/secret',
        ]);
        $privateT->loadFullRelations();
        $req = Request::create('/api/mini-tournaments/' . $privateT->id, 'GET');
        $req->setUserResolver(fn () => $outsider);
        $masked = (new MiniTournamentResource($privateT))->toArray($req);
        $this->assertNull($masked['competition_location']);
        $this->assertNull($masked['main_phone']);
        $this->assertNull($masked['zalo_link']);
        $this->assertSame([], $masked['participants']);

        // 4. Index hides cancelled & collapses series when collapse_series=1
        $seriesId = (string) Str::uuid();
        $s1 = $this->makeTournament($owner, ['name' => 'Chuỗi Collapse Unique1', 'recurrence_series_id' => $seriesId, 'start_time' => now()->addDays(1)]);
        $s2 = $this->makeTournament($owner, ['name' => 'Chuỗi Collapse Unique1', 'recurrence_series_id' => $seriesId, 'start_time' => now()->addDays(8)]);

        $listFull = $this->actingAs($owner, 'api')
            ->postJson('/api/mini-tournaments/index', ['keyword' => 'Chuỗi Collapse Unique1'])
            ->assertOk();
        $this->assertCount(2, $listFull->json('data.mini_tournaments'));

        $listCollapsed = $this->actingAs($owner, 'api')
            ->postJson('/api/mini-tournaments/index', ['keyword' => 'Chuỗi Collapse Unique1', 'collapse_series' => true])
            ->assertOk();
        $this->assertCount(1, $listCollapsed->json('data.mini_tournaments'));
        $this->assertEquals($s1->id, $listCollapsed->json('data.mini_tournaments.0.id'));
    }

    public function test_three_independent_duties_not_cloned_referee_cannot_confirm_and_score_undo(): void
    {
        $owner = $this->makeUser('Admin Keo');
        $multiUser = $this->makeUser('Multi Duty');
        $referee = $this->makeUser('Referee Only');
        $seriesId = (string) Str::uuid();

        $t1 = $this->makeTournament($owner, ['recurrence_series_id' => $seriesId]);
        $t2 = $this->makeTournament($owner, ['recurrence_series_id' => $seriesId, 'start_time' => now()->addDays(7)]);

        // 1. Assign 2 duties (treasurer + coordinator) to 1 user -> NOT cloned to t2
        $this->actingAs($owner, 'api')
            ->putJson("/api/mini-tournaments/{$t1->id}/duties", [
                'user_id' => $multiUser->id,
                'duties' => ['treasurer', 'coordinator'],
            ])
            ->assertOk()
            ->assertJsonCount(2, 'data.duties');

        $this->assertDatabaseHas('mini_tournament_duties', [
            'mini_tournament_id' => $t1->id,
            'user_id' => $multiUser->id,
            'duty' => 'treasurer',
        ]);
        $this->assertDatabaseMissing('mini_tournament_duties', [
            'mini_tournament_id' => $t2->id,
            'user_id' => $multiUser->id,
        ]);

        // 2. Assign referee-only -> can draft score (200), CANNOT confirm score (403)
        $this->actingAs($owner, 'api')
            ->putJson("/api/mini-tournaments/{$t1->id}/duties", [
                'user_id' => $referee->id,
                'duties' => ['referee'],
            ])
            ->assertOk();

        $team1 = MiniTeam::create(['name' => 'T1', 'mini_tournament_id' => $t1->id]);
        $team2 = MiniTeam::create(['name' => 'T2', 'mini_tournament_id' => $t1->id]);
        $match = MiniMatch::create([
            'mini_tournament_id' => $t1->id,
            'team1_id' => $team1->id,
            'team2_id' => $team2->id,
            'status' => MiniMatch::STATUS_PENDING,
            'is_bye' => false,
            'match_version' => 1,
        ]);

        $this->actingAs($referee, 'api')
            ->postJson("/api/mini-matches/{$match->id}/score", [
                'mode' => 'draft',
                'sets' => [['set_number' => 1, 'team1_score' => 5, 'team2_score' => 3]],
            ])
            ->assertOk();
        $this->assertEquals(MiniMatch::STATUS_GOING_ON, $match->fresh()->status);

        $this->actingAs($referee, 'api')
            ->postJson("/api/mini-matches/{$match->id}/score", [
                'mode' => 'confirm',
                'sets' => [['set_number' => 1, 'team1_score' => 11, 'team2_score' => 7]],
            ])
            ->assertStatus(403);

        // 3. Coordinator confirms score -> gets undo_token -> undo restores previous status
        $confirmRes = $this->actingAs($multiUser, 'api')
            ->postJson("/api/mini-matches/{$match->id}/score", [
                'mode' => 'confirm',
                'sets' => [['set_number' => 1, 'team1_score' => 11, 'team2_score' => 7]],
            ])
            ->assertOk();

        $undoToken = $confirmRes->json('data.undo_token');
        $this->assertNotEmpty($undoToken);
        $this->assertEquals(MiniMatch::STATUS_COMPLETED, $match->fresh()->status);

        $this->actingAs($multiUser, 'api')
            ->postJson("/api/mini-tournaments/{$t1->id}/matches/undo", ['undo_token' => $undoToken])
            ->assertOk();

        $this->assertEquals(MiniMatch::STATUS_GOING_ON, $match->fresh()->status);
    }
}
