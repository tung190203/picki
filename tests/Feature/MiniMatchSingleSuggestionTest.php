<?php

namespace Tests\Feature;

use App\Models\MiniParticipant;
use App\Models\MiniTournament;
use App\Models\Sport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MiniMatchSingleSuggestionTest extends TestCase
{
    use DatabaseTransactions;

    public function test_single_mini_tournament_generates_and_rotates_1v1_suggestions(): void
    {
        $sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $host = User::factory()->create(['full_name' => 'Host Single', 'gender' => 1]);
        $u1 = User::factory()->create(['full_name' => 'Player 1', 'gender' => 1]);
        $u2 = User::factory()->create(['full_name' => 'Player 2', 'gender' => 1]);
        $u3 = User::factory()->create(['full_name' => 'Player 3', 'gender' => 1]);

        $mt = MiniTournament::create([
            'name' => 'Test Keo Single',
            'sport_id' => $sport->id,
            'created_by' => $host->id,
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_SINGLE,
            'start_time' => now(),
            'end_time' => now()->addHours(2),
            'duration' => 120,
            'max_players' => 8,
            'is_session_started' => true,
            'status' => MiniTournament::STATUS_OPEN,
        ]);

        $p1 = MiniParticipant::create(['mini_tournament_id' => $mt->id, 'user_id' => $u1->id, 'is_confirmed' => true]);
        $p2 = MiniParticipant::create(['mini_tournament_id' => $mt->id, 'user_id' => $u2->id, 'is_confirmed' => true]);
        $p3 = MiniParticipant::create(['mini_tournament_id' => $mt->id, 'user_id' => $u3->id, 'is_confirmed' => true]);

        $participantsPayload = [
            ['mini_participant_id' => $p1->id, 'tier' => 'green'],
            ['mini_participant_id' => $p2->id, 'tier' => 'green'],
            ['mini_participant_id' => $p3->id, 'tier' => 'green'],
        ];

        // 1. Generate với chỉ 3 người chơi -> thành công và trả đúng 1 vs 1
        $http1 = $this->actingAs($host, 'api')
            ->postJson("/api/match-suggestions/mini-tournaments/{$mt->id}/generate", [
                'participants' => $participantsPayload,
                'settings' => ['fair_play' => true, 'balance_team' => true],
            ]);
        $this->assertSame(200, $http1->status(), $http1->getContent());
        $res1 = $http1->json('data');

        $this->assertCount(1, $res1['match']['team1']['members']);
        $this->assertCount(1, $res1['match']['team2']['members']);
        $this->assertCount(1, $res1['waiting_players']);
        $this->assertContains('single_1v1', $res1['rules_applied']);

        $sig1 = [
            $res1['match']['team1']['members'][0]['mini_participant_id'],
            $res1['match']['team2']['members'][0]['mini_participant_id'],
        ];
        sort($sig1);

        // 2. Regenerate -> xoay sang cặp 1v1 khác
        $res2 = $this->actingAs($host, 'api')
            ->postJson("/api/match-suggestions/mini-tournaments/{$mt->id}/regenerate", [
                'participants' => $participantsPayload,
                'settings' => ['fair_play' => true, 'balance_team' => true],
                'previous_suggestion' => $res1,
            ])
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $res2['match']['team1']['members']);
        $this->assertCount(1, $res2['match']['team2']['members']);

        $sig2 = [
            $res2['match']['team1']['members'][0]['mini_participant_id'],
            $res2['match']['team2']['members'][0]['mini_participant_id'],
        ];
        sort($sig2);
        $this->assertNotEquals($sig1, $sig2);
    }

    public function test_double_mini_tournament_still_generates_2v2_suggestions(): void
    {
        $sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
        $host = User::factory()->create(['full_name' => 'Host Double', 'gender' => 1]);
        $users = User::factory()->count(4)->create(['gender' => 1]);

        $mt = MiniTournament::create([
            'name' => 'Test Keo Double',
            'sport_id' => $sport->id,
            'created_by' => $host->id,
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'start_time' => now(),
            'end_time' => now()->addHours(2),
            'duration' => 120,
            'max_players' => 8,
            'is_session_started' => true,
            'status' => MiniTournament::STATUS_OPEN,
        ]);

        $payload = [];
        foreach ($users as $u) {
            $mp = MiniParticipant::create(['mini_tournament_id' => $mt->id, 'user_id' => $u->id, 'is_confirmed' => true]);
            $payload[] = ['mini_participant_id' => $mp->id, 'tier' => 'green'];
        }

        $res = $this->actingAs($host, 'api')
            ->postJson("/api/match-suggestions/mini-tournaments/{$mt->id}/generate", [
                'participants' => $payload,
                'settings' => ['fair_play' => true, 'balance_team' => true],
            ])
            ->assertOk()
            ->json('data');

        $this->assertCount(2, $res['match']['team1']['members']);
        $this->assertCount(2, $res['match']['team2']['members']);
    }
}
