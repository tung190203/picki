<?php

namespace Tests\Feature;

use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\MatchesController;
use App\Http\Resources\UserTournamentResource;
use App\Models\Group;
use App\Models\ManualTiebreakerRank;
use App\Models\Matches;
use App\Models\MatchResult;
use App\Models\Participant;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\TournamentType\TournamentRankService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression test cho bug "tournament_rank sai so với bảng xếp hạng".
 *
 * Trước đây UserTournamentResource đọc rank từ bảng persist `team_rankings.rank`
 * (sort theo ranking rules của bảng đấu, và chỉ lấy tournament_type đầu tiên),
 * còn API leaderboard tính rank bằng TournamentRankService (Vô địch/Á quân
 * /Hạng 3 từ bracket). Hai nguồn lệch nhau nên user thấy hạng sai.
 */
class TournamentRankConsistencyTest extends TestCase
{
    use RefreshDatabase;

    private function makeTournament(): Tournament
    {
        // LeaderboardController fallback về sport slug 'pickleball' khi không truyền sport_id.
        if (!Sport::where('slug', 'pickleball')->exists()) {
            Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        }

        return Tournament::create([
            'name' => 'Giải Loại Trực Tiếp',
            'sport_id' => Sport::where('slug', 'pickleball')->value('id'),
            'start_date' => now()->subDays(3),
            'duration' => 1440,
            'participant' => 'team',
            'status' => Tournament::CLOSED,
        ]);
    }

    /**
     * Tạo user thật + gắn vào team và participants để resource nhận diện
     * được là người tham gia (nếu không stats sẽ null hết).
     */
    private function registerMember(Tournament $tournament, TournamentType $type, Team $team): int
    {
        $user = User::factory()->create();

        DB::table('team_members')->insert([
            'team_id' => $team->id,
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Participant::create([
            'tournament_id' => $tournament->id,
            'tournament_type_id' => $type->id,
            'user_id' => $user->id,
            'type' => 'user',
            'team_id' => $team->id,
        ]);

        return $user->id;
    }

    /**
     * Tạo trận đã có kết quả + 1 set thắng cho đội thắng (BracketService cần
     * match_results để resolve winner_team_id).
     */
    private function playMatch(
        TournamentType $type,
        Team $winner,
        Team $loser,
        int $round,
        bool $isThirdPlace = false
    ): Matches {
        $match = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => $round,
            'home_team_id' => $winner->id,
            'away_team_id' => $loser->id,
            'status' => Matches::STATUS_COMPLETED,
            'winner_id' => $winner->id,
            'is_third_place' => $isThirdPlace,
        ]);

        MatchResult::create([
            'match_id' => $match->id,
            'team_id' => $winner->id,
            'score' => 21,
            'set_number' => 1,
        ]);

        MatchResult::create([
            'match_id' => $match->id,
            'team_id' => $loser->id,
            'score' => 15,
            'set_number' => 1,
        ]);

        return $match;
    }

