<?php

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Matches;
use App\Models\MatchMlpGame;
use App\Models\PoolAdvancementRule;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentStaff;
use App\Models\TournamentType;
use App\Models\User;
use App\Services\TournamentScoringTypeInferrer;
use App\Services\TournamentType\StandingsService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MlpTournamentFlowTest extends TestCase
{
    use DatabaseTransactions;

    public function test_full_mlp_lifecycle_games_dreambreaker_standings_and_stop_at_three(): void
    {
        Event::fake();

        $sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $btc = User::factory()->create(['full_name' => 'BTC MLP', 'gender' => 1]);

        // Tạo 4 VĐV đội A (3 nam + 1 nữ -> phải có cảnh báo mềm "Thiếu nữ")
        $a1 = User::factory()->create(['full_name' => 'Nam A1', 'gender' => 1]);
        $a2 = User::factory()->create(['full_name' => 'Nam A2', 'gender' => 1]);
        $a3 = User::factory()->create(['full_name' => 'Nam A3', 'gender' => 1]);
        $a4 = User::factory()->create(['full_name' => 'Nu A1', 'gender' => 2]);

        // Tạo 4 VĐV đội B (2 nam + 2 nữ -> đủ)
        $b1 = User::factory()->create(['full_name' => 'Nam B1', 'gender' => 1]);
        $b2 = User::factory()->create(['full_name' => 'Nam B2', 'gender' => 1]);
        $b3 = User::factory()->create(['full_name' => 'Nu B1', 'gender' => 2]);
        $b4 = User::factory()->create(['full_name' => 'Nu B2', 'gender' => 2]);

        // 1. Tạo giải MLP với 5 thành viên (không giới hạn cứng 4 người)
        $tournament = Tournament::create([
            'name' => 'Picki MLP Cup 2026',
            'sport_id' => $sport->id,
            'start_date' => now()->addDay(),
            'duration' => 1,
            'participant' => 'team',
            'play_format' => Tournament::PLAY_FORMAT_TEAM_MLP,
            'max_team' => 8,
            'player_per_team' => 5,
            'gender_policy' => 3,
            'status' => Tournament::OPEN,
            'created_by' => $btc->id,
        ]);
        TournamentStaff::create([
            'tournament_id' => $tournament->id,
            'user_id' => $btc->id,
            'role' => TournamentStaff::ROLE_ORGANIZER,
        ]);

        $this->assertTrue($tournament->isMlp());
        $this->assertSame(TournamentScoringTypeInferrer::MLP, app(TournamentScoringTypeInferrer::class)->resolveScoringType($tournament));

        $inferrer = app(TournamentScoringTypeInferrer::class);
        $tt = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'num_legs' => 1,
            'match_rules' => [['mlp' => $inferrer->defaultMlpConfig()]],
            'format_specific_config' => [
                'ranking' => [
                    TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
                    TournamentType::RANKING_SETS_WON,
                    TournamentType::RANKING_POINTS_WON,
                    TournamentType::RANKING_HEAD_TO_HEAD,
                ],
            ],
        ]);

        $teamA = Team::create(['name' => 'Team Alpha', 'tournament_id' => $tournament->id]);
        $teamA->members()->attach([$a1->id, $a2->id, $a3->id, $a4->id]);

        $teamB = Team::create(['name' => 'Team Beta', 'tournament_id' => $tournament->id]);
        $teamB->members()->attach([$b1->id, $b2->id, $b3->id, $b4->id]);

        $match = Matches::create([
            'tournament_type_id' => $tt->id,
            'round' => 1,
            'home_team_id' => $teamA->id,
            'away_team_id' => $teamB->id,
            'status' => Matches::STATUS_PENDING,
        ]);

        // 2. GET /api/matches/{id}/mlp -> khởi tạo 4 game, cảnh báo mềm "Thiếu nữ" cho Team Alpha
        $detail = $this->actingAs($btc, 'api')
            ->getJson("/api/matches/{$match->id}/mlp")
            ->assertOk()
            ->json('data');

        $this->assertCount(4, $detail['games']);
        $this->assertContains('Thiếu nữ', $detail['home_team']['gender_warnings']);
        $this->assertEmpty($detail['away_team']['gender_warnings']);

        // 3. Lưu đội hình Game 1 (Đôi nữ) có nam -> cảnh báo đỏ mềm nhưng vẫn lưu được
        $lineupResp = $this->actingAs($btc, 'api')
            ->putJson("/api/matches/{$match->id}/games/1/lineup", [
                'home_player_ids' => ['u:' . $a1->id, 'u:' . $a4->id],
                'away_player_ids' => ['u:' . $b3->id, 'u:' . $b4->id],
            ])
            ->assertOk()
            ->json('data');

        $this->assertNotEmpty($lineupResp['games'][0]['lineup_warnings']['home']);
        $this->assertEmpty($lineupResp['games'][0]['lineup_warnings']['away']);

        // 4. Đẩy sự kiện game 1 idempotent theo seq
        $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match->id}/games/1/events", [
                'events' => [
                    ['seq' => 1, 'event_type' => 'rally', 'payload' => ['team' => 'A'], 'ts' => 1700000001],
                    ['seq' => 2, 'event_type' => 'rally', 'payload' => ['team' => 'B'], 'ts' => 1700000002],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.total_events', 2);

        // Gửi lại seq 1, 2 -> không bị nhân đôi
        $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match->id}/games/1/events", [
                'events' => [
                    ['seq' => 1, 'event_type' => 'rally', 'payload' => ['team' => 'A'], 'ts' => 1700000001],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.total_events', 2);

        // 5. Nhập 4 game hòa 2-2 (11-7, 9-11, 11-5, 8-11) -> tự bật DreamBreaker (game 5)
        $tied = $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match->id}/mlp/save", [
                'games' => [
                    ['game_no' => 1, 'score_a' => 11, 'score_b' => 7],
                    ['game_no' => 2, 'score_a' => 9, 'score_b' => 11],
                    ['game_no' => 3, 'score_a' => 11, 'score_b' => 5],
                    ['game_no' => 4, 'score_a' => 8, 'score_b' => 11],
                ],
            ])
            ->assertOk()
            ->json('data');

        $this->assertTrue($tied['dreambreaker_required']);
        $this->assertCount(5, $tied['games']);
        $this->assertSame(MatchMlpGame::TYPE_DREAMBREAKER, $tied['games'][4]['game_type']);

        // 6. Chấm xong DreamBreaker 21-18 -> submit -> BTC confirm -> khóa trận
        $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match->id}/mlp/submit", [
                'games' => [
                    ['game_no' => 5, 'game_type' => 'dreambreaker', 'score_a' => 21, 'score_b' => 18],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.match.status', Matches::STATUS_PENDING_CONFIRMATION)
            ->assertJsonPath('data.match.decided_by', 'dreambreaker')
            ->assertJsonPath('data.match.mlp_home_games_won', 3)
            ->assertJsonPath('data.match.mlp_away_games_won', 2);

        $confirmed = $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match->id}/mlp/confirm")
            ->assertOk()
            ->json('data');

        $this->assertTrue($confirmed['match']['locked']);
        $this->assertSame($teamA->id, $confirmed['match']['winner_id']);

        // Sửa sau khi khóa -> 409 MATCH_LOCKED
        $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match->id}/mlp/save", [
                'games' => [['game_no' => 1, 'score_a' => 11, 'score_b' => 0]],
            ])
            ->assertStatus(409);

        // 7. Kiểm tra StandingsService: hiệu số điểm bao gồm cả điểm DreamBreaker (11+9+11+8+21 = 60 vs 7+11+5+11+18 = 52 => +8)
        $statsA = app(StandingsService::class)->getTeamStats($teamA->id, $tt->id);
        $this->assertSame(1, $statsA['wins']);
        $this->assertSame(8, $statsA['point_diff']);

        // 8. Kiểm tra luật "Dừng khi thắng 3 game" (play_all = false) -> Game 4 tự chuyển skipped
        $stopRules = $inferrer->defaultMlpConfig();
        $stopRules['play_all'] = false;
        $tt->update(['match_rules' => [['mlp' => $stopRules]]]);

        $match2 = Matches::create([
            'tournament_type_id' => $tt->id,
            'round' => 2,
            'home_team_id' => $teamA->id,
            'away_team_id' => $teamB->id,
            'status' => Matches::STATUS_PENDING,
        ]);

        $res2 = $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$match2->id}/mlp/save", [
                'games' => [
                    ['game_no' => 1, 'score_a' => 11, 'score_b' => 6],
                    ['game_no' => 2, 'score_a' => 11, 'score_b' => 8],
                    ['game_no' => 3, 'score_a' => 11, 'score_b' => 4],
                ],
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(MatchMlpGame::STATUS_SKIPPED, $res2['games'][3]['status']);
        $this->assertSame(3, $res2['match']['mlp_home_games_won']);
        $this->assertSame(0, $res2['match']['mlp_away_games_won']);
        $this->assertSame('games', $res2['match']['decided_by']);
    }

    public function test_can_create_single_tournament_one_player_per_team(): void
    {
        Event::fake();

        $sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $organizer = User::factory()->create(['full_name' => 'BTC Đơn']);

        $resp = $this->actingAs($organizer, 'api')
            ->postJson('/api/tournaments/store', [
                'name' => 'Giải Đánh Đơn Test',
                'sport_id' => $sport->id,
                'start_date' => now()->addDays(2)->format('Y-m-d H:i:s'),
                'duration' => 1,
                'participant' => 'player',
                'play_format' => 'single',
                'max_player' => 16,
                'gender_policy' => 3,
                'age_group' => 1,
            ]);

        $resp->assertSuccessful();
        $created = Tournament::where('name', 'Giải Đánh Đơn Test')->latest('id')->first();
        $this->assertNotNull($created);
        $this->assertSame('user', $created->participant);
        $this->assertSame(Tournament::PLAY_FORMAT_SINGLE, $created->play_format);
        $this->assertSame(1, (int) $created->player_per_team);
        $this->assertSame(16, (int) $created->max_player);
        $this->assertSame(16, (int) $created->max_team);
    }

    public function test_mlp_dreambreaker_saves_player_ids_and_pool_completion_advances_to_knockout(): void
    {
        Event::fake();

        $sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $btc = User::factory()->create(['full_name' => 'BTC MLP Mixed']);
        $p1 = User::factory()->create(['gender' => 1]);
        $p2 = User::factory()->create(['gender' => 2]);
        $p3 = User::factory()->create(['gender' => 1]);
        $p4 = User::factory()->create(['gender' => 2]);

        $tournament = Tournament::create([
            'name' => 'Giải MLP Mixed Advance Test',
            'sport_id' => $sport->id,
            'start_date' => now()->addDay(),
            'duration' => 1,
            'status' => Tournament::OPEN,
            'participant' => 'team',
            'play_format' => Tournament::PLAY_FORMAT_TEAM_MLP,
            'player_per_team' => 4,
            'max_team' => 4,
            'created_by' => $btc->id,
        ]);
        TournamentStaff::create([
            'tournament_id' => $tournament->id,
            'user_id' => $btc->id,
            'role' => TournamentStaff::ROLE_ORGANIZER,
        ]);

        $type = TournamentType::createWithFormat($tournament->id, TournamentType::FORMAT_MIXED, [
            'match_rules' => [[
                'scoring_type' => 'mlp',
                'mlp' => [
                    'games' => [
                        ['game_no' => 1, 'type' => 'women'],
                        ['game_no' => 2, 'type' => 'men'],
                        ['game_no' => 3, 'type' => 'mixed'],
                        ['game_no' => 4, 'type' => 'mixed'],
                    ],
                    'game_to' => 11,
                    'win_by' => 2,
                    'play_all' => true,
                    'db_enabled' => true,
                    'db_to' => 15,
                    'db_win_by' => 2,
                    'db_rotation' => 4,
                ],
            ]],
            'format_specific_config' => [[
                'ranking' => [1, 4, 5],
            ]],
        ]);

        $groupB = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng B']);
        $teamA = Team::create(['tournament_id' => $tournament->id, 'name' => 'Team B1']);
        $teamB = Team::create(['tournament_id' => $tournament->id, 'name' => 'Team B2']);
        $teamA->members()->attach([$p1->id, $p2->id]);
        $teamB->members()->attach([$p3->id, $p4->id]);
        $groupB->teams()->attach([$teamA->id, $teamB->id]);

        $poolMatch = Matches::create([
            'tournament_type_id' => $type->id,
            'group_id' => $groupB->id,
            'round' => 1,
            'home_team_id' => $teamA->id,
            'away_team_id' => $teamB->id,
            'status' => Matches::STATUS_PENDING,
        ]);

        $semiMatch = Matches::create([
            'tournament_type_id' => $type->id,
            'group_id' => null,
            'round' => 2,
            'bracket_type' => 'main',
            'home_team_id' => null,
            'away_team_id' => null,
            'status' => Matches::STATUS_PENDING,
        ]);

        PoolAdvancementRule::create([
            'tournament_type_id' => $type->id,
            'group_id' => $groupB->id,
            'rank' => 1,
            'next_match_id' => $semiMatch->id,
            'next_position' => 'home',
        ]);
        PoolAdvancementRule::create([
            'tournament_type_id' => $type->id,
            'group_id' => $groupB->id,
            'rank' => 2,
            'next_match_id' => $semiMatch->id,
            'next_position' => 'away',
        ]);

        // 1. Save 4 regular games (2-2) + DreamBreaker with player IDs & custom score 11-18
        $saved = $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$poolMatch->id}/mlp/save", [
                'games' => [
                    ['game_no' => 1, 'score_a' => 11, 'score_b' => 7],
                    ['game_no' => 2, 'score_a' => 9, 'score_b' => 11],
                    ['game_no' => 3, 'score_a' => 11, 'score_b' => 4],
                    ['game_no' => 4, 'score_a' => 1, 'score_b' => 11],
                    [
                        'game_no' => 5,
                        'game_type' => 'dreambreaker',
                        'home_player_ids' => ['u:' . $p1->id, 'u:' . $p2->id],
                        'away_player_ids' => ['u:' . $p3->id, 'u:' . $p4->id],
                        'score_a' => 11,
                        'score_b' => 18,
                    ],
                ],
            ])
            ->assertOk()
            ->json('data');

        $dbGame = collect($saved['games'])->firstWhere('game_type', MatchMlpGame::TYPE_DREAMBREAKER);
        $this->assertNotNull($dbGame);
        $this->assertSame(['u:' . $p1->id, 'u:' . $p2->id], $dbGame['home_player_ids']);
        $this->assertSame(['u:' . $p3->id, 'u:' . $p4->id], $dbGame['away_player_ids']);
        $this->assertSame(11, $dbGame['score_a']);
        $this->assertSame(18, $dbGame['score_b']);

        // 2. Confirm pool match -> Bảng B xong hết -> tự điền Nhất/Nhì Bảng B vào Bán kết
        $this->actingAs($btc, 'api')
            ->postJson("/api/matches/{$poolMatch->id}/mlp/confirm")
            ->assertOk();

        $semiMatch->refresh();
        $this->assertEquals($teamB->id, $semiMatch->home_team_id);
        $this->assertEquals($teamA->id, $semiMatch->away_team_id);
    }
}
