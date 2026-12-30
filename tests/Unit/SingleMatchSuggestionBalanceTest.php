<?php

namespace Tests\Unit;

use App\DTO\MatchSuggestionRequestDTO;
use App\DTO\MatchSuggestionSettingsDTO;
use App\DTO\PlayerContextDTO;
use App\Enums\PlayerTier;
use App\Services\SchedulerService;
use Tests\TestCase;

class SingleMatchSuggestionBalanceTest extends TestCase
{
    private function makePlayer(int $id, PlayerTier $tier, ?float $vnduprScore, int $played = 0): PlayerContextDTO
    {
        return new PlayerContextDTO(
            mini_participant_id: $id,
            user_id: $id,
            full_name: "Player {$id}",
            avatar_url: null,
            tier: $tier,
            is_manual_override: true,
            gender: 1,
            is_guest: false,
            played_count: $played,
            consecutive_count: 0,
            waiting_rounds: 0,
            last_played_round: null,
            vndupr_score: $vnduprScore,
            partner_ids: [],
            is_checked_in: true,
            is_playing: false,
            skip_next_round: false,
            is_absent: false,
            payment_status: null,
            is_backup: false,
        );
    }

    public function test_singles_prioritizes_smallest_skill_gap_when_balance_team_enabled(): void
    {
        $players = [
            $this->makePlayer(1, PlayerTier::Purple, 4.5),
            $this->makePlayer(2, PlayerTier::Red, 3.5),
            $this->makePlayer(3, PlayerTier::Yellow, 3.4),
            $this->makePlayer(4, PlayerTier::Green, 2.5),
        ];

        $request = new MatchSuggestionRequestDTO(
            mini_tournament_id: 1,
            participants: [],
            settings: new MatchSuggestionSettingsDTO(
                fair_play: true,
                balance_team: true,
                prefer_high_tier_match: true,
                prevent_three_consecutive: true,
                organizer_as_backup: false,
            ),
        );

        $response = (new SchedulerService)->generate(
            players: $players,
            request: $request,
            userDataMap: [],
            isSingle: true,
        );

        $pickedIds = [
            $response->match->team1->members[0]->user_id,
            $response->match->team2->members[0]->user_id,
        ];
        sort($pickedIds);

        // Player 2 (3.5) vs Player 3 (3.4) has skill_gap 0.1 — must beat Player 1 (4.5) vs Player 2 (3.5) (gap 1.0)
        $this->assertSame([2, 3], $pickedIds);
    }

    public function test_singles_skips_skill_gap_when_balance_team_disabled(): void
    {
        $players = [
            $this->makePlayer(1, PlayerTier::Purple, 4.5),
            $this->makePlayer(2, PlayerTier::Red, 3.5),
            $this->makePlayer(3, PlayerTier::Yellow, 3.4),
            $this->makePlayer(4, PlayerTier::Green, 2.5),
        ];

        $request = new MatchSuggestionRequestDTO(
            mini_tournament_id: 1,
            participants: [],
            settings: new MatchSuggestionSettingsDTO(
                fair_play: true,
                balance_team: false,
                prefer_high_tier_match: true,
                prevent_three_consecutive: true,
                organizer_as_backup: false,
            ),
        );

        $response = (new SchedulerService)->generate(
            players: $players,
            request: $request,
            userDataMap: [],
            isSingle: true,
        );

        $pickedIds = [
            $response->match->team1->members[0]->user_id,
            $response->match->team2->members[0]->user_id,
        ];
        sort($pickedIds);

        // With balance_team=false and prefer_high_tier_match=true, Purple (1) vs Red (2) wins
        $this->assertSame([1, 2], $pickedIds);
    }
}