    /**
     * Giải 8 đội loại trực tiếp, đã kết thúc đầy đủ từ tứ kết đến chung kết.
     * Trả về [tournament, type, teams theo hạng].
     */
    private function buildFinishedKnockout(): array
    {
        $tournament = $this->makeTournament();

        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ELIMINATION,
            'match_rules' => [],
        ]);

        // champion, runner-up, third, fourth, và 4 đội bị loại ở tứ kết
        $teams = collect(range(1, 8))->map(fn ($i) => Team::create([
            'name' => "Team $i",
            'tournament_id' => $tournament->id,
        ]));

        // Tứ kết: 8 -> 4 (T0,T1 | T2,T3 vào bán kết)
        $this->playMatch($type, $teams[0], $teams[4], 2);
        $this->playMatch($type, $teams[1], $teams[5], 2);
        $this->playMatch($type, $teams[2], $teams[6], 2);
        $this->playMatch($type, $teams[3], $teams[7], 2);

        // Bán kết: T0 vs T1, T2 vs T3. Loser T1 + T3 vào tranh hạng 3.
        $this->playMatch($type, $teams[0], $teams[1], 3);
        $this->playMatch($type, $teams[2], $teams[3], 3);

        // Tranh hạng 3: T1 thắng T3 -> T1 hạng 3, T3 hạng 4.
        $this->playMatch($type, $teams[1], $teams[3], 4, isThirdPlace: true);

        // Chung kết: T0 thắng T2 -> T0 vô địch, T2 á quân.
        $this->playMatch($type, $teams[0], $teams[2], 4);

        // Mỗi team một user thật để resource xác định được người tham gia.
        $userIds = [];
        foreach ($teams as $team) {
            $userIds[$team->id] = $this->registerMember($tournament, $type, $team);
        }

        // Rank lưu xuống team_rankings giống flow thật (MatchesController).
        (new MatchesController)->recalculateRankings($type->id);

        return [$tournament, $type, $teams, $userIds];
    }

    /**
     * tournament_rank trong user/tournaments/list phải khớp đúng hạng mà
     * API leaderboard trả về cho cùng team.
     */
    public function test_tournament_rank_matches_leaderboard_for_champion(): void
    {
        [$tournament, $type, $teams, $userIds] = $this->buildFinishedKnockout();

        $rank = app(TournamentRankService::class)->bestRanksForTournament($tournament->id);
        $this->assertSame(1, $rank[$teams[0]->id]['overall_rank'] ?? null);
        $this->assertSame('Vô địch', $rank[$teams[0]->id]['rank_label'] ?? null);

        $stats = $this->statsForTeam($tournament, $teams[0]->id, $userIds[$teams[0]->id]);
        $this->assertSame(
            1,
            $stats['tournament_rank'],
            'Đội vô địch phải có tournament_rank = 1.'
        );

        $this->assertSame(
            $this->leaderboardRank($tournament->id, $teams[0]->id),
            $stats['tournament_rank']
        );
    }

    /**
     * Á quân và hạng 3 phải khớp leaderboard — trước đây đọc team_rankings
     * nên các hạng này bị lệch.
     */
    public function test_tournament_rank_matches_leaderboard_for_other_places(): void
    {
        [$tournament, , $teams, $userIds] = $this->buildFinishedKnockout();

        $expected = [
            $teams[2]->id => 2, // á quân (thua chung kết)
            $teams[1]->id => 3, // hạng 3 (thắng trận tranh hạng 3)
            $teams[3]->id => 4, // hạng 4 (thua trận tranh hạng 3)
        ];

        foreach ($expected as $teamId => $rank) {
            $stats = $this->statsForTeam($tournament, $teamId, $userIds[$teamId]);

            $this->assertSame(
                $rank,
                $stats['tournament_rank'],
                "Team $teamId phải có tournament_rank = $rank."
            );
            $this->assertSame(
                $this->leaderboardRank($tournament->id, $teamId),
                $stats['tournament_rank'],
                'tournament_rank phải khớp leaderboard.'
            );
        }
    }

    /**
     * final_round phải là tên vòng thật, không phải giá trị suy đoán từ rank.
     */
    public function test_final_round_uses_bracket_round_name(): void
    {
        [$tournament, , $teams, $userIds] = $this->buildFinishedKnockout();

        $stats = $this->statsForTeam($tournament, $teams[0]->id, $userIds[$teams[0]->id]);
        $this->assertSame('Vô địch', $stats['final_round']);

        $statsLoser = $this->statsForTeam($tournament, $teams[4]->id, $userIds[$teams[4]->id]);
        $this->assertNotNull($statsLoser['final_round']);
    }

    /**
     * Giải có nhiều tournament_type: team chỉ đứng ở type thứ hai vẫn phải
     * có rank (trước đây code chỉ đọc type đầu tiên).
     */
    public function test_rank_is_found_across_multiple_tournament_types(): void
    {
        $tournament = $this->makeTournament();

        $type1 = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ELIMINATION,
            'match_rules' => [],
        ]);

        $type2 = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ELIMINATION,
            'match_rules' => [],
        ]);

        $teamA = Team::create(['name' => 'A', 'tournament_id' => $tournament->id]);
        $teamB = Team::create(['name' => 'B', 'tournament_id' => $tournament->id]);
        $teamC = Team::create(['name' => 'C', 'tournament_id' => $tournament->id]);

        // Type 1: A thắng B.
        $this->playMatch($type1, $teamA, $teamB, 2);

        // Type 2: C thắng A ở chung kết -> C vô địch type 2.
        $this->playMatch($type2, $teamC, $teamA, 2);

        $ranks = app(TournamentRankService::class)->bestRanksForTournament($tournament->id);

        $this->assertSame(1, $ranks[$teamC->id]['overall_rank'] ?? null, 'C phải là vô địch type 2.');
        $this->assertArrayHasKey($teamA->id, $ranks, 'A phải có rank từ type nào đó.');
    }

    /**
     * Trận tranh hạng 3 không được tính vào win/lose (khớp LeaderboardController).
     */
    public function test_win_lose_excludes_third_place_match(): void
    {
        [$tournament, , $teams, $userIds] = $this->buildFinishedKnockout();

        // Team 4 (index 3): thắng tứ kết (vs team8), thua bán kết, thua tranh hạng 3.
        // Trận hạng 3 phải bị loại khỏi thống kê => 1 thắng, 1 thua
        // (trước đây: 2 thắng, 2 thua).
        $stats = $this->statsForTeam($tournament, $teams[3]->id, $userIds[$teams[3]->id]);

        $this->assertSame(1, $stats['total_win'], 'Không được tính trận tranh hạng 3.');
        $this->assertSame(1, $stats['total_lose']);
    }

    /**
     * Cache phải bị xoá sau khi có kết quả trận mới, nếu không list API
     * trả rank cũ.
     */
    public function test_rank_cache_is_cleared_on_new_result(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ELIMINATION,
            'match_rules' => [],
        ]);

        $teamA = Team::create(['name' => 'A', 'tournament_id' => $tournament->id]);
        $teamB = Team::create(['name' => 'B', 'tournament_id' => $tournament->id]);

        $this->playMatch($type, $teamA, $teamB, 2);

        $service = app(TournamentRankService::class);
        $before = $service->bestRanksForTournament($tournament->id);
        $this->assertSame(1, $before[$teamA->id]['overall_rank'] ?? null);

        // Đảo kết quả (A thua) => sau khi recalculate, cache phải cập nhật.
        $match = Matches::where('tournament_type_id', $type->id)->first();
        $match->update([
            'winner_id' => $teamB->id,
            'home_team_id' => $teamB->id,
            'away_team_id' => $teamA->id,
        ]);
        MatchResult::where('match_id', $match->id)->delete();
        MatchResult::create(['match_id' => $match->id, 'team_id' => $teamB->id, 'score' => 21, 'set_number' => 1]);
        MatchResult::create(['match_id' => $match->id, 'team_id' => $teamA->id, 'score' => 15, 'set_number' => 1]);

        // Gọi lại - phải trả rank mới (B = 1).
        (new MatchesController)->recalculateRankings($type->id);

        $after = $service->bestRanksForTournament($tournament->id);
        $this->assertSame(
            1,
            $after[$teamB->id]['overall_rank'] ?? null,
            'Cache phải được xoá khi có kết quả mới.'
        );
    }

    /**
     * Regression test cho giải Mixed 10 đội set ban đầu nhưng chỉ có 8 đội đủ 2 VĐV:
     * - Đội số 9 (0 VĐV, 0 trận) và Đội số 10 (1 VĐV, 0 trận) phải bị loại khỏi BXH chung cuộc.
     * - 4 đội bị loại ở vòng bảng (hạng 3 & 4 của 2 bảng) phải được xếp theo điểm & hiệu số
     *   thành đầy đủ Hạng 4, 5, 6, 7 (không gom chung theo group_rank).
     */
    public function test_mixed_excludes_incomplete_unplayed_teams_and_ranks_group_losers_by_points_and_diff(): void
    {
        if (!Sport::where('slug', 'pickleball')->exists()) {
            Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        }

        $tournament = Tournament::create([
            'name' => 'Minigame Nhà Xe T4',
            'sport_id' => Sport::where('slug', 'pickleball')->value('id'),
            'start_date' => now()->subDays(2),
            'duration' => 1440,
            'participant' => 'team',
            'max_team' => 10,
            'player_per_team' => 2,
            'status' => Tournament::CLOSED,
        ]);

        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_MIXED,
            'match_rules' => [],
        ]);

        $teams = collect(range(1, 10))->map(fn ($i) => Team::create([
            'name' => "Đội số $i",
            'tournament_id' => $tournament->id,
        ]));

        // Đội 1..8 đủ 2 VĐV; Đội 9 có 0 VĐV; Đội 10 có 1 VĐV (< player_per_team = 2)
        for ($i = 0; $i < 8; $i++) {
            $this->registerMember($tournament, $type, $teams[$i]);
            $this->registerMember($tournament, $type, $teams[$i]);
        }
        $this->registerMember($tournament, $type, $teams[9]);

        $groupA = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng A']);
        $groupB = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng B']);

        // Bảng A: T0 (Trung-Nga), T1 (Duy-Phượng), T2 (Xuân Phương-Tiny), T3 (Vinh-Thuỳ Trang)
        // Bảng B: T4 (Thạch-Nga), T5 (Chito-Châu), T6 (Hải-Thảo), T7 (Blucati-Giang)
        $groupA->teams()->attach([$teams[0]->id, $teams[1]->id, $teams[2]->id, $teams[3]->id]);
        $groupB->teams()->attach([$teams[4]->id, $teams[5]->id, $teams[6]->id, $teams[7]->id]);

        $playGroupMatch = function (Team $winner, Team $loser, int $wScore, int $lScore, int $groupId) use ($type): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'group_id' => $groupId,
                'round' => 1,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // Bảng A: T0=9(+13), T1=6(+8), T2=3(-13), T3=0(-8)
        $playGroupMatch($teams[0], $teams[1], 11, 9, $groupA->id);  // T0 +2, T1 -2
        $playGroupMatch($teams[0], $teams[2], 11, 2, $groupA->id);  // T0 +9, T2 -9
        $playGroupMatch($teams[0], $teams[3], 11, 9, $groupA->id);  // T0 +2, T3 -2
        $playGroupMatch($teams[1], $teams[2], 11, 4, $groupA->id);  // T1 +7, T2 -7
        $playGroupMatch($teams[1], $teams[3], 11, 8, $groupA->id);  // T1 +3, T3 -3
        $playGroupMatch($teams[2], $teams[3], 11, 8, $groupA->id);  // T2 +3, T3 -3

        // Bảng B: T4=9(+16), T5=3(+2), T6=3(-4), T7=3(-14)
        $playGroupMatch($teams[4], $teams[5], 11, 9, $groupB->id);  // T4 +2, T5 -2
        $playGroupMatch($teams[4], $teams[6], 11, 5, $groupB->id);  // T4 +6, T6 -6
        $playGroupMatch($teams[4], $teams[7], 11, 3, $groupB->id);  // T4 +8, T7 -8
        $playGroupMatch($teams[5], $teams[6], 11, 5, $groupB->id);  // T5 +6, T6 -6
        $playGroupMatch($teams[6], $teams[7], 11, 3, $groupB->id);  // T6 +8, T7 -8
        $playGroupMatch($teams[7], $teams[5], 11, 9, $groupB->id);  // T7 +2, T5 -2

        // Bán kết (round 2): T0 thắng T5, T1 thắng T4 (không có trận hạng 3)
        $this->playMatch($type, $teams[0], $teams[5], 2);
        $this->playMatch($type, $teams[1], $teams[4], 2);

        // Chung kết (round 3): T0 thắng T1 -> T0 vô địch, T1 á quân, T4 & T5 đồng hạng 3
        $this->playMatch($type, $teams[0], $teams[1], 3);

        (new MatchesController)->recalculateRankings($type->id);

        $computed = app(TournamentRankService::class)->compute($type->id);
        $overall = collect($computed['overall_rankings'])->keyBy('team_id');

        $this->assertCount(8, $overall, 'Chỉ giữ lại 8 đội hợp lệ trong overall_rankings.');
        $this->assertFalse($overall->has($teams[8]->id), 'Đội 9 (0 VĐV, 0 trận) phải bị loại.');
        $this->assertFalse($overall->has($teams[9]->id), 'Đội 10 (1 VĐV, 0 trận) phải bị loại.');

        $this->assertSame(1, $overall[$teams[0]->id]['overall_rank']);
        $this->assertSame(2, $overall[$teams[1]->id]['overall_rank']);
        $this->assertSame(3, $overall[$teams[4]->id]['overall_rank']);
        $this->assertSame(3, $overall[$teams[5]->id]['overall_rank']);

        // 4 đội vòng bảng: T6 (3đ, -4) -> 4, T2 (3đ, -13) -> 5, T7 (3đ, -14) -> 6, T3 (0đ, -8) -> 7
        $this->assertSame(4, $overall[$teams[6]->id]['overall_rank']);
        $this->assertSame(5, $overall[$teams[2]->id]['overall_rank']);
        $this->assertSame(6, $overall[$teams[7]->id]['overall_rank']);
        $this->assertSame(7, $overall[$teams[3]->id]['overall_rank']);

        // Kiểm tra API leaderboard cũng trả về đúng 8 đội với rank 1, 2, 3, 3, 4, 5, 6, 7
        $controller = new LeaderboardController(app(TournamentRankService::class));
        $request = Request::create("/api/tournaments/{$tournament->id}/leaderboard", 'GET');
        $request->setUserResolver(fn () => null);
        $response = $controller->index($request, $tournament->id);
        $rows = collect(json_decode($response->getContent(), true)['data']['leaderboard'] ?? [])->keyBy('id');

        $this->assertCount(8, $rows, 'Leaderboard phải loại bỏ đội thiếu VĐV chưa đá trận nào.');
        $this->assertSame(4, $rows[$teams[6]->id]['rank']);
        $this->assertSame(5, $rows[$teams[2]->id]['rank']);
        $this->assertSame(6, $rows[$teams[7]->id]['rank']);
        $this->assertSame(7, $rows[$teams[3]->id]['rank']);
    }

    /**
     * BXH khi đánh vòng tròn thuần (FORMAT_ROUND_ROBIN) không bao giờ có đồng hạng:
     * kể cả khi 3 đội bằng điểm + bằng hiệu số (cycle H2H), rank vẫn phải là 1, 2, 3, 4 duy nhất
     * và pending_tie luôn = false.
     */
    public function test_round_robin_never_has_tied_ranks_even_in_cycle(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'format_specific_config' => [['ranking' => [1, 4, 5]]],
            'match_rules' => [],
        ]);

        $teams = collect(range(1, 4))->map(fn ($i) => Team::create([
            'name' => "RR Team $i",
            'tournament_id' => $tournament->id,
        ]));
        foreach ($teams as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        $play = function (Team $winner, Team $loser, int $wScore, int $lScore) use ($type): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'round' => 1,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // T0, T1, T2 tạo vòng tròn đồng điểm (6đ) và đồng hiệu số (+4):
        // T0 > T1 (11-9), T1 > T2 (11-9), T2 > T0 (11-9), và cả 3 đều thắng T3 (11-7)
        $play($teams[0], $teams[1], 11, 9);
        $play($teams[1], $teams[2], 11, 9);
        $play($teams[2], $teams[0], 11, 9);
        $play($teams[0], $teams[3], 11, 7);
        $play($teams[1], $teams[3], 11, 7);
        $play($teams[2], $teams[3], 11, 7);

        (new MatchesController)->recalculateRankings($type->id);

        $computed = app(TournamentRankService::class)->compute($type->id);
        $overall = $computed['overall_rankings'];

        $this->assertSame([], $computed['group_rankings']);
        $this->assertCount(4, $overall);

        $ranks = array_column($overall, 'overall_rank');
        $this->assertSame([1, 2, 3, 4], $ranks, 'Vòng tròn phải có thứ hạng duy nhất 1, 2, 3, 4 (không đồng hạng).');

        foreach ($overall as $idx => $row) {
            $expectedRank = $idx + 1;
            $this->assertSame("Hạng {$expectedRank}", $row['rank_label']);
            $this->assertFalse($row['pending_tie'] ?? false, 'Vòng tròn không được gắn cờ pending_tie.');
        }

        // Đội T3 thua cả 3 trận đứng hạng 4
        $this->assertSame($teams[3]->id, $overall[3]['team_id']);

        // Kiểm tra API leaderboard cũng trả về rank duy nhất 1, 2, 3, 4
        $controller = new LeaderboardController(app(TournamentRankService::class));
        $request = Request::create("/api/tournaments/{$tournament->id}/leaderboard", 'GET');
        $request->setUserResolver(fn () => null);
        $response = $controller->index($request, $tournament->id);
        $rows = json_decode($response->getContent(), true)['data']['leaderboard'] ?? [];

        $this->assertSame([1, 2, 3, 4], array_column($rows, 'rank'));
    }

    /**
     * Round Robin có stale group (ví dụ chuyển từ Mixed -> Round Robin) vẫn phải
     * tính BXH phẳng không đồng hạng, không trả group_rankings/pending_tie.
     */
    public function test_round_robin_ignores_stale_groups_and_has_no_ties(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'format_specific_config' => [['ranking' => [1, 4, 5]]],
            'match_rules' => [],
        ]);

        $teams = collect(range(1, 3))->map(fn ($i) => Team::create([
            'name' => "Stale Group Team $i",
            'tournament_id' => $tournament->id,
        ]));
        foreach ($teams as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        // Tạo stale group giống trường hợp đổi từ Mixed sang Round Robin
        $group = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng A']);
        $group->teams()->attach($teams->pluck('id')->all());

        // 2 đội hòa nhau trên điểm + hiệu số tổng, nhưng T1 thắng trực tiếp T0
        $play = function (Team $winner, Team $loser, int $wScore, int $lScore) use ($type): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'round' => 1,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // T1 thắng T0 (11-9), T0 thắng T2 (11-7), T2 thắng T1 (11-7)
        // → T0: 3đ (+2), T1: 3đ (-2), T2: 3đ (0)
        $play($teams[1], $teams[0], 11, 9);
        $play($teams[0], $teams[2], 11, 7);
        $play($teams[2], $teams[1], 11, 7);

        $computed = app(TournamentRankService::class)->compute($type->id);

        $this->assertSame([], $computed['group_rankings']);
        $this->assertSame([1, 2, 3], array_column($computed['overall_rankings'], 'overall_rank'));
        $this->assertSame(
            [$teams[0]->id, $teams[2]->id, $teams[1]->id],
            array_column($computed['overall_rankings'], 'team_id')
        );
    }

    /**
     * Khi 2 đội bằng điểm và bằng hiệu số trong vòng tròn, đối đầu trực tiếp (H2H)
     * — kể cả hiệu số H2H khi đá 2 lượt 1-1 — phải phân định thứ hạng rõ ràng.
     */
    public function test_round_robin_breaks_tie_by_h2h_and_two_leg_h2h_diff(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'format_specific_config' => [['ranking' => [1, 4, 5]]],
            'match_rules' => [],
        ]);

        $teamA = Team::create(['name' => 'Team A', 'tournament_id' => $tournament->id]);
        $teamB = Team::create(['name' => 'Team B', 'tournament_id' => $tournament->id]);
        $teamC = Team::create(['name' => 'Team C', 'tournament_id' => $tournament->id]);
        foreach ([$teamA, $teamB, $teamC] as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        $play = function (Team $winner, Team $loser, int $wScore, int $lScore, int $leg = 1) use ($type): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'round' => $leg,
                'leg' => $leg,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // 2 lượt giữa A và B: A thắng 11-9 (+2), B thắng 11-5 (+6) → hòa 1-1, H2H point diff B tốt hơn (+4)
        // Trận với C: A thắng C 11-3 (+8), B thắng C 11-11? Dùng 11-7 (+4) cho B → tổng A: 6đ (+6), B: 6đ (+6)
        $play($teamA, $teamB, 11, 9, 1);
        $play($teamB, $teamA, 11, 5, 2);
        $play($teamA, $teamC, 11, 1, 1); // A +10 → tổng A = +2 -6 +10 = +6
        $play($teamB, $teamC, 11, 9, 1); // B +2  → tổng B = -2 +6 +2  = +6

        $computed = app(TournamentRankService::class)->compute($type->id);
        $overall = $computed['overall_rankings'];

        $this->assertSame([1, 2, 3], array_column($overall, 'overall_rank'));
        // B có hiệu số đối đầu H2H tốt hơn (+4 vs -4) nên B xếp trên A dù team_id lớn hơn
        $this->assertSame($teamB->id, $overall[0]['team_id']);
        $this->assertSame($teamA->id, $overall[1]['team_id']);
        $this->assertSame($teamC->id, $overall[2]['team_id']);
    }

    /**
     * is_completed và is_final chỉ = true khi TOÀN BỘ trận đấu (không tính bye) của giải
     * đã được xác nhận kết quả (status = completed), không chỉ dựa vào status = CLOSED.
     */
    public function test_is_completed_is_true_only_when_all_matches_are_completed(): void
    {
        $tournament = $this->makeTournament(); // status = CLOSED
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'format_specific_config' => [['ranking' => [1, 4, 5]]],
            'match_rules' => [],
        ]);

        $teamA = Team::create(['name' => 'Team A', 'tournament_id' => $tournament->id]);
        $teamB = Team::create(['name' => 'Team B', 'tournament_id' => $tournament->id]);
        $teamC = Team::create(['name' => 'Team C', 'tournament_id' => $tournament->id]);
        foreach ([$teamA, $teamB, $teamC] as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        // Chưa có trận nào → dù status = CLOSED thì is_completed vẫn phải false
        $this->assertFalse($tournament->fresh()->is_completed);

        // Tạo 3 trận vòng tròn: 2 trận completed, 1 trận còn pending
        $this->playMatch($type, $teamA, $teamB, 1);
        $this->playMatch($type, $teamB, $teamC, 2);
        $pendingMatch = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 3,
            'home_team_id' => $teamA->id,
            'away_team_id' => $teamC->id,
            'status' => Matches::STATUS_PENDING,
        ]);

        (new MatchesController)->recalculateRankings($type->id);

        $this->assertFalse($tournament->fresh()->is_completed, 'Còn trận chưa xác nhận kết quả thì is_completed phải false.');

        $controller = new LeaderboardController(app(TournamentRankService::class));
        $request = Request::create("/api/tournaments/{$tournament->id}/leaderboard", 'GET');
        $request->setUserResolver(fn () => null);
        $payloadPending = json_decode($controller->index($request, $tournament->id)->getContent(), true)['data'];
        $this->assertFalse($payloadPending['is_final']);

        // Xác nhận kết quả trận cuối cùng → lúc này tất cả trận đã completed
        $pendingMatch->update([
            'status' => Matches::STATUS_COMPLETED,
            'winner_id' => $teamA->id,
        ]);
        MatchResult::create(['match_id' => $pendingMatch->id, 'team_id' => $teamA->id, 'score' => 11, 'set_number' => 1]);
        MatchResult::create(['match_id' => $pendingMatch->id, 'team_id' => $teamC->id, 'score' => 7, 'set_number' => 1]);

        $this->assertTrue($tournament->fresh()->is_completed, 'Tất cả trận đã completed thì is_completed phải true.');

        $payloadDone = json_decode($controller->index($request, $tournament->id)->getContent(), true)['data'];
        $this->assertTrue($payloadDone['is_final']);
    }

    /**
     * Bảng A thể thức Mixed: 2 đội bằng toàn bộ chỉ số (điểm, win_rate, hiệu số hiệp, hiệu số điểm, tổng điểm ghi)
     * nhưng đã phân thắng bại đối đầu trực tiếp (H2H) → need_draw_lots phải trả về false và pending_tie = false.
     */
    public function test_group_need_draw_lots_is_false_when_head_to_head_resolves_tie(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_MIXED,
            'format_specific_config' => [[
                'ranking' => [1, 2, 3, 4, 5, 7],
                'pool_stage' => ['num_advancing_teams' => 2],
            ]],
            'match_rules' => [],
        ]);

        $teams = collect(range(1, 4))->map(fn ($i) => Team::create([
            'name' => "Group A Team {$i}",
            'tournament_id' => $tournament->id,
        ]));
        foreach ($teams as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        $group = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng A']);
        $group->teams()->attach($teams->pluck('id')->all());

        $play = function (Team $winner, Team $loser, int $wScore, int $lScore) use ($type, $group): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'group_id' => $group->id,
                'round' => 1,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // T0 & T1 cùng 2W-1L, 6đ, sets_diff +1, point_diff +4, points_for 31; T0 thắng trực tiếp T1
        // T2 & T3 cùng 1W-2L, 3đ, sets_diff -1, point_diff -4, points_for 27; T2 thắng trực tiếp T3
        $play($teams[0], $teams[1], 11, 9);
        $play($teams[0], $teams[2], 11, 7);
        $play($teams[3], $teams[0], 11, 9);
        $play($teams[1], $teams[2], 11, 9);
        $play($teams[1], $teams[3], 11, 7);
        $play($teams[2], $teams[3], 11, 9);

        $computed = app(TournamentRankService::class)->compute($type->id);
        $groupA = $computed['group_rankings'][0];

        $this->assertFalse($groupA['need_draw_lots'], 'Đã phân định bằng đối đầu H2H thì need_draw_lots phải là false.');
        foreach ($groupA['rankings'] as $row) {
            $this->assertFalse($row['pending_tie']);
        }
        $this->assertSame(
            [$teams[0]->id, $teams[1]->id, $teams[2]->id, $teams[3]->id],
            collect($groupA['rankings'])->pluck('team_id')->all()
        );
    }

    /**
     * Cụm 3 đội tạo vòng tròn H2H (A > B > C > A) ở nhóm đi tiếp → need_draw_lots = true,
     * sau khi BTC lưu manual tiebreaker đủ cho cụm → need_draw_lots = false và pending_tie = false.
     */
    public function test_group_need_draw_lots_is_true_for_3_way_cycle_and_false_after_manual_tiebreaker(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_MIXED,
            'format_specific_config' => [[
                'ranking' => [1, 2, 3, 4, 5, 7],
                'pool_stage' => ['num_advancing_teams' => 2],
            ]],
            'match_rules' => [],
        ]);

        $teams = collect(range(1, 4))->map(fn ($i) => Team::create([
            'name' => "Cycle Team {$i}",
            'tournament_id' => $tournament->id,
        ]));
        foreach ($teams as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        $group = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng A']);
        $group->teams()->attach($teams->pluck('id')->all());

        $play = function (Team $winner, Team $loser, int $wScore, int $lScore) use ($type, $group): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'group_id' => $group->id,
                'round' => 1,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // T0 > T1 > T2 > T0 (vòng tròn 6đ, +4) và cả 3 đều thắng T3 11-7
        $play($teams[0], $teams[1], 11, 9);
        $play($teams[1], $teams[2], 11, 9);
        $play($teams[2], $teams[0], 11, 9);
        $play($teams[0], $teams[3], 11, 7);
        $play($teams[1], $teams[3], 11, 7);
        $play($teams[2], $teams[3], 11, 7);

        $before = app(TournamentRankService::class)->compute($type->id)['group_rankings'][0];
        $this->assertTrue($before['need_draw_lots']);
        $this->assertTrue($before['rankings'][0]['pending_tie']);
        $this->assertTrue($before['rankings'][1]['pending_tie']);
        $this->assertTrue($before['rankings'][2]['pending_tie']);
        $this->assertFalse($before['rankings'][3]['pending_tie']);

        // BTC lưu bốc thăm thủ công cho cả 3 đội đồng hạng
        foreach ([$teams[2]->id => 1, $teams[0]->id => 2, $teams[1]->id => 3] as $teamId => $manualRank) {
            ManualTiebreakerRank::create([
                'tournament_type_id' => $type->id,
                'group_id' => $group->id,
                'team_id' => $teamId,
                'manual_rank' => $manualRank,
                'candidate_type' => null,
            ]);
        }

        $after = app(TournamentRankService::class)->compute($type->id)['group_rankings'][0];
        $this->assertFalse($after['need_draw_lots'], 'Đã bốc thăm đủ cho cụm đồng hạng thì need_draw_lots phải là false.');
        foreach ($after['rankings'] as $row) {
            $this->assertFalse($row['pending_tie']);
        }
        $this->assertSame(
            [$teams[2]->id, $teams[0]->id, $teams[1]->id, $teams[3]->id],
            collect($after['rankings'])->pluck('team_id')->all()
        );
    }

    /**
     * Đồng hạng chỉ xảy ra ở hạng 3 & 4 khi top 2 đi tiếp → need_draw_lots phải là false
     * (không ảnh hưởng ranh giới đi tiếp), trong khi pending_tie vẫn = true cho 2 đội hạng 3 & 4.
     */
    public function test_group_need_draw_lots_is_false_when_tie_is_only_below_advancing_cutoff(): void
    {
        $tournament = $this->makeTournament();
        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_MIXED,
            'format_specific_config' => [[
                'ranking' => [1, 2, 3, 4, 5, 7],
                'pool_stage' => ['num_advancing_teams' => 2],
            ]],
            'match_rules' => [],
        ]);

        $teams = collect(range(1, 4))->map(fn ($i) => Team::create([
            'name' => "Bottom Tie Team {$i}",
            'tournament_id' => $tournament->id,
        ]));
        foreach ($teams as $team) {
            $this->registerMember($tournament, $type, $team);
        }

        $group = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng A']);
        $group->teams()->attach($teams->pluck('id')->all());

        $play = function (Team $winner, Team $loser, int $wScore, int $lScore, int $leg = 1) use ($type, $group): void {
            $m = Matches::create([
                'tournament_type_id' => $type->id,
                'group_id' => $group->id,
                'round' => 1,
                'leg' => $leg,
                'home_team_id' => $winner->id,
                'away_team_id' => $loser->id,
                'status' => Matches::STATUS_COMPLETED,
                'winner_id' => $winner->id,
            ]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $winner->id, 'score' => $wScore, 'set_number' => 1]);
            MatchResult::create(['match_id' => $m->id, 'team_id' => $loser->id, 'score' => $lScore, 'set_number' => 1]);
        };

        // T0 thắng tất cả (hạng 1), T1 thắng T2 & T3 (hạng 2)
        // T2 & T3 đá 2 lượt hòa 1-1 cùng tỉ số 11-9 → đồng hạng hoàn toàn ở hạng 3 & 4
        $play($teams[0], $teams[1], 11, 5);
        $play($teams[0], $teams[2], 11, 5);
        $play($teams[0], $teams[3], 11, 5);
        $play($teams[1], $teams[2], 11, 5);
        $play($teams[1], $teams[3], 11, 5);
        $play($teams[2], $teams[3], 11, 9, 1);
        $play($teams[3], $teams[2], 11, 9, 2);

        $groupA = app(TournamentRankService::class)->compute($type->id)['group_rankings'][0];

        $this->assertFalse($groupA['need_draw_lots']);
        $this->assertFalse($groupA['rankings'][0]['pending_tie']);
        $this->assertFalse($groupA['rankings'][1]['pending_tie']);
        $this->assertTrue($groupA['rankings'][2]['pending_tie']);
        $this->assertTrue($groupA['rankings'][3]['pending_tie']);
    }

    // =========== Helpers ===========

    /**
     * Chạy UserTournamentResource cho 1 team và trả về mảng stats.
     */
    private function statsForTeam(Tournament $tournament, int $teamId, int $userId): array
    {
        $resource = new UserTournamentResource($this->loadTournament($tournament->id));

        $request = Request::create('/api/user/tournaments/list', 'GET', ['user_id' => $userId]);
        $request->setUserResolver(fn () => null);

        return $resource->toArray($request)['stats'];
    }

    private function loadTournament(int $id): Tournament
    {
        return Tournament::with([
            'teams.members',
            'participants',
            'tournamentTypes.matches',
            'tournamentTypes.groups.matches',
        ])->find($id);
    }

    /**
     * Gọi API leaderboard để lấy rank chuẩn của team.
     */
    private function leaderboardRank(int $tournamentId, int $teamId): ?int
    {
        $controller = new LeaderboardController(app(TournamentRankService::class));

        $request = Request::create("/api/tournaments/$tournamentId/leaderboard", 'GET');
        $request->setUserResolver(fn () => null);

        $response = $controller->index($request, $tournamentId);
        $payload = json_decode($response->getContent(), true);
        $data = $payload['data'] ?? [];

        foreach ($data['leaderboard'] ?? [] as $row) {
            if (($row['id'] ?? null) == $teamId) {
                return $row['rank'] ?? null;
            }
        }

        return null;
    }
}
