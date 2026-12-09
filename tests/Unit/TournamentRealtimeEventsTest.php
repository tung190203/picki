<?php

namespace Tests\Unit;

use App\Events\TournamentScheduleUpdated;
use App\Events\TournamentStandingsUpdated;
use App\Models\Matches;
use App\Models\MatchResult;
use App\Models\Team;
use App\Services\TournamentRealtimeService;
use App\Services\TournamentType\BracketService;
use App\Services\TournamentType\TournamentRankService;
use Illuminate\Broadcasting\Channel;
use Illuminate\Support\Collection;
use Mockery;
use Tests\TestCase;

class TournamentRealtimeEventsTest extends TestCase
{
    public function test_standings_updated_event_channel_name_and_payload(): void
    {
        $event = new TournamentStandingsUpdated(
            tournamentId: 42,
            tournamentTypeId: 7,
            format: 1,
            isCompleted: true,
            reason: 'match_confirmed',
            triggerMatchId: 99,
            groupRankings: [
                [
                    'group_id' => 1,
                    'group_name' => 'Bảng A',
                    'rankings' => [
                        [
                            'team_id' => 10,
                            'rank' => 1,
                            'rank_label' => null,
                            'played' => 3,
                            'wins' => 3,
                            'losses' => 0,
                            'points' => 6,
                            'point_diff' => 18,
                        ],
                    ],
                ],
            ],
            overallRankings: [
                [
                    'team_id' => 10,
                    'overall_rank' => 1,
                    'rank' => 1,
                    'rank_label' => '1',
                    'played' => 5,
                    'wins' => 5,
                    'losses' => 0,
                    'points' => 10,
                    'point_diff' => 25,
                    '_is_champion' => true,
                ],
            ],
            truncated: false,
            version: 1700000000000,
        );

        $channels = $event->broadcastOn();
        $this->assertCount(1, $channels);
        $this->assertInstanceOf(Channel::class, $channels[0]);
        $this->assertSame('tournament.42', $channels[0]->name);
        $this->assertSame('tournament.standings_updated', $event->broadcastAs());

        $payload = $event->broadcastWith();
        $this->assertSame(42, $payload['tournament_id']);
        $this->assertSame(7, $payload['tournament_type_id']);
        $this->assertSame(1, $payload['format']);
        $this->assertTrue($payload['is_completed']);
        $this->assertSame('match_confirmed', $payload['reason']);
        $this->assertSame(99, $payload['trigger_match_id']);
        $this->assertFalse($payload['truncated']);
        $this->assertSame(6, $payload['group_rankings'][0]['rankings'][0]['points']);
        $this->assertSame(18, $payload['group_rankings'][0]['rankings'][0]['point_diff']);
        $this->assertSame(1, $payload['overall_rankings'][0]['overall_rank']);
        $this->assertSame(1700000000000, $payload['version']);
    }

    public function test_schedule_updated_event_includes_action_is_confirmed_and_is_final(): void
    {
        $event = new TournamentScheduleUpdated(
            tournamentId: 55,
            tournamentTypeId: 12,
            reason: 'match_confirmed',
            scope: 'match',
            matchId: 301,
            match: ['match_id' => 301, 'status' => 'completed', 'is_final' => true],
            action: 'confirmed',
            isConfirmed: true,
            isFinal: true,
            isTournamentCompleted: true,
            triggerMatchId: 301,
            version: 1700000001234,
        );

        $channels = $event->broadcastOn();
        $this->assertCount(1, $channels);
        $this->assertInstanceOf(Channel::class, $channels[0]);
        $this->assertSame('tournament.55', $channels[0]->name);
        $this->assertSame('tournament.schedule_updated', $event->broadcastAs());

        $payload = $event->broadcastWith();
        $this->assertSame(55, $payload['tournament_id']);
        $this->assertSame(12, $payload['tournament_type_id']);
        $this->assertSame('confirmed', $payload['action']);
        $this->assertSame('match_confirmed', $payload['reason']);
        $this->assertSame('match', $payload['scope']);
        $this->assertTrue($payload['is_confirmed']);
        $this->assertTrue($payload['is_final']);
        $this->assertTrue($payload['is_tournament_completed']);
        $this->assertSame(301, $payload['match_id']);
        $this->assertSame(301, $payload['trigger_match_id']);
        $this->assertSame(['match_id' => 301, 'status' => 'completed', 'is_final' => true], $payload['match']);
        $this->assertSame(1700000001234, $payload['version']);
    }

