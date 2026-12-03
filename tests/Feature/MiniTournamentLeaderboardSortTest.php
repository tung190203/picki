<?php

namespace Tests\Feature;

use App\Models\MiniMatch;
use App\Models\MiniMatchResult;
use App\Models\MiniParticipant;
use App\Models\MiniTeam;
use App\Models\MiniTeamMember;
use App\Models\MiniTournament;
use App\Models\Sport;
use App\Models\User;
use App\Services\RoundRobinSchedulerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MiniTournamentLeaderboardSortTest extends TestCase
{
    use RefreshDatabase;

    private function playSingleMatch(
        MiniTournament $mini,
        User $winner,
        User $loser,
        int $wScore,
        int $lScore,
        int $round = 1
    ): void {
        $team1 = MiniTeam::create([
            'mini_tournament_id' => $mini->id,
            'name' => $winner->full_name,
        ]);
        $team2 = MiniTeam::create([
            'mini_tournament_id' => $mini->id,
            'name' => $loser->full_name,
        ]);

        MiniTeamMember::create(['mini_team_id' => $team1->id, 'user_id' => $winner->id]);
        MiniTeamMember::create(['mini_team_id' => $team2->id, 'user_id' => $loser->id]);

        $match = MiniMatch::create([
            'mini_tournament_id' => $mini->id,
            'round_number' => $round,
            'team1_id' => $team1->id,
            'team2_id' => $team2->id,
            'team_win_id' => $team1->id,
            'status' => MiniMatch::STATUS_COMPLETED,
            'is_bye' => false,
        ]);

        MiniMatchResult::create([
            'mini_match_id' => $match->id,
            'team_id' => $team1->id,
            'set_number' => 1,
            'score' => $wScore,
            'won_set' => 1,
        ]);
        MiniMatchResult::create([
            'mini_match_id' => $match->id,
            'team_id' => $team2->id,
            'set_number' => 1,
            'score' => $lScore,
            'won_set' => 0,
        ]);
    }

    /**
     * BXH kèo đấu phải xếp theo thứ tự: số trận thắng (wins) -> tỷ lệ thắng (win_rate) -> hiệu số (avg_point_diff).
     */
    public function test_leaderboard_sorts_by_wins_then_win_rate_then_avg_point_diff(): void
    {
        $sport = Sport::firstOrCreate(['slug' => 'pickleball'], ['name' => 'Pickleball']);
        $creator = User::factory()->create(['full_name' => 'Creator']);

        $mini = MiniTournament::create([
            'name' => 'Kèo tối T4',
            'sport_id' => $sport->id,
            'created_by' => $creator->id,
            'status' => MiniTournament::STATUS_OPEN,
            'match_format' => MiniTournament::MATCH_FORMAT_STANDARD,
            'start_time' => now()->subHour(),
            'end_time' => now()->addHour(),
            'has_fee' => false,
        ]);

        $pA = User::factory()->create(['full_name' => 'Thang Tagz']);      // 2/3 (66.7%, +0.7)
        $pB = User::factory()->create(['full_name' => 'Tan Le']);          // 2/4 (50.0%, +1.5)
        $pC = User::factory()->create(['full_name' => 'Duy Nguyen']);      // 2/4 (50.0%, +1.0)
        $pD = User::factory()->create(['full_name' => 'Sparring Partner']); // đối thủ phụ

        foreach ([$pA, $pB, $pC, $pD] as $u) {
            MiniParticipant::create([
                'mini_tournament_id' => $mini->id,
                'user_id' => $u->id,
                'is_confirmed' => true,
                'is_guest' => false,
                'is_absent' => false,
            ]);
        }

        // pA: thắng 2, thua 1 (2/3 = 66.7%, total diff = +2 → avg = +0.7)
        $this->playSingleMatch($mini, $pA, $pD, 11, 9, 1);  // +2
        $this->playSingleMatch($mini, $pA, $pD, 11, 9, 2);  // +2
        $this->playSingleMatch($mini, $pD, $pA, 11, 9, 3);  // -2

        // pB: thắng 2, thua 2 (2/4 = 50.0%, total diff = +6 → avg = +1.5)
        $this->playSingleMatch($mini, $pB, $pD, 11, 6, 4);  // +5
        $this->playSingleMatch($mini, $pB, $pD, 11, 6, 5);  // +5
        $this->playSingleMatch($mini, $pD, $pB, 11, 9, 6);  // -2
        $this->playSingleMatch($mini, $pD, $pB, 11, 9, 7);  // -2

        // pC: thắng 2, thua 2 (2/4 = 50.0%, total diff = +4 → avg = +1.0)
        $this->playSingleMatch($mini, $pC, $pD, 11, 7, 8);  // +4
        $this->playSingleMatch($mini, $pC, $pD, 11, 7, 9);  // +4
        $this->playSingleMatch($mini, $pD, $pC, 11, 9, 10); // -2
        $this->playSingleMatch($mini, $pD, $pC, 11, 9, 11); // -2

        $result = (new RoundRobinSchedulerService())->calculateLeaderboard($mini->id);
        $rows = collect($result['leaderboard'])->filter(fn($r) => in_array($r['user_id'], [$pA->id, $pB->id, $pC->id], true))->values();

        // Cùng 2 trận thắng → pA (66.7%, +0.7) đứng TRÊN pB (50.0%, +1.5) và pC (50.0%, +1.0)
        // Cùng 2 trận thắng và cùng 50.0% → pB (+1.5) đứng TRÊN pC (+1.0)
        $this->assertSame(
            [$pA->id, $pB->id, $pC->id],
            $rows->pluck('user_id')->all()
        );
    }
}
