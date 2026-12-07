<?php

namespace Tests\Feature;

use App\Models\CompetitionLocation;
use App\Models\Participant;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TournamentRallyAutoGenerateTest extends TestCase
{
    use RefreshDatabase;

    private function makeRallyMixedTournament(): array
    {
        $creator = User::factory()->create([
            'is_banned' => false,
            'is_guest' => false,
            'is_merged' => false,
        ]);
        $sport = Sport::firstOrCreate(['slug' => 'pickleball'], ['name' => 'Pickleball']);
        $location = CompetitionLocation::create([
            'name' => 'Test Court',
            'address' => '123 Street',
            'latitude' => 10.77,
            'longitude' => 106.70,
            'is_banned' => false,
        ]);

        $tournament = Tournament::create([
            'name' => 'Minh Hằng & Friend',
            'sport_id' => $sport->id,
            'competition_location_id' => $location->id,
            'start_date' => now()->addDay(),
            'end_date' => now()->addDays(2),
            'duration' => 1440,
            'participant' => 'team',
            'max_team' => 8,
            'player_per_team' => 4, // Rally
            'status' => Tournament::OPEN,
            'created_by' => $creator->id,
        ]);

        $teams = collect();
        for ($i = 1; $i <= 8; $i++) {
            $team = Team::create([
                'name' => "Đội {$i}",
                'tournament_id' => $tournament->id,
            ]);
            // Mix of real & guest members (teams 1, 6, 7, 8 all guests)
            for ($m = 1; $m <= 4; $m++) {
                $p = Participant::create([
                    'tournament_id' => $tournament->id,
                    'user_id' => null,
                    'type' => 'guest',
                    'is_guest' => true,
                    'guest_name' => "Guest {$i}-{$m}",
                    'is_confirmed' => true,
                    'team_id' => $team->id,
                ]);
                DB::table('team_members')->insert([
                    'team_id' => $team->id,
                    'user_id' => null,
                    'participant_id' => $p->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            $teams->push($team);
        }

        // Store TournamentType via API like the app does
        $storeRes = $this->actingAs($creator, 'api')->postJson('/api/tournament-types/store', [
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_MIXED,
            'match_rules' => [
                [
                    'stage_points' => [10, 20, 30],
                ],
            ],
            'format_specific_config' => [
                [
                    'pool_stage' => [
                        'number_competing_teams' => 2,
                        'num_advancing_teams' => 2,
                    ],
                    'has_resurrection_bracket' => false,
                    'has_third_place_match' => true,
                    'ranking' => [1, 4, 5],
                ],
            ],
        ]);
        $storeRes->assertStatus(200);

        $type = TournamentType::where('tournament_id', $tournament->id)->firstOrFail();

        return [$creator, $tournament, $type, $teams];
    }

    public function test_auto_generate_matches_works_for_rally_mixed(): void
    {
        [$creator, $tournament, $type, $teams] = $this->makeRallyMixedTournament();

        $res = $this->actingAs($creator, 'api')
            ->postJson("/api/tournament-types/{$type->id}/auto-generate-matches");

        $res->assertStatus(200);
        $this->assertGreaterThan(0, $type->matches()->count());
    }

    public function test_assign_teams_and_generate_works_for_rally_mixed(): void
    {
        [$creator, $tournament, $type, $teams] = $this->makeRallyMixedTournament();
        $groups = $type->groups()->orderBy('id')->get();
        $this->assertCount(2, $groups);

        $res = $this->actingAs($creator, 'api')
            ->postJson("/api/tournament-types/{$type->id}/assign-teams-and-generate", [
                'groups' => [
                    [
                        'group_id' => $groups[0]->id,
                        'team_ids' => $teams->slice(0, 4)->pluck('id')->values()->all(),
                    ],
                    [
                        'group_id' => $groups[1]->id,
                        'team_ids' => $teams->slice(4, 4)->pluck('id')->values()->all(),
                    ],
                ],
            ]);

        $res->assertStatus(200);
        $this->assertGreaterThan(0, $type->matches()->count());
    }

    /**
     * Khi nhập xong tất cả các trận vòng bảng theo thể thức Rally (qua MatchStageService),
     * các trận Bán kết (round 2) phải tự động được fill đúng Nhất/Nhì từng bảng,
     * và sau khi nhập xong Bán kết thì Chung kết + Tranh hạng 3 cũng tự động được fill.
     */
    public function test_rally_completing_pool_and_knockout_stages_auto_fills_next_rounds(): void
    {
        [$creator, $tournament, $type, $teams] = $this->makeRallyMixedTournament();

        $this->actingAs($creator, 'api')
            ->postJson("/api/tournament-types/{$type->id}/auto-generate-matches")
            ->assertStatus(200);

        $stageService = app(\App\Services\MatchStageService::class);

        $completeRallyMatch = function (\App\Models\Matches $match, bool $homeWins) use ($stageService, $creator): void {
            $stages = [
                ['stage_no' => 1, 'cumulative_score_a' => $homeWins ? 10 : 7,  'cumulative_score_b' => $homeWins ? 7 : 10],
                ['stage_no' => 2, 'cumulative_score_a' => $homeWins ? 20 : 14, 'cumulative_score_b' => $homeWins ? 14 : 20],
                ['stage_no' => 3, 'cumulative_score_a' => $homeWins ? 30 : 21, 'cumulative_score_b' => $homeWins ? 21 : 30],
            ];
            $stageService->upsertStages($match->fresh(), $stages, $creator->id);
        };

        // Hoàn thành toàn bộ 12 trận vòng bảng (round = 1)
        $poolMatches = $type->matches()->where('round', 1)->orderBy('id')->get();
        $this->assertCount(12, $poolMatches);

        foreach ($poolMatches as $match) {
            // Đội có team_id nhỏ hơn luôn thắng để có thứ hạng rõ ràng 1, 2, 3, 4 trong mỗi bảng
            $homeWins = (int) $match->home_team_id < (int) $match->away_team_id;
            $completeRallyMatch($match, $homeWins);
        }

        // Kiểm tra 2 trận Bán kết (round = 2) đã được fill đủ cả home & away
        $semiMatches = $type->matches()->where('round', 2)->orderBy('id')->get();
        $this->assertCount(2, $semiMatches);

        foreach ($semiMatches as $semi) {
            $this->assertNotNull($semi->home_team_id, 'Bán kết phải được fill home_team_id sau khi xong vòng bảng Rally.');
            $this->assertNotNull($semi->away_team_id, 'Bán kết phải được fill away_team_id sau khi xong vòng bảng Rally.');
        }

        // Hoàn thành 2 trận Bán kết → Chung kết & Tranh hạng 3 phải tự động được fill
        $semiWinners = [];
        $semiLosers = [];
        foreach ($semiMatches as $semi) {
            $completeRallyMatch($semi, true);
            $semiWinners[] = (int) $semi->home_team_id;
            $semiLosers[] = (int) $semi->away_team_id;
        }

        $finalMatch = $type->matches()->where('round', 3)->where('is_third_place', false)->firstOrFail();
        $thirdPlaceMatch = $type->matches()->where('is_third_place', true)->firstOrFail();

        $this->assertEqualsCanonicalizing($semiWinners, [(int) $finalMatch->home_team_id, (int) $finalMatch->away_team_id]);
        $this->assertEqualsCanonicalizing($semiLosers, [(int) $thirdPlaceMatch->home_team_id, (int) $thirdPlaceMatch->away_team_id]);
    }

    /**
     * Không cho phép gọi POST /api/tournament-types/store tạo trùng tournament_type thứ 2
     * trên cùng một giải đấu.
     */
    public function test_store_blocks_duplicate_tournament_type_for_same_tournament(): void
    {
        [$creator, $tournament, $type] = $this->makeRallyMixedTournament();

        $dupRes = $this->actingAs($creator, 'api')->postJson('/api/tournament-types/store', [
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_MIXED,
            'match_rules' => [
                ['stage_points' => [10, 20, 30]],
            ],
            'format_specific_config' => [[
                'pool_stage' => [
                    'number_competing_teams' => 2,
                    'num_advancing_teams' => 2,
                ],
                'ranking' => [1, 4, 5],
            ]],
        ]);

        $dupRes->assertStatus(409);
        $this->assertSame(1, TournamentType::where('tournament_id', $tournament->id)->count());
    }

    /**
     * Kiểm tra is_final trong API bracket:
     * - Round Robin: mọi trận (kể cả vòng cuối) đều is_final = false.
     * - Mixed/Elimination khi filter theo court/referee chỉ chứa Bán kết: Bán kết vẫn phải is_final = false.
     */
    public function test_bracket_is_final_is_accurate_for_round_robin_and_filtered_mixed(): void
    {
        [$creator, $tournament, $type] = $this->makeRallyMixedTournament();

        $this->actingAs($creator, 'api')
            ->postJson("/api/tournament-types/{$type->id}/auto-generate-matches")
            ->assertStatus(200);

        // Gán Bán kết (round 2) sang sân 2, Chung kết (round 3) ở sân 1
        $type->matches()->where('round', 2)->update(['court' => 2]);
        $type->matches()->where('round', 3)->update(['court' => 1]);

        // Filter theo court=2 (chỉ có Bán kết) → is_final phải là false (không bị nhảy thành true)
        $filteredRes = $this->actingAs($creator, 'api')
            ->getJson("/api/tournament-types/{$type->id}/bracket?court=2");
        $filteredRes->assertStatus(200);
        $knockoutRounds = $filteredRes->json('data.knockout_stage');
        $this->assertNotEmpty($knockoutRounds);
        foreach ($knockoutRounds as $roundData) {
            foreach ($roundData['matches'] as $m) {
                $this->assertFalse((bool) $m['is_final'], 'Bán kết khi filter theo sân không được đánh is_final = true.');
            }
        }

        // Round Robin: mọi vòng (kể cả vòng cuối) đều is_final = false
        $sport = Sport::firstOrCreate(['slug' => 'pickleball'], ['name' => 'Pickleball']);
        $rrTournament = Tournament::create([
            'name' => 'RR Bracket Test',
            'sport_id' => $sport->id,
            'start_date' => now()->addDay(),
            'end_date' => now()->addDays(2),
            'duration' => 1440,
            'participant' => 'team',
            'max_team' => 4,
            'player_per_team' => 2,
            'status' => Tournament::OPEN,
            'created_by' => $creator->id,
        ]);
        for ($i = 1; $i <= 4; $i++) {
            Team::create(['name' => "RR {$i}", 'tournament_id' => $rrTournament->id]);
        }

        $this->actingAs($creator, 'api')->postJson('/api/tournament-types/store', [
            'tournament_id' => $rrTournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'match_rules' => [['sets_per_match' => 1, 'points_to_win_set' => 11, 'winning_rule' => 1]],
            'format_specific_config' => [['ranking' => [1, 4, 5]]],
        ])->assertStatus(200);

        $rrType = TournamentType::where('tournament_id', $rrTournament->id)->firstOrFail();
        $rrRes = $this->actingAs($creator, 'api')
            ->getJson("/api/tournament-types/{$rrType->id}/bracket");
        $rrRes->assertStatus(200);

        foreach ($rrRes->json('data.bracket') as $roundData) {
            foreach ($roundData['matches'] as $m) {
                $this->assertFalse((bool) $m['is_final'], 'Khi còn nhiều trận chưa xong, tất cả trận Round Robin phải is_final = false.');
            }
        }

        // Hoàn thành 5/6 trận → chỉ duy nhất trận còn lại có is_final = true
        $rrMatches = $rrType->matches()->orderBy('id')->get();
        $this->assertCount(6, $rrMatches);
        $lastPendingMatch = $rrMatches->last();
        foreach ($rrMatches->slice(0, 5) as $m) {
            $m->update([
                'status' => \App\Models\Matches::STATUS_COMPLETED,
                'winner_id' => $m->home_team_id,
            ]);
        }

        $rrResOneLeft = $this->actingAs($creator, 'api')
            ->getJson("/api/tournament-types/{$rrType->id}/bracket");
        $rrResOneLeft->assertStatus(200);

        $finalMatchIds = [];
        foreach ($rrResOneLeft->json('data.bracket') as $roundData) {
            foreach ($roundData['matches'] as $m) {
                if (!empty($m['is_final'])) {
                    $finalMatchIds[] = (int) $m['match_id'];
                }
            }
        }
        $this->assertSame([(int) $lastPendingMatch->id], $finalMatchIds, 'Khi chỉ còn 1 trận chưa hoàn thành, duy nhất trận đó phải có is_final = true.');

        // Hoàn thành nốt trận cuối (6/6) → tất cả lại về is_final = false
        $lastPendingMatch->update([
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'winner_id' => $lastPendingMatch->home_team_id,
        ]);

        $rrResAllDone = $this->actingAs($creator, 'api')
            ->getJson("/api/tournament-types/{$rrType->id}/bracket");
        $rrResAllDone->assertStatus(200);
        foreach ($rrResAllDone->json('data.bracket') as $roundData) {
            foreach ($roundData['matches'] as $m) {
                $this->assertFalse((bool) $m['is_final'], 'Khi đã xong toàn bộ 6/6 trận, không còn trận pending nào là is_final.');
            }
        }
    }

    /**
     * Đảm bảo TournamentScoreUpdated không vượt giới hạn 10240 bytes của Pusher
     * kể cả khi giải có > 60 trận, vẫn giữ đủ trận đang đá (kể cả confirm = null) + trận trigger vừa chốt.
     */
    public function test_tournament_score_updated_payload_stays_under_pusher_10kb_limit(): void
    {
        [$creator, $tournament, $type, $teams] = $this->makeRallyMixedTournament();

        // Tạo 65 trận trong giải (60 trận chưa đá / đã xong, 2 trận đang đá, 1 trận vừa confirm làm trigger)
        for ($i = 0; $i < 60; $i++) {
            \App\Models\Matches::create([
                'tournament_type_id' => $type->id,
                'round' => 1,
                'leg' => 1,
                'home_team_id' => $teams[0]->id,
                'away_team_id' => $teams[1]->id,
                'status' => $i % 2 === 0 ? \App\Models\Matches::STATUS_PENDING : \App\Models\Matches::STATUS_COMPLETED,
                'is_bye' => false,
            ]);
        }

        $liveMatch = \App\Models\Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teams[2]->id,
            'away_team_id' => $teams[3]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'live_status' => \App\Models\Matches::LIVE_STATUS_PLAYING,
            'started_at' => now(),
            'home_team_confirm' => 0,
            'away_team_confirm' => 0,
            'is_bye' => false,
        ]);

        $triggerJustFinished = \App\Models\Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teams[4]->id,
            'away_team_id' => $teams[5]->id,
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'live_status' => \App\Models\Matches::LIVE_STATUS_FINISHED,
            'started_at' => now()->subMinutes(10),
            'home_team_confirm' => 1,
            'away_team_confirm' => 1,
            'is_bye' => false,
        ]);

        $event = new \App\Events\TournamentScoreUpdated($tournament->id, $triggerJustFinished);
        $payload = $event->broadcastWith();
        $bytes = strlen(json_encode($payload));

        $this->assertLessThan(10240, $bytes, 'Payload socket phải nhỏ hơn 10240 bytes của Pusher.');
        $matchIds = array_column($payload['matches'], 'match_id');
        $this->assertCount(2, $matchIds);
        $this->assertSame($triggerJustFinished->id, $matchIds[0], 'Trận trigger phải đứng đầu mảng matches.');
        $this->assertContains($liveMatch->id, $matchIds, 'Trận đang diễn ra phải nằm trong snapshot.');
    }

    /**
     * Đảm bảo API GET /api/matches/detail/{id} và POST /api/matches/confirm-result/{id}
     * luôn trả field `is_final` chính xác cho cả Mixed/Elimination lẫn Round Robin.
     */
    public function test_match_detail_and_confirm_result_include_is_final(): void
    {
        \Illuminate\Support\Facades\Event::fake([
            \App\Events\SuperAdmin\TournamentMatchUpdated::class,
            \App\Events\MatchScorePublicUpdated::class,
            \App\Events\TournamentScoreUpdated::class,
            \App\Events\TournamentAdvanced::class,
            \App\Events\TournamentCompleted::class,
        ]);

        // 1. Mixed: pool -> false, bán kết -> false, tranh hạng 3 -> false, chung kết -> true
        [$creator, $tournament, $mixedType, $teams] = $this->makeRallyMixedTournament();
        $group = \App\Models\Group::create([
            'tournament_type_id' => $mixedType->id,
            'name' => 'Bảng A',
        ]);

        $poolMatch = \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => $group->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[1]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'is_bye' => false,
        ]);
        $semiMatch = \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 1,
            'leg' => 1,
            'bracket_type' => 'main',
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[1]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'is_bye' => false,
        ]);
        $thirdPlaceMatch = \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 2,
            'leg' => 1,
            'bracket_type' => 'main',
            'is_third_place' => true,
            'home_team_id' => $teams[2]->id,
            'away_team_id' => $teams[3]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'is_bye' => false,
        ]);
        $finalMatch = \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 2,
            'leg' => 1,
            'bracket_type' => 'main',
            'is_third_place' => false,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[4]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'is_bye' => false,
        ]);

        $this->actingAs($creator, 'api')->getJson("/api/matches/detail/{$poolMatch->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', false);
        $this->actingAs($creator, 'api')->getJson("/api/matches/detail/{$semiMatch->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', false);
        $this->actingAs($creator, 'api')->getJson("/api/matches/detail/{$thirdPlaceMatch->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', false);
        $this->actingAs($creator, 'api')->getJson("/api/matches/detail/{$finalMatch->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', true);

        // 2. Round Robin (2 trận): trận 1 confirm -> is_final = false; trận 2 detail & confirm -> is_final = true
        $rrType = \App\Models\TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => \App\Models\TournamentType::FORMAT_ROUND_ROBIN,
            'num_legs' => 1,
            'match_rules' => [[
                'sets_per_match' => 1,
                'points_to_win_set' => 11,
                'winning_rule' => 2,
                'max_points' => 15,
            ]],
        ]);

        $rr1 = \App\Models\Matches::create([
            'tournament_type_id' => $rrType->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[1]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'is_bye' => false,
        ]);
        $rr2 = \App\Models\Matches::create([
            'tournament_type_id' => $rrType->id,
            'round' => 2,
            'leg' => 1,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[2]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'is_bye' => false,
        ]);

        foreach ([[$rr1, $teams[0]->id, $teams[1]->id], [$rr2, $teams[0]->id, $teams[2]->id]] as [$m, $hId, $aId]) {
            \App\Models\MatchResult::create([
                'match_id' => $m->id,
                'team_id' => $hId,
                'set_number' => 1,
                'score' => 11,
                'team_score' => 11,
                'opponent_score' => 5,
                'won_match' => true,
            ]);
            \App\Models\MatchResult::create([
                'match_id' => $m->id,
                'team_id' => $aId,
                'set_number' => 1,
                'score' => 5,
                'team_score' => 5,
                'opponent_score' => 11,
                'won_match' => false,
            ]);
        }

        $this->actingAs($creator, 'api')->getJson("/api/matches/detail/{$rr1->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', false);

        $this->actingAs($creator, 'api')->postJson("/api/matches/confirm-result/{$rr1->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', false);

        // Giờ chỉ còn duy nhất rr2 chưa xong -> detail và confirm đều phải trả is_final = true
        $this->actingAs($creator, 'api')->getJson("/api/matches/detail/{$rr2->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', true);

        $this->actingAs($creator, 'api')->postJson("/api/matches/confirm-result/{$rr2->id}")
            ->assertStatus(200)->assertJsonPath('data.is_final', true);
    }

    /**
     * Đảm bảo API GET /api/tournaments/{id}/leaderboard trả đúng field `last_round`
     * theo số vòng thực tế của nhánh knockout (không hardcode round 3 = Bán kết, round 2 = Tứ kết).
     */
    public function test_leaderboard_last_round_matches_actual_knockout_rounds(): void
    {
        [$creator, $tournament, $mixedType, $teams] = $this->makeRallyMixedTournament();
        $group = \App\Models\Group::create([
            'tournament_type_id' => $mixedType->id,
            'name' => 'Bảng A',
        ]);

        // Tạo TeamRanking cho 6 đội (4 đội vào knockout + 2 đội dừng ở vòng bảng)
        for ($i = 0; $i < 6; $i++) {
            \App\Models\TeamRanking::create([
                'tournament_type_id' => $mixedType->id,
                'group_id' => $group->id,
                'team_id' => $teams[$i]->id,
                'rank' => $i + 1,
            ]);
        }

        // Vòng bảng (round = 1, group_id != null) — đội 4 & 5 chỉ đá vòng bảng
        \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => $group->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teams[4]->id,
            'away_team_id' => $teams[5]->id,
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'winner_id' => $teams[4]->id,
            'is_bye' => false,
        ]);

        // Bán kết (round = 2, group_id = null): team 0 vs team 2, team 1 vs team 3
        \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 2,
            'leg' => 1,
            'bracket_type' => 'main',
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[2]->id,
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'winner_id' => $teams[0]->id,
            'is_bye' => false,
        ]);
        \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 2,
            'leg' => 1,
            'bracket_type' => 'main',
            'home_team_id' => $teams[1]->id,
            'away_team_id' => $teams[3]->id,
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'winner_id' => $teams[1]->id,
            'is_bye' => false,
        ]);

        // Chung kết (round = 3): team 0 thắng team 1
        \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 3,
            'leg' => 1,
            'bracket_type' => 'main',
            'is_third_place' => false,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[1]->id,
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'winner_id' => $teams[0]->id,
            'is_bye' => false,
        ]);

        // Tranh hạng ba (round = 3, is_third_place = true): team 2 thắng team 3
        \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'group_id' => null,
            'round' => 3,
            'leg' => 1,
            'bracket_type' => 'main',
            'is_third_place' => true,
            'home_team_id' => $teams[2]->id,
            'away_team_id' => $teams[3]->id,
            'status' => \App\Models\Matches::STATUS_COMPLETED,
            'winner_id' => $teams[2]->id,
            'is_bye' => false,
        ]);

        $res = $this->actingAs($creator, 'api')
            ->getJson("/api/tournaments/{$tournament->id}/leaderboard?sport_id={$tournament->sport_id}");
        $res->assertStatus(200);

        $byTeamId = collect($res->json('data.leaderboard'))->keyBy('id');

        $this->assertSame('Chung kết', $byTeamId[$teams[0]->id]['last_round'], 'Đội vô địch phải có last_round = Chung kết.');
        $this->assertSame('Chung kết', $byTeamId[$teams[1]->id]['last_round'], 'Đội á quân phải có last_round = Chung kết.');
        $this->assertSame('Bán kết', $byTeamId[$teams[2]->id]['last_round'], 'Đội hạng 3 phải có last_round = Bán kết.');
        $this->assertSame('Bán kết', $byTeamId[$teams[3]->id]['last_round'], 'Đội hạng 4 phải có last_round = Bán kết.');
        $this->assertSame('Vòng bảng', $byTeamId[$teams[4]->id]['last_round'], 'Đội dừng ở vòng bảng phải có last_round = Vòng bảng.');
        $this->assertSame('Vòng bảng', $byTeamId[$teams[5]->id]['last_round'], 'Đội dừng ở vòng bảng phải có last_round = Vòng bảng.');
    }

    /**
     * Đảm bảo API POST /api/matches/update/{matchId} lưu thẳng court_id/court + referee_id
     * cho Admin/BTC giải (không cần setup trước court-board, không xóa điểm cũ khi chỉ gán sân/trọng tài),
     * đồng thời chặn Trọng tài thường tự ý đổi sân/trọng tài (403).
     */
    public function test_update_match_saves_court_and_referee_for_admin_btc_only(): void
    {
        \Illuminate\Support\Facades\Event::fake([
            \App\Events\SuperAdmin\TournamentMatchUpdated::class,
            \App\Events\MatchScorePublicUpdated::class,
            \App\Events\TournamentScoreUpdated::class,
        ]);

        [$creator, $tournament, $mixedType, $teams] = $this->makeRallyMixedTournament();
        $referee = \App\Models\User::factory()->create(['role' => \App\Models\User::PLAYER, 'is_super_admin' => false]);
        $tournament->staff()->attach($referee->id, ['role' => \App\Models\TournamentStaff::ROLE_REFEREE]);

        $court1 = \App\Models\TournamentCourt::create([
            'tournament_id' => $tournament->id,
            'name' => 'Sân 1',
            'sort_order' => 1,
        ]);
        $court2 = \App\Models\TournamentCourt::create([
            'tournament_id' => $tournament->id,
            'name' => 'Sân 2',
            'sort_order' => 2,
        ]);

        $match = \App\Models\Matches::create([
            'tournament_type_id' => $mixedType->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teams[0]->id,
            'away_team_id' => $teams[1]->id,
            'status' => \App\Models\Matches::STATUS_PENDING,
            'live_status' => \App\Models\Matches::LIVE_STATUS_WAITING,
            'is_bye' => false,
        ]);

        // 1. Admin/BTC gán thẳng court_id + referee_id (không gửi results) -> lưu thành công, không tự đổi sang playing
        $res = $this->actingAs($creator, 'api')
            ->postJson("/api/matches/update/{$match->id}", [
                'court_id' => $court1->id,
                'referee_id' => $referee->id,
            ]);
        $res->assertStatus(200)
            ->assertJsonPath('data.legs.0.court_id', $court1->id)
            ->assertJsonPath('data.legs.0.court_name', 'Sân 1')
            ->assertJsonPath('data.legs.0.court', 1)
            ->assertJsonPath('data.legs.0.referee.id', $referee->id);

        $match->refresh();
        $this->assertSame($court1->id, (int) $match->court_id);
        $this->assertSame(1, (int) $match->court);
        $this->assertSame($referee->id, (int) $match->referee_id);
        $this->assertNull($match->started_at, 'Chỉ gán sân/trọng tài không được tự đánh dấu started_at.');

        // 2. Trọng tài thường cố đổi sân -> bị chặn 403
        $this->actingAs($referee, 'api')
            ->postJson("/api/matches/update/{$match->id}", [
                'court_id' => $court2->id,
            ])
            ->assertStatus(403);

        // 3. Trọng tài thường gửi điểm (giữ nguyên court_id & referee_id hiện tại) -> vẫn lưu điểm bình thường
        $this->actingAs($referee, 'api')
            ->postJson("/api/matches/update/{$match->id}", [
                'court_id' => $court1->id,
                'referee_id' => $referee->id,
                'results' => [
                    ['set_number' => 1, 'team_id' => $teams[0]->id, 'score' => 11],
                    ['set_number' => 1, 'team_id' => $teams[1]->id, 'score' => 7],
                ],
            ])
            ->assertStatus(200);
        $this->assertSame(2, $match->results()->count());

        // 4. Admin/BTC đổi sang sân 2 (không gửi results) -> điểm cũ vẫn giữ nguyên, không bị xóa
        $this->actingAs($creator, 'api')
            ->postJson("/api/matches/update/{$match->id}", [
                'court_id' => $court2->id,
                'referee_id' => null,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.legs.0.court_id', $court2->id)
            ->assertJsonPath('data.legs.0.referee', null);

        $this->assertSame(2, $match->results()->count(), 'Đổi sân/trọng tài không được xóa điểm số cũ.');

        // 5. Rally saveStages: chỉ gán sân/trọng tài không gửi stages -> giữ nguyên stages cũ; gửi stages mới -> ghi đè sạch
        $rallyRes1 = $this->actingAs($creator, 'api')
            ->postJson("/api/matches/{$match->id}/stages", [
                'court_id' => $court1->id,
                'referee_id' => $referee->id,
                'stages' => [
                    ['stage_no' => 1, 'cumulative_score_a' => 10, 'cumulative_score_b' => 6],
                    ['stage_no' => 2, 'cumulative_score_a' => 15, 'cumulative_score_b' => 10],
                ],
            ]);
        $rallyRes1->assertStatus(200)
            ->assertJsonPath('data.court_id', $court1->id)
            ->assertJsonPath('data.referee.id', $referee->id)
            ->assertJsonCount(2, 'data.stages');

        // Chỉ đổi sân ở rally (không gửi stages) -> 2 stages cũ vẫn giữ nguyên
        $rallyRes2 = $this->actingAs($creator, 'api')
            ->postJson("/api/matches/{$match->id}/stages", [
                'court_id' => $court2->id,
                'stages' => [],
            ]);
        $rallyRes2->assertStatus(200)
            ->assertJsonPath('data.court_id', $court2->id)
            ->assertJsonCount(2, 'data.stages');

        // Trọng tài thường cố đổi sân ở rally -> 403
        $this->actingAs($referee, 'api')
            ->postJson("/api/matches/{$match->id}/stages", [
                'court_id' => $court1->id,
            ])
            ->assertStatus(403);

        // Ghi đè lại chỉ còn stage 1 -> stage 2 cũ bị xóa sạch
        $rallyRes3 = $this->actingAs($creator, 'api')
            ->postJson("/api/matches/{$match->id}/stages", [
                'stages' => [
                    ['stage_no' => 1, 'cumulative_score_a' => 10, 'cumulative_score_b' => 8],
                ],
            ]);
        $rallyRes3->assertStatus(200)
            ->assertJsonCount(1, 'data.stages')
            ->assertJsonPath('data.stages.0.cumulative_score_b', 8)
            ->assertJsonPath('data.is_final', true);

        // GET /api/matches/{matchId}/stages cũng phải trả is_final
        $this->actingAs($creator, 'api')
            ->getJson("/api/matches/{$match->id}/stages")
            ->assertStatus(200)
            ->assertJsonPath('data.is_final', true);
    }
}
