<?php

namespace Tests\Feature;

use App\Enums\ClubMemberRole;
use App\Enums\ClubMembershipStatus;
use App\Enums\ClubMemberStatus;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\MiniMatch;
use App\Models\MiniParticipant;
use App\Models\MiniTeam;
use App\Models\MiniTournament;
use App\Models\Sport;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MiniTournamentDraftPrivateVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function createClubKèo(int $status, bool $isPrivate): array
    {
        $sport = Sport::first() ?? Sport::create([
            'name' => 'Pickleball',
            'slug' => 'pickleball',
        ]);

        $creator = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);
        $clubAdmin = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);
        $clubMember = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);
        $participant = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);
        $superAdmin = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => true]);
        $outsider = User::factory()->create(['role' => User::PLAYER, 'is_super_admin' => false]);

        $club = Club::create([
            'name' => 'CLB Test Visibility',
            'created_by' => $creator->id,
        ]);

        ClubMember::create([
            'club_id' => $club->id,
            'user_id' => $clubAdmin->id,
            'role' => ClubMemberRole::Admin,
            'membership_status' => ClubMembershipStatus::Joined,
            'status' => ClubMemberStatus::Active,
        ]);
        ClubMember::create([
            'club_id' => $club->id,
            'user_id' => $clubMember->id,
            'role' => ClubMemberRole::Member,
            'membership_status' => ClubMembershipStatus::Joined,
            'status' => ClubMemberStatus::Active,
        ]);

        $mini = MiniTournament::create([
            'sport_id' => $sport->id,
            'created_by' => $creator->id,
            'club_id' => $club->id,
            'name' => 'Kèo Test Visibility',
            'play_mode' => MiniTournament::PLAY_MODE_CASUAL,
            'format' => MiniTournament::FORMAT_DOUBLE,
            'match_format' => MiniTournament::MATCH_FORMAT_STANDARD,
            'is_private' => $isPrivate,
            'status' => $status,
            'start_time' => now()->addHour(),
            'end_time' => now()->addHours(2),
        ]);

        MiniParticipant::create([
            'mini_tournament_id' => $mini->id,
            'user_id' => $participant->id,
            'is_confirmed' => false,
            'is_invited' => true,
        ]);

        $team1 = MiniTeam::create(['mini_tournament_id' => $mini->id, 'name' => 'Team 1']);
        $team2 = MiniTeam::create(['mini_tournament_id' => $mini->id, 'name' => 'Team 2']);

        $match = MiniMatch::create([
            'mini_tournament_id' => $mini->id,
            'name' => 'Trận đấu số 1',
            'team1_id' => $team1->id,
            'team2_id' => $team2->id,
            'status' => MiniMatch::STATUS_COMPLETED,
            'team_win_id' => $team1->id,
        ]);

        return [$mini, $match, compact('creator', 'clubAdmin', 'clubMember', 'participant', 'superAdmin', 'outsider')];
    }

    public function test_draft_club_mini_tournament_visibility_matches_unified_rules(): void
    {
        [$mini, $match, $users] = $this->createClubKèo(MiniTournament::STATUS_DRAFT, false);

        // Được xem: creator, participant (được add), superAdmin, clubAdmin
        foreach (['creator', 'participant', 'superAdmin', 'clubAdmin'] as $role) {
            $u = $users[$role];

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-tournaments/{$mini->id}")
                ->assertStatus(200);

            $matchesRes = $this->actingAs($u, 'api')
                ->getJson("/api/mini-matches/index/{$mini->id}")
                ->assertStatus(200);
            $this->assertCount(1, $matchesRes->json('data.matches'), "{$role} phải xem được trận đấu của kèo draft.");

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-matches/{$match->id}")
                ->assertStatus(200);
        }

        // Bị chặn toàn bộ (403): thành viên CLB thường (không được add) & người ngoài
        foreach (['clubMember', 'outsider'] as $role) {
            $u = $users[$role];

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-tournaments/{$mini->id}")
                ->assertStatus(403);

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-matches/index/{$mini->id}")
                ->assertStatus(403);

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-matches/{$match->id}")
                ->assertStatus(403);
        }
    }

    public function test_private_open_club_mini_tournament_has_same_visibility_as_draft(): void
    {
        [$mini, $match, $users] = $this->createClubKèo(MiniTournament::STATUS_OPEN, true);

        foreach (['creator', 'participant', 'superAdmin', 'clubAdmin'] as $role) {
            $u = $users[$role];

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-tournaments/{$mini->id}")
                ->assertStatus(200);

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-matches/index/{$mini->id}")
                ->assertStatus(200)
                ->assertJsonCount(1, 'data.matches');
        }

        foreach (['clubMember', 'outsider'] as $role) {
            $u = $users[$role];

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-tournaments/{$mini->id}")
                ->assertStatus(403);

            $this->actingAs($u, 'api')
                ->getJson("/api/mini-matches/index/{$mini->id}")
                ->assertStatus(403);
        }
    }

    public function test_public_open_mini_tournament_remains_visible_to_outsider(): void
    {
        [$mini, $match, $users] = $this->createClubKèo(MiniTournament::STATUS_OPEN, false);

        $this->actingAs($users['outsider'], 'api')
            ->getJson("/api/mini-tournaments/{$mini->id}")
            ->assertStatus(200);

        $this->actingAs($users['outsider'], 'api')
            ->getJson("/api/mini-matches/index/{$mini->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.matches');
    }
}
