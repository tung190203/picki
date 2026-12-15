<?php

namespace Tests\Feature;

use App\Models\DispatchLog;
use App\Models\DispatchSession;
use App\Models\DispatchTvScreen;
use App\Models\Group;
use App\Models\Matches;
use App\Models\Sport;
use App\Models\Team;
use App\Models\Tournament;
use App\Models\TournamentStaff;
use App\Models\TournamentType;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DispatchFullFlowTest extends TestCase
{
    use DatabaseTransactions;

    private Sport $sport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sport = Sport::first() ?? Sport::create(['name' => 'Pickleball', 'slug' => 'pickleball']);
    }

    private function createUser(string $name): User
    {
        static $i = 1;

        return User::create([
            'full_name' => $name,
            'email' => 'dispatch_' . ($i++) . '_' . uniqid() . '@example.com',
            'password' => bcrypt('password'),
            'gender' => 1,
        ]);
    }

    private function createTeam(Tournament $t, string $name, array $users): Team
    {
        $team = Team::create(['tournament_id' => $t->id, 'name' => $name]);
        foreach ($users as $u) {
            DB::table('team_members')->insert([
                'team_id' => $team->id,
                'user_id' => $u->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $team;
    }

    public function test_full_dispatch_lifecycle_all_9_logs_tv_and_permissions(): void
    {
        $btc = $this->createUser('BTC Chính');
        $btc2 = $this->createUser('BTC Phụ');
        $ref1 = $this->createUser('TT Hà');
        $stranger = $this->createUser('Khách Lạ');

        $t = Tournament::create([
            'name' => 'Đôi Nam Test Điều Phối',
            'sport_id' => $this->sport->id,
            'start_date' => now(),
            'duration' => 1,
            'status' => Tournament::OPEN,
            'participant' => 'team',
            'player_per_team' => 2,
            'max_team' => 4,
            'created_by' => $btc->id,
        ]);

        TournamentStaff::create(['tournament_id' => $t->id, 'user_id' => $btc->id, 'role' => TournamentStaff::ROLE_ORGANIZER]);
        TournamentStaff::create(['tournament_id' => $t->id, 'user_id' => $btc2->id, 'role' => TournamentStaff::ROLE_ADMIN]);
        TournamentStaff::create(['tournament_id' => $t->id, 'user_id' => $ref1->id, 'role' => TournamentStaff::ROLE_REFEREE]);

        $type = TournamentType::createWithFormat($t->id, TournamentType::FORMAT_ROUND_ROBIN, [
            'match_rules' => [['sets_per_match' => 1, 'points_to_win_set' => 11, 'winning_rule' => 2]],
        ]);
        $group = Group::create(['tournament_type_id' => $type->id, 'name' => 'Bảng A']);

        $t1 = $this->createTeam($t, 'Tuấn / Long', [$this->createUser('Tuấn'), $this->createUser('Long')]);
        $t2 = $this->createTeam($t, 'Đức / Minh', [$this->createUser('Đức'), $this->createUser('Minh')]);
        $t3 = $this->createTeam($t, 'Hùng / Nam', [$this->createUser('Hùng'), $this->createUser('Nam')]);
        $t4 = $this->createTeam($t, 'Sơn / Bình', [$this->createUser('Sơn'), $this->createUser('Bình')]);

        foreach ([$t1, $t2, $t3, $t4] as $idx => $team) {
            DB::table('group_team')->insert(['group_id' => $group->id, 'team_id' => $team->id, 'order' => $idx + 1, 'created_at' => now(), 'updated_at' => now()]);
        }

        $m1 = Matches::create(['group_id' => $group->id, 'tournament_type_id' => $type->id, 'round' => 1, 'home_team_id' => $t1->id, 'away_team_id' => $t2->id, 'status' => Matches::STATUS_PENDING, 'live_status' => Matches::LIVE_STATUS_WAITING]);
        $m2 = Matches::create(['group_id' => $group->id, 'tournament_type_id' => $type->id, 'round' => 1, 'home_team_id' => $t3->id, 'away_team_id' => $t4->id, 'status' => Matches::STATUS_PENDING, 'live_status' => Matches::LIVE_STATUS_WAITING]);
        $m3 = Matches::create(['group_id' => $group->id, 'tournament_type_id' => $type->id, 'round' => 2, 'home_team_id' => $t1->id, 'away_team_id' => $t3->id, 'status' => Matches::STATUS_PENDING, 'live_status' => Matches::LIVE_STATUS_WAITING]);

        // 1. Người không phải BTC bị chặn tạo phiên
        $this->actingAs($stranger, 'api')
            ->postJson('/api/dispatch/sessions', ['tournament_ids' => [$t->id]])
            ->assertStatus(403);

        // 2. BTC tạo phiên -> tự có sẵn Màn 1 TV
        $sessionResp = $this->actingAs($btc, 'api')
            ->postJson('/api/dispatch/sessions', ['tournament_ids' => [$t->id]])
            ->assertCreated();
        $sessionId = $sessionResp->json('data.id');
        $screen1Id = $sessionResp->json('data.tv_screens.0.id');
        $screen1Slug = $sessionResp->json('data.tv_screens.0.slug');

        // Không cho xóa Màn 1
        $this->actingAs($btc, 'api')->deleteJson("/api/dispatch/tv-screens/{$screen1Id}")->assertStatus(422);

        // Thêm Màn 2 (standings_all) & Màn 3 (upcoming_schedule), thử thêm Màn 4 bị chặn
        $this->actingAs($btc, 'api')->postJson("/api/dispatch/sessions/{$sessionId}/tv-screens")->assertCreated()->assertJsonPath('data.display_mode', DispatchTvScreen::MODE_STANDINGS_ALL);
        $this->actingAs($btc, 'api')->postJson("/api/dispatch/sessions/{$sessionId}/tv-screens")->assertCreated()->assertJsonPath('data.display_mode', DispatchTvScreen::MODE_UPCOMING_SCHEDULE);
        $this->actingAs($btc, 'api')->postJson("/api/dispatch/sessions/{$sessionId}/tv-screens")->assertStatus(422);

        // 3. Mô phỏng & áp dụng kịch bản (2 sân, gán ref1 cho Sân 1)
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/simulate", ['court_count' => 2, 'match_duration_minutes' => 15])
            ->assertOk()
            ->assertJsonPath('data.recommended_scenario', DispatchSession::SCENARIO_GROUP_PER_COURT);

        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/apply", [
                'scenario' => DispatchSession::SCENARIO_GROUP_PER_COURT,
                'court_count' => 2,
                'match_duration_minutes' => 15,
                'court_configs' => [
                    ['court_no' => 1, 'name' => 'Sân 1', 'referee_user_id' => $ref1->id],
                    ['court_no' => 2, 'name' => 'Sân 2', 'referee_user_id' => null],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.session.is_started', true);

        // 4. Phát loa & Gọi trận lên Sân 1
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/courts/1/announce")
            ->assertOk()
            ->assertJsonPath('data.repeat_count', 2);

        $callResp = $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/courts/1/call-next")
            ->assertOk();
        $activeMatchId = $callResp->json('data.match_id');

        // 5. Đưa trận lên trước & Chuyển sân
        $boardBefore = $this->actingAs($btc, 'api')->getJson("/api/dispatch/sessions/{$sessionId}/board")->assertOk()->json('data');
        $otherMatchId = collect([$m1->id, $m2->id, $m3->id])->first(fn ($id) => $id !== $activeMatchId);
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$otherMatchId}/transfer-court", ['dest_court_no' => 1])
            ->assertOk();

        // Chuyển thêm trận còn lại vào Sân 1 rồi đưa lên trước để test đủ event moved_up
        $thirdMatchId = collect([$m1->id, $m2->id, $m3->id])->first(fn ($id) => $id !== $activeMatchId && $id !== $otherMatchId);
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$thirdMatchId}/transfer-court", ['dest_court_no' => 2])
            ->assertOk();
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$thirdMatchId}/transfer-court", ['dest_court_no' => 1])
            ->assertOk();
        // Lúc này Sân 1 có [$thirdMatchId, $otherMatchId] -> đưa $otherMatchId lên trước
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$otherMatchId}/move-up")
            ->assertOk();

        // 6. Trọng tài cập nhật điểm, tạm dừng (khóa điểm), đánh tiếp, gửi kết quả (giải phóng sân), sửa lại, rồi gửi lại
        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/score", ['score_a' => 7, 'score_b' => 5])
            ->assertOk();

        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/pause")
            ->assertOk();

        // Khi tạm dừng -> khóa nút cộng điểm (409 MATCH_PAUSED)
        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/score", ['score_a' => 8, 'score_b' => 5])
            ->assertStatus(409);

        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/resume")
            ->assertOk();

        // Gửi tỉ số sai (10-8) -> bị chặn 422
        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/submit", ['score_a' => 10, 'score_b' => 8])
            ->assertStatus(422);

        // Gửi tỉ số hợp lệ (11-6) -> Chờ chốt + Sân trống ngay
        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/submit", [
                'score_a' => 11,
                'score_b' => 6,
                'note' => 'Trận đánh rất tốt',
            ])
            ->assertOk()
            ->assertJsonPath('data.court_released', true);

        // Trọng tài bấm Sửa lại khi BTC chưa chốt và sân còn trống -> thành công!
        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/reopen")
            ->assertOk();

        // Gửi lại 11-7
        $this->actingAs($ref1, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/submit", [
                'score_a' => 11,
                'score_b' => 7,
            ])
            ->assertOk();

        // 7. Hai BTC chốt cùng 1 trận: BTC 1 thành công, BTC 2 nhận 409 ALREADY_CONFIRMED
        $this->actingAs($btc, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.status', Matches::STATUS_COMPLETED);

        $this->actingAs($btc2, 'api')
            ->postJson("/api/dispatch/sessions/{$sessionId}/matches/{$activeMatchId}/confirm")
            ->assertStatus(409);

        // 8. Public TV xem được KHÔNG cần đăng nhập & hiện kết quả đã chốt trên ticker
        $this->getJson("/api/public/tv/{$screen1Slug}")
            ->assertOk()
            ->assertJsonPath('data.screen.slug', $screen1Slug)
            ->assertJsonCount(1, 'data.confirmed_ticker');

        // 9. Nhật ký có đủ tất cả 9 loại sự kiện ở Mục 9!
        $loggedTypes = DispatchLog::where('dispatch_session_id', $sessionId)->pluck('event_type')->unique()->all();
        foreach (DispatchLog::ALL_EVENTS as $expectedEvent) {
            $this->assertContains($expectedEvent, $loggedTypes, "Missing dispatch log event: {$expectedEvent}");
        }
    }
}
