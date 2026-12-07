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
}
