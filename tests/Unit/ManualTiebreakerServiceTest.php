<?php

namespace Tests\Unit;

use App\Models\Matches;
use App\Models\TournamentType;
use App\Services\TournamentType\ManualTiebreakerService;
use Tests\TestCase;

class ManualTiebreakerServiceTest extends TestCase
{
    private ManualTiebreakerService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new ManualTiebreakerService;
    }

    private function makeStanding(int $teamId, array $overrides = []): array
    {
        return array_merge([
            'team_id' => $teamId,
            'team_name' => "Team {$teamId}",
            'team_avatar' => '',
            'points' => 6,
            'win_rate' => 66.67,
            'sets_diff' => 1,
            'point_diff' => 4,
            'points_for' => 30,
        ], $overrides);
    }

    private function makeMatch(int $homeId, int $awayId, ?int $winnerId, ?int $homeScore = null, ?int $awayScore = null): object
    {
        $results = collect();
        if ($homeScore !== null && $awayScore !== null) {
            $results = collect([
                (object) ['team_id' => $homeId, 'score' => $homeScore],
                (object) ['team_id' => $awayId, 'score' => $awayScore],
            ]);
        }

        return (object) [
            'home_team_id' => $homeId,
            'away_team_id' => $awayId,
            'winner_id' => $winnerId,
            'status' => Matches::STATUS_COMPLETED,
            'results' => $results,
            'stages' => collect(),
        ];
    }

    public function test_two_teams_resolved_by_h2h_win_are_not_a_tied_cluster(): void
    {
        $standings = collect([
            $this->makeStanding(1, ['points' => 9, 'point_diff' => 10]),
            $this->makeStanding(2, ['points' => 6, 'point_diff' => 4]),
            $this->makeStanding(3, ['points' => 6, 'point_diff' => 4]),
            $this->makeStanding(4, ['points' => 0, 'point_diff' => -18]),
        ]);

        $matches = collect([
            $this->makeMatch(2, 3, 2, 11, 7),
        ]);

        $rules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
            TournamentType::RANKING_HEAD_TO_HEAD,
        ];

        $clusters = $this->service->findTiedClusters($standings, $rules, $matches);

        $this->assertCount(0, $clusters);
    }

    public function test_two_teams_split_legs_resolved_by_h2h_points_are_not_tied(): void
    {
        $standings = collect([
            $this->makeStanding(10),
            $this->makeStanding(20),
        ]);

        // 1-1 on legs, but team 10 scored more H2H points (20 vs 16)
        $matches = collect([
            $this->makeMatch(10, 20, 10, 11, 5),
            $this->makeMatch(20, 10, 20, 11, 9),
        ]);

        $rules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
            TournamentType::RANKING_HEAD_TO_HEAD,
        ];

        $clusters = $this->service->findTiedClusters($standings, $rules, $matches);

        $this->assertCount(0, $clusters);
    }

    public function test_two_teams_split_legs_with_equal_h2h_points_remain_tied(): void
    {
        $standings = collect([
            $this->makeStanding(10),
            $this->makeStanding(20),
        ]);

        $matches = collect([
            $this->makeMatch(10, 20, 10, 11, 9),
            $this->makeMatch(20, 10, 20, 11, 9),
        ]);

        $rules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
            TournamentType::RANKING_HEAD_TO_HEAD,
        ];

        $clusters = $this->service->findTiedClusters($standings, $rules, $matches);

        $this->assertCount(1, $clusters);
        $this->assertSame([10, 20], $clusters->first()['team_ids']);
    }

    public function test_three_team_h2h_cycle_remains_tied_cluster(): void
    {
        $standings = collect([
            $this->makeStanding(1),
            $this->makeStanding(2),
            $this->makeStanding(3),
        ]);

        // Cycle: 1 > 2, 2 > 3, 3 > 1
        $matches = collect([
            $this->makeMatch(1, 2, 1, 11, 9),
            $this->makeMatch(2, 3, 2, 11, 9),
            $this->makeMatch(3, 1, 3, 11, 9),
        ]);

        $rules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
            TournamentType::RANKING_HEAD_TO_HEAD,
        ];

        $clusters = $this->service->findTiedClusters($standings, $rules, $matches);

        $this->assertCount(1, $clusters);
        $this->assertSame([1, 2, 3], $clusters->first()['team_ids']);
    }

    public function test_four_teams_with_one_clear_h2h_winner_and_three_team_cycle_keeps_only_cycle(): void
    {
        $standings = collect([
            $this->makeStanding(1),
            $this->makeStanding(2),
            $this->makeStanding(3),
            $this->makeStanding(4),
        ]);

        // Team 1 beat 2, 3, 4; while 2 > 3 > 4 > 2
        $matches = collect([
            $this->makeMatch(1, 2, 1, 11, 8),
            $this->makeMatch(1, 3, 1, 11, 8),
            $this->makeMatch(1, 4, 1, 11, 8),
            $this->makeMatch(2, 3, 2, 11, 9),
            $this->makeMatch(3, 4, 3, 11, 9),
            $this->makeMatch(4, 2, 4, 11, 9),
        ]);

        $rules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
            TournamentType::RANKING_HEAD_TO_HEAD,
        ];

        $clusters = $this->service->findTiedClusters($standings, $rules, $matches);

        $this->assertCount(1, $clusters);
        $this->assertSame([2, 3, 4], $clusters->first()['team_ids']);
        $this->assertSame([1, 2, 3], $clusters->first()['indices']);
    }

    public function test_h2h_is_ignored_when_rule_not_enabled(): void
    {
        $standings = collect([
            $this->makeStanding(2),
            $this->makeStanding(3),
        ]);

        $matches = collect([
            $this->makeMatch(2, 3, 2, 11, 5),
        ]);

        $rules = [
            TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
            TournamentType::RANKING_POINTS_WON,
        ];

        $clusters = $this->service->findTiedClusters($standings, $rules, $matches);

        $this->assertCount(1, $clusters);
        $this->assertSame([2, 3], $clusters->first()['team_ids']);
    }
}
