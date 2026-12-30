<?php

namespace Tests\Feature;

use App\Models\Club\Club;
use App\Models\Club\ClubGuest;
use App\Models\Matches;
use App\Models\MiniTournament;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\UserAchievement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CleanupTestAiEventsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_does_not_delete_anything_and_force_rolls_back_all_side_effects(): void
    {
        $sportId = DB::table('sports')->insertGetId([
            'name' => 'Pickleball',
            'slug' => 'pickleball',
            'icon' => 'pickleball.png',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $realUser = User::factory()->create(['full_name' => 'User That', 'is_guest' => false]);
        $guestUser = User::factory()->create(['full_name' => 'Guest Test AI', 'is_guest' => true]);

        $club = Club::create([
            'name' => 'CLB Ha Noi',
            'created_by' => $realUser->id,
        ]);

        // Initial real user sport + VNDUPR = 3.500 -> sau giải test tăng lên 3.650 (+0.150)
        $existingUserSport = DB::table('user_sport')
            ->where('user_id', $realUser->id)
            ->where('sport_id', $sportId)
            ->first();
        if ($existingUserSport) {
            $userSportId = $existingUserSport->id;
            DB::table('user_sport')->where('id', $userSportId)->update(['total_matches' => 2]);
        } else {
            $userSportId = DB::table('user_sport')->insertGetId([
                'user_id' => $realUser->id,
                'sport_id' => $sportId,
                'total_matches' => 2, // 1 real + 1 test
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        DB::table('user_sport_scores')->updateOrInsert(
            ['user_sport_id' => $userSportId, 'score_type' => 'vndupr_score'],
            ['score_value' => 3.700, 'created_at' => now(), 'updated_at' => now()]
        );

        // 1. Giải THẬT (không được đụng vào!)
        $realTournament = Tournament::create([
            'name' => 'Giai Pickleball Mua Xuan',
            'sport_id' => $sportId,
            'club_id' => $club->id,
            'created_by' => $realUser->id,
            'status' => Tournament::CLOSED,
            'start_date' => now()->subDays(2),
            'duration' => 120,
            'max_team' => 4,
            'player_per_team' => 1,
        ]);
        $realType = TournamentType::create([
            'tournament_id' => $realTournament->id,
            'format' => TournamentType::FORMAT_ELIMINATION,
            'match_rules' => [],
            'format_specific_config' => [],
        ]);
        $realTeam1 = Team::create(['name' => 'Real Team 1', 'tournament_id' => $realTournament->id]);
        $realTeam2 = Team::create(['name' => 'Real Team 2', 'tournament_id' => $realTournament->id]);
        DB::table('team_members')->insert([
            ['team_id' => $realTeam1->id, 'user_id' => $realUser->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $realMatch = Matches::create([
            'tournament_type_id' => $realType->id,
            'home_team_id' => $realTeam1->id,
            'away_team_id' => $realTeam2->id,
            'round' => 1,
            'status' => Matches::STATUS_COMPLETED,
            'is_bye' => false,
            'winner_id' => $realTeam1->id,
        ]);
        $realCup = UserAchievement::create([
            'user_id' => $realUser->id,
            'club_id' => $club->id,
            'event_type' => UserAchievement::TYPE_TOURNAMENT,
            'event_id' => $realTournament->id,
            'event_name' => $realTournament->name,
            'event_date' => now()->subDays(2),
            'rank' => 1,
            'medal' => 'gold',
            'is_cup' => true,
            'is_star' => false,
            'points' => 10,
        ]);

        // 2. Giải TEST AI (phải xoá sạch + rollback)
        $testTournament = Tournament::create([
            'name' => '[TEST AI] Trang man trong tai - se xoa',
            'sport_id' => $sportId,
            'club_id' => $club->id,
            'created_by' => $realUser->id,
            'status' => Tournament::CLOSED,
            'start_date' => now()->subDay(),
            'duration' => 120,
            'max_team' => 4,
            'player_per_team' => 1,
        ]);
        $testType = TournamentType::create([
            'tournament_id' => $testTournament->id,
            'format' => TournamentType::FORMAT_ELIMINATION,
            'match_rules' => [],
            'format_specific_config' => [],
        ]);
        $testTeam1 = Team::create(['name' => 'Test Team 1', 'tournament_id' => $testTournament->id]);
        $testTeam2 = Team::create(['name' => 'Test Team 2', 'tournament_id' => $testTournament->id]);
        DB::table('participants')->insert([
            ['tournament_id' => $testTournament->id, 'user_id' => $realUser->id, 'is_confirmed' => true, 'created_at' => now(), 'updated_at' => now()],
            ['tournament_id' => $testTournament->id, 'user_id' => $guestUser->id, 'is_confirmed' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('team_members')->insert([
            ['team_id' => $testTeam1->id, 'user_id' => $realUser->id, 'created_at' => now(), 'updated_at' => now()],
            ['team_id' => $testTeam2->id, 'user_id' => $guestUser->id, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $testMatch = Matches::create([
            'tournament_type_id' => $testType->id,
            'home_team_id' => $testTeam1->id,
            'away_team_id' => $testTeam2->id,
            'round' => 1,
            'status' => Matches::STATUS_COMPLETED,
            'is_bye' => false,
            'winner_id' => $testTeam1->id,
        ]);
        DB::table('vndupr_history')->insert([
            'user_id' => $realUser->id,
            'match_id' => $testMatch->id,
            'score_before' => 3.500,
            'score_after' => 3.650,
            'created_at' => now()->subHours(2),
            'updated_at' => now()->subHours(2),
        ]);
        // Trận THẬT đánh SAU trận test: 3.650 -> 3.700 (+0.050) -> sau rollback phải nối lại thành 3.500 -> 3.550
        $subsequentRealHistoryId = DB::table('vndupr_history')->insertGetId([
            'user_id' => $realUser->id,
            'match_id' => $realMatch->id,
            'score_before' => 3.650,
            'score_after' => 3.700,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);
        $testCup = UserAchievement::create([
            'user_id' => $realUser->id,
            'club_id' => $club->id,
            'event_type' => UserAchievement::TYPE_TOURNAMENT,
            'event_id' => $testTournament->id,
            'event_name' => $testTournament->name,
            'event_date' => now()->subDay(),
            'rank' => 1,
            'medal' => 'gold',
            'is_cup' => true,
            'is_star' => false,
            'points' => 10,
        ]);

        // 3. Kèo TEST AI
        $testMini = MiniTournament::create([
            'name' => '[TEST AI] A Dang ky 2 TK - se xoa',
            'sport_id' => $sportId,
            'club_id' => $club->id,
            'created_by' => $realUser->id,
            'status' => MiniTournament::STATUS_CLOSED,
            'start_time' => now()->subDay(),
            'duration' => 120,
            'max_players' => 8,
        ]);
        DB::table('mini_participants')->insert([
            ['mini_tournament_id' => $testMini->id, 'user_id' => $realUser->id, 'is_confirmed' => true, 'created_at' => now(), 'updated_at' => now()],
            ['mini_tournament_id' => $testMini->id, 'user_id' => $guestUser->id, 'is_confirmed' => true, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $testStar = UserAchievement::create([
            'user_id' => $realUser->id,
            'club_id' => $club->id,
            'event_type' => UserAchievement::TYPE_MINI_TOURNAMENT,
            'event_id' => $testMini->id,
            'event_name' => $testMini->name,
            'event_date' => now()->subDay(),
            'rank' => 1,
            'medal' => 'gold',
            'is_cup' => false,
            'is_star' => true,
            'points' => 5,
        ]);

        ClubGuest::create([
            'club_id' => $club->id,
            'user_id' => $guestUser->id,
            'play_count' => 2,
            'is_invited' => false,
        ]);

        // --- A. Chạy mặc định (DRY-RUN) -> KHÔNG xoá gì ---
        $this->artisan('cleanup:test-ai-events')->assertSuccessful();

        $this->assertDatabaseHas('tournaments', ['id' => $testTournament->id]);
        $this->assertDatabaseHas('mini_tournaments', ['id' => $testMini->id]);
        $this->assertDatabaseHas('user_achievements', ['id' => $testCup->id]);
        $this->assertDatabaseHas('user_achievements', ['id' => $testStar->id]);

        // --- B. Chạy với --force --delete-guest-users -> rollback sạch ---
        $this->artisan('cleanup:test-ai-events', [
            '--force' => true,
            '--delete-guest-users' => true,
        ])->assertSuccessful();

        // Giải & kèo test đã bị xoá sạch
        $this->assertDatabaseMissing('tournaments', ['id' => $testTournament->id]);
        $this->assertDatabaseMissing('mini_tournaments', ['id' => $testMini->id]);
        $this->assertDatabaseMissing('user_achievements', ['id' => $testCup->id]);
        $this->assertDatabaseMissing('user_achievements', ['id' => $testStar->id]);
        $this->assertDatabaseMissing('vndupr_history', ['match_id' => $testMatch->id]);
        $this->assertDatabaseMissing('club_guests', ['club_id' => $club->id, 'user_id' => $guestUser->id]);
        $this->assertDatabaseMissing('users', ['id' => $guestUser->id]);

        // Giải thật, user thật & cup thật còn nguyên vẹn
        $this->assertDatabaseHas('tournaments', ['id' => $realTournament->id]);
        $this->assertDatabaseHas('user_achievements', ['id' => $realCup->id]);
        $this->assertDatabaseHas('users', ['id' => $realUser->id]);

        // Điểm VNDUPR user thật hoàn về đúng 3.550 (3.500 gốc + 0.050 trận thật) & total_matches về đúng 1
        $revertedScore = (float) DB::table('user_sport_scores')
            ->where('user_sport_id', $userSportId)
            ->where('score_type', 'vndupr_score')
            ->value('score_value');
        $this->assertEqualsWithDelta(3.550, $revertedScore, 0.001);

        // Dòng vndupr_history của trận thật đánh SAU trận test cũng phải nối lại thành 3.500 -> 3.550
        $rechainedRow = DB::table('vndupr_history')->where('id', $subsequentRealHistoryId)->first();
        $this->assertNotNull($rechainedRow);
        $this->assertEqualsWithDelta(3.500, (float) $rechainedRow->score_before, 0.001);
        $this->assertEqualsWithDelta(3.550, (float) $rechainedRow->score_after, 0.001);

        $recomputedMatches = (int) DB::table('user_sport')
            ->where('id', $userSportId)
            ->value('total_matches');
        $this->assertSame(1, $recomputedMatches);
    }
}
