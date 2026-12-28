<?php

namespace Tests\Feature;

use App\Enums\PaymentStatusEnum;
use App\Http\Resources\ListTournamentResource;
use App\Http\Resources\MiniTournamentResource;
use App\Http\Resources\UserResource;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\CompetitionLocation;
use App\Models\Matches;
use App\Models\MiniParticipant;
use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentStaff;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\UserSport;
use App\Models\UserSportScore;
use App\Services\Chatbot\GeminiService;
use App\Services\EventEditGuardService;
use App\Services\MiniTournamentService;
use App\Services\RoundRobinSchedulerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class WebAcceptanceFlowsTest extends TestCase
{
    use DatabaseTransactions;

    private Sport $sport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
    }

    private function makeUser(string $name, ?string $email = null): User
    {
        static $i = 1;

        return User::create([
            'full_name' => $name,
            'email' => $email ?? ('web_acc_' . ($i++) . '_' . uniqid() . '@picki.test'),
            'password' => bcrypt('password'),
            'gender' => 1,
        ]);
    }

    private function makeLocation(): CompetitionLocation
    {
        return CompetitionLocation::first() ?? CompetitionLocation::create([
            'name' => 'Sân Test Acceptance',
            'address' => '123 Test Street',
            'latitude' => 21.0285,
            'longitude' => 105.8542,
        ]);
    }

    private function makeTeam(Tournament $t, string $name, array $users): Team
    {
        $team = Team::create(['tournament_id' => $t->id, 'name' => $name]);
        foreach ($users as $u) {
            DB::table('team_members')->insert([
                'team_id' => $team->id,
                'user_id' => $u->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $team;
    }

    public function test_gd13_n44_gd10_tournament_create_edit_and_club_privacy(): void
    {
        $organizer = $this->makeUser('BTC Nghiệm Thu');
        $location = $this->makeLocation();

        $club = Club::create([
            'name' => 'CLB Nghiệm Thu ' . uniqid(),
            'address' => 'Hà Nội',
            'created_by' => $organizer->id,
        ]);
        ClubMember::create([
            'club_id' => $club->id,
            'user_id' => $organizer->id,
            'role' => 'admin',
            'status' => 'active',
        ]);

        // GD-13: Tạo giải có is_public_branch = true, is_private = true, gắn club_id
        $createRes = $this->actingAs($organizer, 'api')->postJson('/api/tournaments/store', [
            'name' => '[TEST] Giải Nghiệm Thu GD13',
            'sport_id' => $this->sport->id,
            'competition_location_id' => $location->id,
            'club_id' => $club->id,
            'start_date' => now()->addDay()->format('Y-m-d H:i:s'),
            'duration' => 1440,
            'participant' => 'team',
            'player_per_team' => 2,
            'max_team' => 8,
            'is_private' => true,
            'is_public_branch' => true,
            'enable_dupr' => false,
            'enable_vndupr' => false,
            'main_phone' => '0912345678',
        ]);

        $createRes->assertSuccessful();
        $tournamentId = $createRes->json('data.id');
        $this->assertNotNull($tournamentId);

        // GD-13: GET chi tiết trả đúng top-level club_id và is_public_branch = true
        $showRes = $this->actingAs($organizer, 'api')->getJson("/api/tournaments/{$tournamentId}");
        $showRes->assertSuccessful();
        $this->assertTrue((bool) $showRes->json('data.is_public_branch'));
        $this->assertEquals($club->id, $showRes->json('data.club_id'));
        $this->assertEquals($club->id, $showRes->json('data.club.id'));

        // N44: Sửa giải gửi main_phone = null không bị lỗi 422 "Số điện thoại chính phải là chuỗi ký tự"
        $updateRes = $this->actingAs($organizer, 'api')->postJson("/api/tournaments/update/{$tournamentId}", [
            'name' => '[TEST] Giải Nghiệm Thu GD13 Updated',
            'main_phone' => null,
        ]);
        $updateRes->assertSuccessful();

        // GD-10: ListTournamentResource trả is_private = true & is_public = false cho giải riêng tư
        $tournament = Tournament::findOrFail($tournamentId);
        $listPayload = (new ListTournamentResource($tournament))->toArray(Request::create('/'));
        $this->assertTrue($listPayload['is_private']);
        $this->assertFalse($listPayload['is_public']);
    }

    public function test_gd23_tt01_tt04_elimination_round_names_and_confirm_flow(): void
    {
        $organizer = $this->makeUser('BTC Chấm Điểm');
        $p1 = $this->makeUser('VĐV 1');
        $p2 = $this->makeUser('VĐV 2');
        $p3 = $this->makeUser('VĐV 3');
        $p4 = $this->makeUser('VĐV 4');

        $t = Tournament::create([
            'name' => '[TEST] Giải Loại Trực Tiếp 4 Đội',
            'sport_id' => $this->sport->id,
            'start_date' => now(),
            'duration' => 120,
            'status' => Tournament::OPEN,
            'participant' => 'team',
            'player_per_team' => 1,
            'max_team' => 4,
            'created_by' => $organizer->id,
        ]);
        TournamentStaff::create([
            'tournament_id' => $t->id,
            'user_id' => $organizer->id,
            'role' => TournamentStaff::ROLE_ORGANIZER,
        ]);

        $type = TournamentType::createWithFormat($t->id, TournamentType::FORMAT_ELIMINATION, [
            'match_rules' => [[
                'sets_per_match' => 1,
                'points_to_win_set' => 11,
                'winning_rule' => 1,
                'max_points' => 11,
            ]],
        ]);

        $t1 = $this->makeTeam($t, 'Đội 1', [$p1]);
        $t2 = $this->makeTeam($t, 'Đội 2', [$p2]);
        $t3 = $this->makeTeam($t, 'Đội 3', [$p3]);
        $t4 = $this->makeTeam($t, 'Đội 4', [$p4]);

        $semi = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 1,
            'bracket_type' => 'main',
            'home_team_id' => $t1->id,
            'away_team_id' => $t2->id,
            'status' => Matches::STATUS_PENDING,
            'live_status' => Matches::LIVE_STATUS_WAITING,
        ]);
        $final = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 2,
            'bracket_type' => 'main',
            'home_team_id' => $t3->id,
            'away_team_id' => $t4->id,
            'status' => Matches::STATUS_PENDING,
            'live_status' => Matches::LIVE_STATUS_WAITING,
        ]);
        $third = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 2,
            'bracket_type' => 'main',
            'is_third_place' => true,
            'home_team_id' => $t1->id,
            'away_team_id' => $t4->id,
            'status' => Matches::STATUS_PENDING,
            'live_status' => Matches::LIVE_STATUS_WAITING,
        ]);

        // GD-23 / B1-3: Tên vòng chuẩn cho Bán kết, Chung kết, Tranh hạng 3
        $semiRes = $this->actingAs($organizer, 'api')->getJson("/api/matches/detail/{$semi->id}");
        $semiRes->assertSuccessful();
        $this->assertEquals('Bán kết', $semiRes->json('data.round_name'));

        $finalRes = $this->actingAs($organizer, 'api')->getJson("/api/matches/detail/{$final->id}");
        $finalRes->assertSuccessful();
        $this->assertEquals('Chung kết', $finalRes->json('data.round_name'));

        $thirdRes = $this->actingAs($organizer, 'api')->getJson("/api/matches/detail/{$third->id}");
        $thirdRes->assertSuccessful();
        $this->assertEquals('Tranh hạng 3', $thirdRes->json('data.round_name'));

        // TT-01 + TT-04/N33: Lưu 5-3 → sửa 11-9 → xác nhận → ghi nhận confirmed_at & confirmed_by
        $this->actingAs($organizer, 'api')->postJson("/api/matches/update/{$semi->id}", [
            'court' => 1,
            'results' => [
                ['set_number' => 1, 'team_id' => $t1->id, 'score' => 5],
                ['set_number' => 1, 'team_id' => $t2->id, 'score' => 3],
            ],
        ])->assertSuccessful();

        $this->actingAs($organizer, 'api')->postJson("/api/matches/update/{$semi->id}", [
            'court' => 1,
            'results' => [
                ['set_number' => 1, 'team_id' => $t1->id, 'score' => 11],
                ['set_number' => 1, 'team_id' => $t2->id, 'score' => 9],
            ],
        ])->assertSuccessful();

        $this->actingAs($organizer, 'api')
            ->postJson("/api/matches/confirm-result/{$semi->id}")
            ->assertSuccessful();

        $afterConfirm = $this->actingAs($organizer, 'api')->getJson("/api/matches/detail/{$semi->id}");
        $afterConfirm->assertSuccessful();
        $this->assertEquals(Matches::STATUS_COMPLETED, $afterConfirm->json('data.legs.0.status'));
        $this->assertNotNull($afterConfirm->json('data.legs.0.confirmed_at'));
        $this->assertEquals($organizer->id, $afterConfirm->json('data.legs.0.confirmed_by.id'));
        $this->assertEquals('BTC Chấm Điểm', $afterConfirm->json('data.legs.0.confirmed_by.name'));

        // Sau khi chốt: chặn sửa điểm
        $editLocked = $this->actingAs($organizer, 'api')->postJson("/api/matches/update/{$semi->id}", [
            'court' => 1,
            'results' => [
                ['set_number' => 1, 'team_id' => $t1->id, 'score' => 11],
                ['set_number' => 1, 'team_id' => $t2->id, 'score' => 0],
            ],
        ]);
        $this->assertGreaterThanOrEqual(400, $editLocked->getStatusCode());
    }

    public function test_ke15_mini_tournament_resource_returns_play_mode_and_format_text(): void
    {
        $host = $this->makeUser('Chủ Kèo');
        $location = $this->makeLocation();

        $mini = MiniTournament::create([
            'name' => '[TEST] Kèo Nghiệm Thu KE15',
            'sport_id' => $this->sport->id,
            'competition_location_id' => $location->id,
            'start_time' => now()->addHours(2),
            'duration' => 120,
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'max_players' => 8,
            'set_number' => 1,
            'base_points' => 11,
            'points_difference' => 1,
            'max_points' => 11,
            'apply_rule' => true,
            'status' => MiniTournament::STATUS_OPEN,
            'created_by' => $host->id,
        ]);

        $payload = (new MiniTournamentResource($mini))->toArray(Request::create('/'));
        $this->assertEquals('Giải trí', $payload['play_mode_text']);
        $this->assertNotEmpty($payload['format_text']);
        $this->assertEquals(1, $payload['points_difference']);
        $this->assertEquals(11, $payload['max_points']);
    }

    public function test_tk02_search_user_by_email_and_1404_search_past_tournament_by_keyword(): void
    {
        $uniqueEmail = 'thang_acc_' . uniqid() . '@picki.test';
        $targetUser = $this->makeUser('Nguyễn Văn Test', $uniqueEmail);
        $searcher = $this->makeUser('Người Tìm Kiếm');

        // TK-02: Tìm user theo email
        $userSearchRes = $this->actingAs($searcher, 'api')->getJson('/api/search?tab=user&sub_tab=all&keyword=' . urlencode($uniqueEmail));
        $userSearchRes->assertSuccessful();
        $foundUserIds = collect($userSearchRes->json('data.data'))->pluck('id')->all();
        $this->assertContains($targetUser->id, $foundUserIds);

        // 1404: Giải đã kết thúc vẫn tìm thấy khi gõ keyword
        $uniqueTourName = 'Giao lưu cuối năm ' . uniqid();
        $pastTournament = Tournament::create([
            'name' => $uniqueTourName,
            'sport_id' => $this->sport->id,
            'start_date' => now()->subDays(5),
            'end_date' => now()->subDays(4),
            'duration' => 1440,
            'status' => Tournament::OPEN,
            'is_private' => false,
            'participant' => 'team',
            'player_per_team' => 2,
            'max_team' => 8,
            'created_by' => $searcher->id,
        ]);

        $tourSearchRes = $this->actingAs($searcher, 'api')->getJson('/api/search?tab=tournament&sub_tab=all&keyword=' . urlencode($uniqueTourName));
        $tourSearchRes->assertSuccessful();
        $foundTourIds = collect($tourSearchRes->json('data.data'))->pluck('id')->all();
        $this->assertContains($pastTournament->id, $foundTourIds);
    }

    public function test_tk03_chatbot_routes_web_how_to_question_to_guide_not_tournament_search(): void
    {
        $service = app(GeminiService::class);
        $result = $service->chat('Làm sao để nhập điểm trận đấu trong giải trên web?', []);
        $reply = is_array($result) ? ($result['reply'] ?? '') : (string) $result;

        $this->assertNotEmpty($reply);
        $this->assertStringContainsString('nhập điểm', mb_strtolower($reply));
        $this->assertStringNotContainsString('chưa có giải đấu mới phù hợp', mb_strtolower($reply));
        $this->assertStringNotContainsString('nhân viên hỗ trợ', mb_strtolower($reply));
    }

    public function test_section_c_r1_max_points_gd03_empty_team_gd09_draft_cl01_club_delete_and_ke17_guest(): void
    {
        $organizer = $this->makeUser('BTC Section C');
        $p1 = $this->makeUser('VĐV C1');
        $p2 = $this->makeUser('VĐV C2');
        $location = $this->makeLocation();

        // 1. GD-09 + R1/KE-03 + GD-03: Giải DRAFT (status = 1) với max_points = 11
        $draftTour = Tournament::create([
            'name' => '[TEST] Giải Nháp Riêng Tư',
            'sport_id' => $this->sport->id,
            'start_date' => now(),
            'duration' => 120,
            'status' => Tournament::DRAFT,
            'is_private' => true,
            'participant' => 'team',
            'player_per_team' => 1,
            'max_team' => 2,
            'created_by' => $organizer->id,
        ]);
        TournamentStaff::create([
            'tournament_id' => $draftTour->id,
            'user_id' => $organizer->id,
            'role' => TournamentStaff::ROLE_ORGANIZER,
        ]);
        $type = TournamentType::createWithFormat($draftTour->id, TournamentType::FORMAT_ELIMINATION, [
            'match_rules' => [[
                'sets_per_match' => 1,
                'points_to_win_set' => 11,
                'winning_rule' => 2,
                'max_points' => 11,
            ]],
        ]);

        $t1 = $this->makeTeam($draftTour, 'Đội Thật 1', [$p1]);
        $t2 = $this->makeTeam($draftTour, 'Đội Thật 2', [$p2]);
        $emptyTeam = Team::create(['tournament_id' => $draftTour->id, 'name' => 'Đội Trống']);

        $match = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 1,
            'bracket_type' => 'main',
            'home_team_id' => $t1->id,
            'away_team_id' => $t2->id,
            'status' => Matches::STATUS_PENDING,
            'live_status' => Matches::LIVE_STATUS_WAITING,
        ]);

        // R1/KE-03: Lưu 12-10 khi max_points = 11 phải bị chặn 422
        $overMax = $this->actingAs($organizer, 'api')->postJson("/api/matches/update/{$match->id}", [
            'court' => 1,
            'results' => [
                ['set_number' => 1, 'team_id' => $t1->id, 'score' => 12],
                ['set_number' => 1, 'team_id' => $t2->id, 'score' => 10],
            ],
        ]);
        $overMax->assertStatus(422);

        // Cap 11-10 hợp lệ khi max_points = 11 → confirm thành công, và giải DRAFT KHÔNG tự công bố (GD-09)
        $this->actingAs($organizer, 'api')->postJson("/api/matches/update/{$match->id}", [
            'court' => 1,
            'results' => [
                ['set_number' => 1, 'team_id' => $t1->id, 'score' => 11],
                ['set_number' => 1, 'team_id' => $t2->id, 'score' => 10],
            ],
        ])->assertSuccessful();
        $this->actingAs($organizer, 'api')->postJson("/api/matches/confirm-result/{$match->id}")->assertSuccessful();
        $this->assertEquals(Tournament::DRAFT, (int) $draftTour->fresh()->status);

        // GD-03: Trận có đội trống bị chặn confirm
        $emptyMatch = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 1,
            'bracket_type' => 'main',
            'home_team_id' => $t1->id,
            'away_team_id' => $emptyTeam->id,
            'status' => Matches::STATUS_PENDING,
            'live_status' => Matches::LIVE_STATUS_WAITING,
        ]);
        $confirmEmpty = $this->actingAs($organizer, 'api')->postJson("/api/matches/confirm-result/{$emptyMatch->id}");
        $confirmEmpty->assertStatus(422);

        // 2. CL-01: Chủ CLB là TK thường không được xoá thẳng CLB (403)
        $club = Club::create([
            'name' => 'CLB Test CL01 ' . uniqid(),
            'address' => 'Hà Nội',
            'created_by' => $organizer->id,
        ]);
        ClubMember::create([
            'club_id' => $club->id,
            'user_id' => $organizer->id,
            'role' => 'admin',
            'status' => 'active',
        ]);
        $delClubRes = $this->actingAs($organizer, 'api')->deleteJson("/api/clubs/{$club->id}");
        $delClubRes->assertStatus(403);

        // 3. KE-17: Kèo có khách trả has_guest = true & is_rated = false
        $mini = MiniTournament::create([
            'name' => '[TEST] Kèo Có Khách KE17',
            'sport_id' => $this->sport->id,
            'competition_location_id' => $location->id,
            'start_time' => now()->addHours(2),
            'duration' => 120,
            'play_mode' => MiniTournament::PLAY_MODE_COMPETITION,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'max_players' => 8,
            'status' => MiniTournament::STATUS_OPEN,
            'created_by' => $organizer->id,
        ]);
        DB::table('mini_participants')->insert([
            'mini_tournament_id' => $mini->id,
            'user_id' => null,
            'is_guest' => true,
            'guest_name' => 'Khách Test',
            'is_confirmed' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $miniPayload = (new MiniTournamentResource($mini->fresh('participants')))->toArray(Request::create('/'));
        $this->assertTrue($miniPayload['has_guest']);
        $this->assertFalse($miniPayload['is_rated']);
    }

    public function test_video_bugs_user_sport_dedupe_and_cancel_unplayed_started_series(): void
    {
        // 1. UserResource dedupe theo sport_id khi DB có duplicate user_sports
        $user = $this->makeUser('Trẻ Son Test');
        $us1 = UserSport::firstOrCreate(['user_id' => $user->id, 'sport_id' => 1]);
        $us2 = UserSport::create(['user_id' => $user->id, 'sport_id' => 1]);
        UserSportScore::updateOrCreate(
            ['user_sport_id' => $us1->id, 'score_type' => UserSportScore::VNDUPR_SCORE],
            ['score_value' => 1.000]
        );
        UserSportScore::create([
            'user_sport_id' => $us2->id,
            'score_type' => UserSportScore::VNDUPR_SCORE,
            'score_value' => 1.053,
        ]);

        $user->load('sports.scores', 'sports.sport');
        $resource = (new UserResource($user))->toArray(Request::create('/'));
        $sportsCollection = $resource['sports']->resolve();
        $this->assertCount(1, $sportsCollection);

        // 2. cancelRecurrenceSeries xoá được cả kèo đã qua start_time nếu chưa có trận đấu nào
        $organizer = $this->makeUser('BTC Chuỗi Kèo');
        $location = $this->makeLocation();
        $seriesId = (string) Str::uuid();

        $startedNoMatch = MiniTournament::create([
            'name' => '[TEST] Kèo Chuỗi Đã Qua Giờ 0 Trận',
            'sport_id' => $this->sport->id,
            'competition_location_id' => $location->id,
            'start_time' => now()->subMinutes(15),
            'duration' => 120,
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'max_players' => 8,
            'status' => MiniTournament::STATUS_OPEN,
            'recurrence_series_id' => $seriesId,
            'created_by' => $organizer->id,
        ]);
        MiniTournamentStaff::create([
            'mini_tournament_id' => $startedNoMatch->id,
            'user_id' => $organizer->id,
            'role' => MiniTournamentStaff::ROLE_ORGANIZER,
        ]);

        $deletedCount = app(MiniTournamentService::class)->cancelRecurrenceSeries($seriesId, $organizer->id);
        $this->assertEquals(1, $deletedCount);
        $this->assertNull(MiniTournament::find($startedNoMatch->id));
    }

    public function test_mixed_1_set_11_points_win_by_2_max_15_and_point_diff_ranking_saves_cleanly(): void
    {
        $organizer = $this->makeUser('BTC Giai 1409');
        $t = Tournament::create([
            'name' => '[TEST] Giải Mẫu 1 Set Cách 2',
            'sport_id' => $this->sport->id,
            'start_date' => now()->addDay(),
            'duration' => 1440,
            'status' => Tournament::OPEN,
            'participant' => 'team',
            'player_per_team' => 2,
            'max_team' => 8,
            'created_by' => $organizer->id,
        ]);
        TournamentStaff::create([
            'tournament_id' => $t->id,
            'user_id' => $organizer->id,
            'role' => TournamentStaff::ROLE_ORGANIZER,
        ]);

        for ($i = 1; $i <= 4; $i++) {
            $this->makeTeam($t, "Đội {$i}", [$this->makeUser("VĐV {$i}A"), $this->makeUser("VĐV {$i}B")]);
        }

        $res = $this->actingAs($organizer, 'api')->postJson('/api/tournament-types/store', [
            'tournament_id' => $t->id,
            'format' => TournamentType::FORMAT_MIXED,
            'num_legs' => 1,
            'match_rules' => [[
                'sets_per_match' => 1,
                'points_to_win_set' => 11,
                'winning_rule' => 2,
                'max_points' => 15,
                'serve_change_interval' => 0,
            ]],
            'format_specific_config' => [[
                'seeding_rules' => [1, 2, 3],
                'has_third_place_match' => true,
                'advanced_to_next_round' => true,
                'ranking' => [1, 4, 5, 2, 3],
                'pool_stage' => [
                    'number_competing_teams' => 2,
                    'num_advancing_teams' => 1,
                ],
            ]],
        ]);

        $res->assertSuccessful();
        $savedType = TournamentType::where('tournament_id', $t->id)->firstOrFail();
        $this->assertEquals(1, (int) $savedType->match_rules[0]['sets_per_match']);
        $this->assertEquals(2, (int) $savedType->match_rules[0]['winning_rule']);
        $this->assertEquals(15, (int) $savedType->match_rules[0]['max_points']);
        $this->assertEquals([1, 4, 5, 2, 3], $savedType->format_specific_config[0]['ranking']);
    }

    public function test_mini_tournament_edit_to_recurring_organizer_delete_and_leaderboard_without_payment(): void
    {
        $organizer = $this->makeUser('Chủ Kèo Mới');
        $player = $this->makeUser('VĐV Chưa Đóng Tiền');
        $location = $this->makeLocation();

        $service = app(MiniTournamentService::class);
        $mini = $service->createTournament([
            'name' => '[TEST] Kèo Có Phí Mới Tạo',
            'sport_id' => $this->sport->id,
            'competition_location_id' => $location->id,
            'start_time' => now()->addDays(2),
            'duration' => 60,
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'max_players' => 8,
            'has_fee' => true,
            'fee_amount' => 100000,
            'auto_split_fee' => false,
            'use_club_fund' => false,
            'qr_code_url' => 'https://example.com/qr.png',
            'status' => MiniTournament::STATUS_DRAFT,
        ], $organizer->id);

        // Bug 2: Kèo có phí mới tạo (chỉ có payment tự động của admin) vẫn phải xóa được!
        $guard = app(EventEditGuardService::class);
        $this->assertFalse($guard->hasCollectedMoney($mini));
        $this->assertFalse($guard->isDeletionLocked($mini));

        // Bug 3: VĐV đã confirm tham gia nhưng payment_status = PENDING vẫn phải xuất hiện ở BXH kèo
        MiniParticipant::create([
            'mini_tournament_id' => $mini->id,
            'user_id' => $player->id,
            'is_confirmed' => true,
            'is_absent' => false,
            'payment_status' => PaymentStatusEnum::PENDING,
        ]);
        $lb = app(RoundRobinSchedulerService::class)->calculateLeaderboard($mini->id);
        $lbUserIds = collect($lb['leaderboard'])->pluck('user_id')->all();
        $this->assertContains($player->id, $lbUserIds);

        // Bug 1: Kèo ban đầu không lặp lại -> edit thành có lặp lại -> sinh recurrence_series_id & hủy chuỗi được
        $mini->update([
            'recurring_schedule' => [
                'period' => 'weekly',
                'week_days' => [1],
            ],
        ]);
        $service->ensureRecurrenceSeriesInitialized($mini, $organizer->id);
        $mini->refresh();
        $this->assertNotNull($mini->recurrence_series_id);

        $deletedCount = $service->cancelRecurrenceSeries($mini->recurrence_series_id, $organizer->id);
        $this->assertGreaterThanOrEqual(1, $deletedCount);
    }

    public function test_auth_reset_password_and_fill_password_require_verified_otp(): void
    {
        $email = 'sec_test_' . uniqid() . '@picki.test';
        $user = $this->makeUser('Security User', $email);

        // 1. reset-password KHÔNG có OTP -> bị chặn 403
        $this->postJson('/api/auth/reset-password', [
            'email' => $email,
            'password' => 'hacked123',
            'password_confirmation' => 'hacked123',
        ])->assertStatus(403)
            ->assertJsonPath('errors.status_code', 'OTP_VERIFICATION_REQUIRED');

        // 2. Xác minh OTP hợp lệ -> reset-password thành công 200 -> gọi lại lần 2 bị chặn 403 (1 lần dùng)
        DB::table('verification_codes')->insert([
            'type' => 'email',
            'identifier' => $email,
            'otp' => '123456',
            'expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/auth/verify-otp-password', [
            'email' => $email,
            'otp' => '123456',
        ])->assertSuccessful();

        $this->postJson('/api/auth/reset-password', [
            'email' => $email,
            'password' => 'newpass123',
            'password_confirmation' => 'newpass123',
        ])->assertSuccessful();

        $this->postJson('/api/auth/reset-password', [
            'email' => $email,
            'password' => 'again123',
            'password_confirmation' => 'again123',
        ])->assertStatus(403);

        // 3. fill-password KHÔNG có OTP -> bị chặn 403
        $noPassEmail = 'nopass_' . uniqid() . '@picki.test';
        $noPassUser = User::create([
            'full_name' => 'No Pass User',
            'email' => $noPassEmail,
            'password' => null,
            'gender' => 1,
        ]);
        DB::table('users')->where('id', $noPassUser->id)->update(['password' => null]);

        $this->postJson('/api/auth/fill-password', [
            'login' => $noPassEmail,
            'password' => 'hacked123',
            'password_confirmation' => 'hacked123',
        ])->assertStatus(403)
            ->assertJsonPath('errors.status_code', 'OTP_VERIFICATION_REQUIRED');

        // 4. Xác minh OTP đăng ký -> fill-password thành công 200
        DB::table('verification_codes')->insert([
            'type' => 'email',
            'identifier' => $noPassEmail,
            'otp' => '654321',
            'expires_at' => now()->addMinutes(5),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->postJson('/api/auth/verify-otp', [
            'login' => $noPassEmail,
            'otp' => '654321',
        ])->assertSuccessful();

        $this->postJson('/api/auth/fill-password', [
            'login' => $noPassEmail,
            'password' => 'validpass123',
            'password_confirmation' => 'validpass123',
        ])->assertSuccessful();
    }
}