    public function test_build_bracket_match_payload_and_compact_standings(): void
    {
        $rankService = Mockery::mock(TournamentRankService::class);
        $bracketService = new BracketService();
        $service = new TournamentRealtimeService($rankService, $bracketService);

        $compactGroups = $service->compactGroupRankings([
            [
                'group_id' => 3,
                'group_name' => 'Bảng C',
                'rankings' => [
                    [
                        'team_id' => 21,
                        'team_name' => 'Team Alpha',
                        'team_avatar' => 'https://cdn.example.com/very-long-avatar.png',
                        'members' => [['id' => 1, 'name' => 'Player 1']],
                        'rank' => 1,
                        'played' => 2,
                        'wins' => 2,
                        'losses' => 0,
                        'points' => 4,
                        'point_diff' => 11,
                    ],
                ],
            ],
        ]);

        $this->assertSame(3, $compactGroups[0]['group_id']);
        $row = $compactGroups[0]['rankings'][0];
        $this->assertSame(21, $row['team_id']);
        $this->assertSame(4, $row['points']);
        $this->assertSame(11, $row['point_diff']);
        $this->assertArrayNotHasKey('team_avatar', $row);
        $this->assertArrayNotHasKey('members', $row);

        $homeTeam = new Team();
        $homeTeam->id = 21;
        $homeTeam->name = 'Team Alpha';
        $homeTeam->setRelation('members', new Collection());
        $homeTeam->setRelation('guestMembers', new Collection());

        $awayTeam = new Team();
        $awayTeam->id = 22;
        $awayTeam->name = 'Team Beta';
        $awayTeam->setRelation('members', new Collection());
        $awayTeam->setRelation('guestMembers', new Collection());

        $match = new Matches();
        $match->id = 500;
        $match->group_id = 3;
        $match->round = 1;
        $match->leg = 1;
        $match->status = 'completed';
        $match->live_status = 'finished';
        $match->winner_id = 21;
        $match->home_team_id = 21;
        $match->away_team_id = 22;
        $match->home_team_confirm = true;
        $match->away_team_confirm = true;
        $match->current_set = 1;
        $match->court = 2;
        $match->match_version = 9;
        $match->setRelation('homeTeam', $homeTeam);
        $match->setRelation('awayTeam', $awayTeam);
        $match->setRelation('referee', null);
        $match->setRelation('legReferee', null);
        $match->setRelation('tournamentCourt', null);

        $r1 = new MatchResult(['set_number' => 1, 'team_id' => 21, 'score' => 11]);
        $r2 = new MatchResult(['set_number' => 1, 'team_id' => 22, 'score' => 7]);
        $match->setRelation('results', new Collection([$r1, $r2]));

        $bracketMatch = $service->buildBracketMatchPayload($match, true);
        $this->assertSame(500, $bracketMatch['match_id']);
        $this->assertTrue($bracketMatch['is_final']);
        $this->assertSame('completed', $bracketMatch['status']);
        $this->assertSame(21, $bracketMatch['winner_team_id']);
        $this->assertSame('Team Alpha', $bracketMatch['home_team']['name']);
        $this->assertSame('Team Beta', $bracketMatch['away_team']['name']);
        $this->assertSame(['home' => 3, 'away' => 0], $bracketMatch['aggregate_score']);
        $this->assertCount(1, $bracketMatch['legs']);
        $this->assertTrue($bracketMatch['legs'][0]['is_completed']);
        $this->assertSame(11, $bracketMatch['legs'][0]['sets']['set_1'][0]['score']);
    }
}
