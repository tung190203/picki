<?php

namespace Tests\Feature;

use App\Models\Matches;
use App\Models\MiniMatch;
use App\Models\MiniTeam;
use App\Models\MiniTeamMember;
use App\Models\MiniTournament;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class AppAdminMatchScoringPermissionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function ensureSport(): Sport
    {
        return Sport::firstOrCreate(['slug' => 'pickleball'], ['name' => 'Pickleball']);
    }

    public function test_app_admin_can_score_and_confirm_tournament_match_even_when_claimed_by_another_referee(): void
    {
        $sport = $this->ensureSport();
        $creator = User::factory()->create();
        $otherReferee = User::factory()->create();
        $outsider = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);
        $appAdmin = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => true]);

        $tournament = Tournament::create([
            'name' => 'Giải Test Admin Quyền',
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

        $type = TournamentType::create([
            'tournament_id' => $tournament->id,
            'format' => TournamentType::FORMAT_ROUND_ROBIN,
            'match_rules' => [[
                'sets_per_match' => 1,
                'points_to_win_set' => 11,
                'winning_rule' => 2,
            ]],
            'num_legs' => 1,
        ]);

        $teamA = Team::create(['name' => 'Team A', 'tournament_id' => $tournament->id]);
        $teamB = Team::create(['name' => 'Team B', 'tournament_id' => $tournament->id]);

        // Trận đang được giao cho trọng tài khác (live_status = playing, referee_id = otherReferee)
        $match = Matches::create([
            'tournament_type_id' => $type->id,
            'round' => 1,
            'leg' => 1,
            'home_team_id' => $teamA->id,
            'away_team_id' => $teamB->id,
            'status' => Matches::STATUS_PENDING,
            'live_status' => Matches::LIVE_STATUS_PLAYING,
            'referee_id' => $otherReferee->id,
        ]);

        // User thường bên ngoài bị chặn
        $this->assertFalse($tournament->hasScoringPermission($outsider->id));
        $this->assertTrue($match->isClaimedByAnotherReferee($outsider->id));

        // Admin toàn app có quyền nhập điểm & không bị khóa bởi trọng tài khác
        $this->assertTrue($tournament->hasScoringPermission($appAdmin->id));
        $this->assertFalse($match->isClaimedByAnotherReferee($appAdmin->id));

        // Admin toàn app nhập điểm thành công
        $updateRes = $this->actingAs($appAdmin, 'api')->postJson("/api/matches/update/{$match->id}", [
            'results' => [
                ['set_number' => 1, 'team_id' => $teamA->id, 'score' => 11],
                ['set_number' => 1, 'team_id' => $teamB->id, 'score' => 7],
            ],
        ]);
        $updateRes->assertStatus(200);

        // Admin toàn app xác nhận kết quả thành công dù trận đang giao trọng tài khác
        $confirmRes = $this->actingAs($appAdmin, 'api')->postJson("/api/matches/confirm-result/{$match->id}");
        $confirmRes->assertStatus(200);

        $match->refresh();
        $this->assertSame(Matches::STATUS_COMPLETED, $match->status);
        $this->assertTrue((bool) $match->home_team_confirm);
        $this->assertTrue((bool) $match->away_team_confirm);
    }

    public function test_app_admin_can_score_and_confirm_mini_tournament_match_without_being_assigned(): void
    {
        $sport = $this->ensureSport();
        $creator = User::factory()->create();
        $p1 = User::factory()->create();
        $p2 = User::factory()->create();
        $outsider = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);
        $appAdmin = User::factory()->create(['role' => User::ADMIN, 'is_super_admin' => false]);

        $mini = MiniTournament::create([
            'name' => 'Kèo Test Admin Quyền',
            'sport_id' => $sport->id,
            'created_by' => $creator->id,
            'status' => MiniTournament::STATUS_OPEN,
            'format' => MiniTournament::FORMAT_SINGLE,
            'match_format' => MiniTournament::MATCH_FORMAT_STANDARD,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
            'set_number' => 1,
            'base_points' => 11,
            'points_difference' => 2,
            'has_fee' => false,
        ]);

        $team1 = MiniTeam::create(['mini_tournament_id' => $mini->id, 'name' => 'T1']);
        $team2 = MiniTeam::create(['mini_tournament_id' => $mini->id, 'name' => 'T2']);
        MiniTeamMember::create(['mini_team_id' => $team1->id, 'user_id' => $p1->id]);
        MiniTeamMember::create(['mini_team_id' => $team2->id, 'user_id' => $p2->id]);

        $miniMatch = MiniMatch::create([
            'mini_tournament_id' => $mini->id,
            'team1_id' => $team1->id,
            'team2_id' => $team2->id,
            'status' => MiniMatch::STATUS_PENDING,
            'is_bye' => false,
        ]);

        $setPayload = [
            'sets' => [[
                'set_number' => 1,
                'results' => [
                    ['team_id' => $team1->id, 'score' => 11],
                    ['team_id' => $team2->id, 'score' => 5],
                ],
            ]],
        ];

        // Outsider bị chặn
        $this->assertFalse($mini->hasScoringPermission($outsider->id));
        $this->actingAs($outsider, 'api')
            ->postJson("/api/mini-matches/add-set/{$miniMatch->id}", $setPayload)
            ->assertStatus(403);

        // App admin (role = admin) nhập điểm và xác nhận thành công dù không nằm trong kèo
        $this->assertTrue($mini->hasScoringPermission($appAdmin->id));

        $addSetRes = $this->actingAs($appAdmin, 'api')
            ->postJson("/api/mini-matches/add-set/{$miniMatch->id}", $setPayload);
        $addSetRes->assertStatus(200);

        $confirmRes = $this->actingAs($appAdmin, 'api')
            ->postJson("/api/mini-matches/confirm-result/{$miniMatch->id}");
        $confirmRes->assertStatus(200);

        $miniMatch->refresh();
        $this->assertSame(MiniMatch::STATUS_COMPLETED, $miniMatch->status);
        $this->assertTrue((bool) $miniMatch->team1_confirm);
        $this->assertTrue((bool) $miniMatch->team2_confirm);
    }
}
