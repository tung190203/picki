<?php

namespace App\Http\Controllers;

use App\Events\MatchScorePublicUpdated;
use App\Events\SuperAdmin\TournamentMatchUpdated;
use App\Events\TournamentAdvanced;
use App\Events\TournamentScoreUpdated;
use App\Helpers\ResponseHelper;
use App\Http\Resources\MatchDetailResource;
use App\Http\Resources\MatchesResource;
use App\Jobs\SendPushJob;
use App\Models\Group;
use App\Models\Matches;
use App\Models\MatchResult;
use App\Models\MatchStage;
use App\Models\PoolAdvancementRule;
use App\Models\Team;
use App\Models\TeamRanking;
use App\Models\TournamentCourt;
use App\Models\TournamentStaff;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\VnduprHistory;
use App\Services\BadgeService;
use App\Services\LeaderboardQualifierService;
use App\Services\MatchStageService;
use App\Services\TournamentRealtimeService;
use App\Services\TournamentService;
use App\Services\TournamentType\GroupStandingRanker;
use App\Services\TournamentType\TournamentRankService;
use App\Services\VnduprRatingEngine;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class MatchesController extends Controller
{
    public function index(Request $request, $tournamenttypeId)
    {
        $validated = $request->validate([
            'per_page' => 'sometimes|integer|min:1|max:200',
        ]);
        $matches = Matches::withFullRelations()
            ->where('tournament_type_id', $tournamenttypeId)
            ->paginate($validated['per_page'] ?? Matches::PER_PAGE);

        Matches::preloadIsFinal($matches->getCollection());

        $data = [
            'matches' => MatchesResource::collection($matches),
        ];

        $meta = [
            'current_page' => $matches->currentPage(),
            'last_page' => $matches->lastPage(),
            'per_page' => $matches->perPage(),
            'total' => $matches->total(),
        ];

        return ResponseHelper::success($data, 'Lấy danh sách trận đấu thành công', 200, $meta);
    }

    public function detail(Request $request, $matchId)
    {
        $match = Matches::withFullRelations()->find($matchId);
        if (!$match) {
            return ResponseHelper::error('Match not found', 404);
        }
        return ResponseHelper::success(new MatchDetailResource($match));
    }
    public function update(Request $request, $matchId)
    {
        $validated = $request->validate([
            'court' => 'nullable|integer',
            'court_id' => 'nullable|integer|exists:tournament_courts,id',
            'referee_id' => 'nullable|integer|exists:users,id',
            'results' => 'nullable|array',
            'results.*.id' => 'sometimes|exists:match_results,id',
            'results.*.set_number' => 'required|integer|min:1',
            'results.*.team_id' => 'required|integer|exists:teams,id',
            'results.*.score' => 'required|integer|min:0',
        ]);

        // 🔍 Lấy match + luật thi đấu
        $match = Matches::with('results', 'tournamentType')->find($matchId);
        if (!$match) {
            return ResponseHelper::error('Không tìm thấy trận đấu.', 404);
        }
        $tournament = $match->tournamentType->tournament->load('staff');
        $userId = Auth::id();
        $canScore = $tournament->hasScoringPermission($userId);
        $isAdminOrBtc = $tournament->hasOrganizerOrStaff($userId)
            || (int) $tournament->created_by === (int) $userId
            || User::isAppAdmin($userId);

        if (!$canScore && !$isAdminOrBtc) {
            return ResponseHelper::error('Bạn không có quyền thực hiện hành động này', 400);
        }

        $hasResults = array_key_exists('results', $validated) && !empty($validated['results']);

        // Trận đã chốt kết quả (cả 2 đội confirm) => không được sửa điểm.
        // Nếu chỉ 1 đội đã confirm, BTC vẫn sửa được và cờ confirm sẽ bị reset
        // bên dưới (đội đã confirm phải xác nhận lại) — nếu chặn ở đây thì đoạn
        // reset cờ confirm phía dưới là dead code.
        if ($hasResults && ($match->status === Matches::STATUS_COMPLETED
            || ($match->home_team_confirm == 1 && $match->away_team_confirm == 1))) {
            return ResponseHelper::error('Kết quả trận đấu đã được xác nhận không thể thay đổi điểm số', 400);
        }

        // Gán sân & trọng tài: dành riêng cho Admin / BTC giải
        $courtRefError = $this->applyCourtAndRefereeUpdate($match, $tournament, $validated, $userId, $isAdminOrBtc);
        if ($courtRefError) {
            return $courtRefError;
        }

        if ($hasResults) {
            // Validate cơ bản: mỗi set phải có đủ 2 đội
            $sets = collect($validated['results'])->groupBy('set_number');
            $keepIds = [];
            $maxSetNumber = 0;

            foreach ($sets as $setNumber => $setResults) {
                // chỉ xử lý khi có đủ 2 đội trong set
                if ($setResults->count() !== 2) {
                    return ResponseHelper::error("Set $setNumber thiếu kết quả của một đội. Vui lòng cung cấp điểm số cho cả hai đội.", 400);
                }

                $homeEntry = $setResults->firstWhere('team_id', $match->home_team_id);
                $awayEntry = $setResults->firstWhere('team_id', $match->away_team_id);
                if (!$homeEntry || !$awayEntry) {
                    return ResponseHelper::error("Set $setNumber: kết quả không khớp với 2 đội của trận đấu.", 400);
                }

                $A = (int)$homeEntry['score'];
                $B = (int)$awayEntry['score'];

                // Kiểm tra điểm số không âm
                if ($A < 0 || $B < 0) {
                    return ResponseHelper::error("Điểm số không hợp lệ trong set $setNumber.", 400);
                }

                $maxSetNumber = max($maxSetNumber, (int) $setNumber);

                // Lưu kết quả (won_match tạm thời = false, sẽ tính lại khi confirm)
                // Ghi CẢ `score` (legacy) và `team_score`/`opponent_score` (màn chiếu livescore)
                // — trước đây chỉ ghi `score` nên màn picker đọc `team_score` luôn thấy 0-0.
                foreach ([$homeEntry, $awayEntry] as $entry) {
                    $isHome = (int) $entry['team_id'] === (int) $match->home_team_id;
                    $result = $match->results()->updateOrCreate(
                        [
                            'match_id' => $match->id,
                            'team_id' => $entry['team_id'],
                            'set_number' => $entry['set_number'],
                        ],
                        [
                            'score' => $entry['score'],
                            'team_score' => $entry['score'],
                            'opponent_score' => $isHome ? $B : $A,
                            'won_match' => false, // Sẽ được tính lại khi confirm
                        ]
                    );
                    $keepIds[] = $result->id;
                }
            }

            // 🧹 Xoá kết quả thừa
            $match->results()->whereNotIn('id', $keepIds)->delete();
            $match->update([
                'home_team_confirm' => 0,
                'away_team_confirm' => 0,
            ]);

            // Đồng bộ trạng thái live để màn chiếu / picker thấy đúng:
            // - current_set = set cuối BTC vừa nhập
            // - started_at: BTC nhập điểm => trận đã bắt đầu (nếu chưa có)
            // - match_version tăng để FE bỏ qua event realtime đến lệch thứ tự
            $liveUpdate = [];
            if ($maxSetNumber > 0) {
                $liveUpdate['current_set'] = $maxSetNumber;
            }
            if (!$match->started_at) {
                $liveUpdate['started_at'] = now();
            }
            if ($match->live_status === 'waiting') {
                $liveUpdate['live_status'] = 'playing';
            }
            $liveUpdate['match_version'] = DB::raw('match_version + 1');
            $match->update($liveUpdate);
        }

        $match->load(['results', 'homeTeam', 'awayTeam', 'referee', 'legReferee', 'tournamentCourt', 'tournamentType.tournament']);
        TournamentMatchUpdated::dispatch($match);

        if ($hasResults) {
            // Realtime cho màn picker + màn chiếu: BTC nhập điểm cũng phải đẩy snapshot
            // lên kênh `tournament.{id}` — trước đây chỉ có màn trọng tài mới bắn.
            $this->broadcastTournamentScore($match->fresh());
            Broadcast::event(new MatchScorePublicUpdated($match->fresh(['results'])));
        }

        TournamentRealtimeService::matchUpdated($match);

        return ResponseHelper::success(new MatchDetailResource($match));
    }

    private function calculateMatchWinner($match, $setsPerMatch)
    {
        $teamIds = $match->results->pluck('team_id')->unique()->values()->all();

        // Nếu không đủ 2 đội (dữ liệu bất thường) thì không quyết định
        if (count($teamIds) < 2) {
            return;
        }

        // Khởi tạo wins = 0 cho mỗi team
        $setWins = array_fill_keys($teamIds, 0);

        // Đếm số set thắng (won_match = true)
        foreach ($match->results as $r) {
            if ($r->won_match) {
                if (!isset($setWins[$r->team_id]))
                    $setWins[$r->team_id] = 0;
                $setWins[$r->team_id]++;
            }
        }

        // Nếu không có set nào được đánh dấu là won_match thì không quyết (dữ liệu chưa đủ)
        if (array_sum($setWins) === 0) {
            return;
        }

        // Tìm đội thắng nhiều set nhất; hòa → phá bằng tổng điểm ghi được
        $maxWins = max($setWins);
        $tiedTeams = array_keys(array_filter($setWins, fn($w) => $w === $maxWins));

        if (count($tiedTeams) === 1) {
            $winnerTeamId = $tiedTeams[0];
        } else {
            // phá hòa bằng tổng điểm ghi được qua tất cả set
            $totals = array_fill_keys($teamIds, 0);
            foreach ($match->results as $r) {
                $tid = $r->team_id;
                if (isset($totals[$tid])) {
                    $totals[$tid] += (int) $r->score;
                }
            }
            $tieTotals = array_intersect_key($totals, array_flip($tiedTeams));
            $maxPts = max($tieTotals);
            $byPts = array_keys(array_filter($tieTotals, fn($p) => $p === $maxPts));
            $winnerTeamId = count($byPts) === 1 ? $byPts[0] : null;
        }

        // Cập nhật match
        $match->update([
            'winner_id' => $winnerTeamId
        ]);

        // Chỉ tiến vào vòng sau nếu là 1 leg (logic cũ)
        $numLegs = $match->tournamentType->num_legs ?? 1;

        if (
            $numLegs == 1 &&
            $winnerTeamId &&
            in_array($match->tournamentType->format, [
                TournamentType::FORMAT_MIXED,
                TournamentType::FORMAT_ELIMINATION,
            ])
        ) {
            $this->advanceWinnerToNextRound($match, $winnerTeamId);
        }
        // Cập nhật lại bảng xếp hạng
        $this->recalculateRankings($match->tournament_type_id);
    }

    /**
     * Trigger cập nhật BXH + đẩy đội vào vòng kế tiếp (vòng bảng → knockout, bán kết → chung kết / tranh hạng 3)
     * sau khi một trận đấu hoàn thành (dùng cho Rally Scoring / MatchStageService).
     */
    public function handleCompletedMatchAdvancement(Matches $match): void
    {
        $match->loadMissing('tournamentType');
        $tournamentType = $match->tournamentType;
        if (!$tournamentType) {
            return;
        }

        $numLegs = max(1, (int) ($tournamentType->num_legs ?? 1));
        $winnerTeamId = $match->winner_id ? (int) $match->winner_id : null;

        if (
            $numLegs === 1 &&
            $winnerTeamId &&
            in_array((int) $tournamentType->format, [
                TournamentType::FORMAT_MIXED,
                TournamentType::FORMAT_ELIMINATION,
            ], true)
        ) {
            $this->advanceWinnerToNextRound($match, $winnerTeamId);
        }

        $this->recalculateRankings($match->tournament_type_id);
    }

    private function advanceWinnerToNextRound($match, $winnerTeamId)
    {
        $tournamentType = $match->tournamentType;
        if ((int) $match->round === 1 && $tournamentType->format === TournamentType::FORMAT_MIXED) {
            $this->checkAndAdvanceFromPool($match);
            return;
        }

        if ($match->next_match_id) {
            $nextMatch = Matches::find($match->next_match_id);
            if ($nextMatch) {
                if ($match->next_position === 'home') {
                    $nextMatch->update([
                        'home_team_id' => $winnerTeamId,
                        'status' => $nextMatch->is_bye ? Matches::STATUS_COMPLETED : Matches::STATUS_PENDING,
                        'winner_id' => $nextMatch->is_bye ? $winnerTeamId : $nextMatch->winner_id,
                    ]);
                } elseif ($match->next_position === 'away') {
                    $nextMatch->update([
                        'away_team_id' => $winnerTeamId,
                        'status' => $nextMatch->is_bye ? Matches::STATUS_COMPLETED : Matches::STATUS_PENDING,
                        'winner_id' => $nextMatch->is_bye ? $winnerTeamId : $nextMatch->winner_id,
                    ]);
                }

                // ✅ Nếu trận tiếp theo bỗng trở thành "đã xong" (bye), tiếp tục gửi nó lên vòng sau
                if ($nextMatch->status === Matches::STATUS_COMPLETED && $nextMatch->winner_id) {
                    $this->advanceWinnerToNextRound($nextMatch, $nextMatch->winner_id);
                }

                // ✅ Kiểm tra Best Loser nếu round hiện tại đã kết thúc
                $this->checkAndAssignBestLosersForElimination($match);
            }
        }

        // 🥉 Xử lý đội THUA vào trận tranh hạng 3 (nếu có)
        if ($match->loser_next_match_id) {
            // Xác định đội thua
            $loserTeamId = null;
            if ($match->home_team_id == $winnerTeamId) {
                $loserTeamId = $match->away_team_id;
            } elseif ($match->away_team_id == $winnerTeamId) {
                $loserTeamId = $match->home_team_id;
            }

            if ($loserTeamId) {
                $loserNextMatch = Matches::find($match->loser_next_match_id);
                if ($loserNextMatch) {
                    if ($match->loser_next_position === 'home') {
                        $loserNextMatch->update([
                            'home_team_id' => $loserTeamId,
                            'status' => Matches::STATUS_PENDING,
                        ]);
                    } elseif ($match->loser_next_position === 'away') {
                        $loserNextMatch->update([
                            'away_team_id' => $loserTeamId,
                            'status' => Matches::STATUS_PENDING,
                        ]);
                    }
                }
            }
        }
    }

    private function checkAndAdvanceFromPool($completedMatch)
    {
        $groupId = $completedMatch->group_id;
        if (!$groupId) return;

        $tournamentTypeId = $completedMatch->tournament_type_id;

        // 1. Kiểm tra xem tất cả các trận trong bảng đã xong chưa
        $allGroupMatches = Matches::where('group_id', $groupId)
            ->where('round', 1)
            ->get();

        $allCompleted = $allGroupMatches->every(fn($m) => $m->status === Matches::STATUS_COMPLETED);
        if (!$allCompleted) return;

        // 2. QUAN TRỌNG: Phải cập nhật lại Rank chuẩn theo Rule trước khi chọn đội đi tiếp
        $this->recalculateRankings($tournamentTypeId);

        // 3. Lấy bảng xếp hạng của các đội TRONG GROUP NÀY từ bảng TeamRanking
        // Chúng ta dựa vào việc team đó có thi đấu trong matches của Group này
        $teamIdsInGroup = $allGroupMatches->pluck('home_team_id')
            ->merge($allGroupMatches->pluck('away_team_id'))
            ->unique()
            ->filter();

        // ✅ FIX: Dùng GroupStandingRanker (có HEAD_TO_HEAD + ranking rules đã config)
        // thay cho TournamentService::calculateGroupStandings (thiếu H2H → chọn sai
        // Nhì/Ba khi nhiều đội đồng hạng trên points/point_diff/win_rate).
        $tournamentType = TournamentType::find($tournamentTypeId);
        $groupModel = Group::find($groupId);
        $standingByRank = [];
        if ($tournamentType && $groupModel) {
            $rankingRules = $this->extractRankingRulesForGroup($tournamentType);
            $standingByRank = GroupStandingRanker::standingsByRankMap($groupModel, $rankingRules);
        }

        // 4. Lấy luật tiến cử (Advancement Rules)
        $rules = PoolAdvancementRule::where('group_id', $groupId)
            ->orderBy('rank') // rank ở đây là vị trí trong bảng (1, 2...)
            ->get();

        if ($rules->isEmpty()) return;

        // ✅ Batch load all next matches at once
        $nextMatchIds = $rules->pluck('next_match_id')->filter()->unique();
        $nextMatches = Matches::whereIn('id', $nextMatchIds)->get()->keyBy('id');

        // ✅ Group rules by next_match_id to combine updates
        $rulesByMatch = $rules->groupBy('next_match_id');

        foreach ($rulesByMatch as $matchId => $rulesForMatch) {
            $nextMatch = $nextMatches->get($matchId);
            if (!$nextMatch) continue;

            $updateData = ['status' => Matches::STATUS_PENDING];

            // Apply all position assignments from rules targeting this match
            foreach ($rulesForMatch as $rule) {
                $teamId = $standingByRank[(int) $rule->rank]['team_id'] ?? null;

                if ($rule->next_position === 'home') {
                    $updateData['home_team_id'] = $teamId;
                } else {
                    $updateData['away_team_id'] = $teamId;
                }
            }

            $nextMatch->update($updateData);
        }

        $this->checkAllPoolsCompleted($tournamentTypeId);
    }

    /**
     * Trích xuất ranking rules từ format_specific_config (đã chuẩn hóa + fallback HEAD_TO_HEAD).
     * Dùng cho checkAndAdvanceFromPool để chọn đội Nhất/Nhì/Ba theo đúng rule đã config.
     */
    private function extractRankingRulesForGroup(TournamentType $tournamentType): array
    {
        $config = $tournamentType->format_specific_config ?? [];
        if (is_array($config) && isset($config[0])) {
            $config = $config[0];
        }

        $rules = collect($config['ranking'] ?? [1, 4, 5])
            ->map(fn($id) => (int) $id)
            ->toArray();

        // ✅ Fallback: Tự động thêm POINTS_WON (4) + HEAD_TO_HEAD (5) nếu thiếu
        // (giống TournamentTypeController::getRank và CrossGroupComparisonService).
        if (!in_array(TournamentType::RANKING_POINTS_WON, $rules, true)) {
            $rules[] = TournamentType::RANKING_POINTS_WON;
        }
        if (!in_array(TournamentType::RANKING_HEAD_TO_HEAD, $rules, true)) {
            $rules[] = TournamentType::RANKING_HEAD_TO_HEAD;
        }

        return $rules;
    }
    private function checkAllPoolsCompleted($tournamentTypeId)
    {
        $allPoolMatches = Matches::where('tournament_type_id', $tournamentTypeId)
            ->where('round', 1)
            ->get();

        if ($allPoolMatches->isEmpty()) {
            return;
        }

        $allCompleted = $allPoolMatches->every(fn($m) => $m->status === 'completed');

        if (!$allCompleted) {
            return;
        }

        // Tất cả pool đã hoàn thành
        $tournamentType = TournamentType::find($tournamentTypeId);
        if (!$tournamentType) {
            return;
        }

        // ✅ Fill Nhất/Nhì/Ba từ group vào các slot knockout (round 2) cho REAL rules
        // (Nhì tốt nhất / cross-group được resolve riêng ở bước dưới.)
        // QUAN TRỌNG: Phải áp dụng manual tiebreaker (nếu BTC đã bốc thăm) trước khi fill.
        $typeController = app(TournamentTypeController::class);
        $typeController->applyPoolAdvancement($tournamentType);

        $config = $tournamentType->format_specific_config ?? [];
        $mainConfig = is_array($config) && isset($config[0]) ? $config[0] : [];
        $advancedToNext = filter_var($mainConfig['advanced_to_next_round'] ?? false, FILTER_VALIDATE_BOOLEAN);

        // Lấy tất cả trận knockout round 2 (vòng đấu đầu tiên sau pool)
        $knockoutMatches = Matches::where('tournament_type_id', $tournamentTypeId)
            ->where('round', 2)
            ->where('status', 'pending')
            ->get();

        if ($knockoutMatches->isEmpty()) {
            return;
        }

        // ===== RESOLVE ĐỘI VÀO BẢNG ẢO TỪ CROSS-GROUP COMPARISON =====
        // ✅ FIX: Resolve virtual rules (Nhì tốt nhất) TRƯỚC khi check bye.
        // Lý do: khi không có bye, code cũ return luôn → virtual rules không bao giờ được fill.
        // Cần resolve TRƯỚC vì:
        //  - Sau resolve, $knockoutMatches sẽ thay đổi (slot trống → có team_id)
        //  - $byeMatches phụ thuộc vào slot trống → cần tính lại sau resolve.
        // ✅ $typeController đã được khai báo ở trên (khi fill Nhất/Nhì/Ba vào round 2).
        $resolvedEntries = $typeController->resolveVirtualPoolAdvancementRules($tournamentType);
        foreach ($resolvedEntries as $entry) {
            Matches::where('id', $entry['next_match_id'])
                ->update([
                    $entry['next_position'] . '_team_id' => $entry['team_id'],
                    'status' => 'pending',
                ]);
        }
        // Reload để lấy team_id vừa fill
        if (!empty($resolvedEntries)) {
            $knockoutMatches = Matches::where('tournament_type_id', $tournamentTypeId)
                ->where('round', 2)
                ->where('status', 'pending')
                ->get();
            if ($knockoutMatches->isEmpty()) {
                return;
            }
        }

        // Tìm các trận có đội lẻ (is_bye = true hoặc có 1 team null)
        $byeMatches = $knockoutMatches->filter(function ($match) {
            return $match->is_bye || $match->home_team_id === null || $match->away_team_id === null;
        });

        if ($byeMatches->isEmpty()) {
            // Không có đội lẻ, tất cả đã sẵn sàng
            return;
        }

        if (!$advancedToNext) {
            // Nếu advanced_to_next_round = false, giữ nguyên bye
            // Các đội bye sẽ tự động đi tiếp
            return;
        }

        // advanced_to_next_round = true: Tìm best loser để đấu với đội lẻ
        $this->assignBestLosersToByeMatches($tournamentTypeId, $byeMatches);
    }

    private function assignBestLosersToByeMatches($tournamentTypeId, $byeMatches)
    {
        // 1. Lấy thông tin TournamentType và cấu hình ranking
        $tournamentType = TournamentType::find($tournamentTypeId);
        if (!$tournamentType) return;

        // Lấy config từ format_specific_config (Hỗ trợ cả dạng mảng bọc ngoài hoặc object trực tiếp)
        $config = $tournamentType->format_specific_config;
        if (is_array($config) && isset($config[0])) {
            $config = $config[0];
        }

        // ✅ FIX: Ép kiểu về INTEGER ngay từ đầu
        $rankingRules = collect($config['ranking'] ?? [1, 3])
            ->map(fn($id) => (int)$id)
            ->toArray();

        // ✅ Fallback: Tự động thêm HEAD_TO_HEAD nếu user không chọn
        if (!in_array(TournamentType::RANKING_HEAD_TO_HEAD, $rankingRules)) {
            $rankingRules[] = TournamentType::RANKING_HEAD_TO_HEAD;
        }

        // 1. Lấy tất cả các groups
        $groups = DB::table('groups')
            ->join('matches', 'groups.id', '=', 'matches.group_id')
            ->where('matches.tournament_type_id', $tournamentTypeId)
            ->where('matches.round', 1)
            ->select('groups.id', 'groups.name')
            ->distinct()
            ->get();

        if ($groups->isEmpty()) return;

        // 3. Tính standings cho tất cả các group để tìm ứng viên
        $allGroupStandings = collect();
        foreach ($groups as $group) {
            $groupMatches = Matches::where('group_id', $group->id)
                ->where('round', 1)
                ->where('status', 'completed')
                ->with(['homeTeam.members', 'awayTeam.members', 'results'])
                ->get();

            if ($groupMatches->isEmpty()) continue;

            $standings = TournamentService::calculateGroupStandings($groupMatches);

            // Lấy danh sách rank đi tiếp
            $advancementRules = PoolAdvancementRule::where('group_id', $group->id)
                ->pluck('rank')
                ->toArray();

            foreach ($standings as $index => $standing) {
                $rank = $index + 1;

                // CHỈ LẤY ĐỘI KHÔNG ĐI TIẾP
                if (in_array($rank, $advancementRules)) {
                    continue;
                }

                // CHUẨN HÓA DỮ LIỆU
                $allGroupStandings->push([
                    'team_id' => $standing['team']['id'],
                    'group_name' => $group->name,
                    'rank_in_group' => $rank,

                    // Điểm BXH
                    'points' => $standing['points'] ?? 0,

                    // Tỷ lệ thắng
                    'win_rate' => isset($standing['wins'], $standing['played']) && $standing['played'] > 0
                        ? round(($standing['wins'] / $standing['played']) * 100, 2)
                        : 0,

                    // Hiệu số set
                    'set_diff' => ($standing['sets_won'] ?? 0) - ($standing['sets_lost'] ?? 0),

                    // Hiệu số điểm
                    'point_diff' => ($standing['points_for'] ?? $standing['points_won'] ?? 0)
                                  - ($standing['points_against'] ?? $standing['points_lost'] ?? 0),
                ]);
            }
        }

        if ($allGroupStandings->isEmpty()) {
            return;
        }

        // 3. SẮP XẾP BEST LOSERS
        $bestLosers = $allGroupStandings->sort(function ($a, $b) use ($rankingRules) {
            foreach ($rankingRules as $ruleId) {
                $field = null;

                switch ($ruleId) { // ✅ Đã là INT rồi
                    case TournamentType::RANKING_WIN_DRAW_LOSE_POINTS: // 1
                        $field = 'points';
                        break;
                    case TournamentType::RANKING_WIN_RATE: // 2
                        $field = 'win_rate';
                        break;
                    case TournamentType::RANKING_SETS_WON: // 3
                        $field = 'set_diff';
                        break;
                    case TournamentType::RANKING_POINTS_WON: // 4
                        $field = 'point_diff';
                        break;
                        // Rule 5 (Head-to-head) bỏ qua khi so sánh giữa các bảng khác nhau
                        // Rule 6 (Random) xử lý sau cùng nếu cần
                }

                if ($field && isset($a[$field], $b[$field])) {
                    if ($a[$field] != $b[$field]) {
                        return $b[$field] <=> $a[$field];
                    }
                }
            }

            // ✅ CRITICAL FALLBACK: Luôn dùng point_diff nếu chưa được dùng
            if (!in_array(TournamentType::RANKING_POINTS_WON, $rankingRules)) {
                if ($a['point_diff'] != $b['point_diff']) {
                    return $b['point_diff'] <=> $a['point_diff'];
                }
            }

            // Sau đó mới dùng set_diff (nếu chưa dùng)
            if (!in_array(TournamentType::RANKING_SETS_WON, $rankingRules)) {
                if ($a['set_diff'] != $b['set_diff']) {
                    return $b['set_diff'] <=> $a['set_diff'];
                }
            }

            return $a['team_id'] <=> $b['team_id'];
        })->values();

        // 4. GÁN BEST LOSERS VÀO BYE MATCHES
        $numLegs = $tournamentType->num_legs ?? 1;
        $leg1ByeMatches = $byeMatches->where('leg', 1);

        $loserIndex = 0;

        foreach ($leg1ByeMatches as $leg1Match) {
            if ($loserIndex >= $bestLosers->count()) {
                break;
            }

            $bestLoser = $bestLosers[$loserIndex];

            // ✅ FIX: Xác định vị trí cần điền ở Leg 1
            $positionToFill = null;
            $existingTeamId = null;

            if ($leg1Match->home_team_id && !$leg1Match->away_team_id) {
                $positionToFill = 'away';
                $existingTeamId = $leg1Match->home_team_id;
            } elseif (!$leg1Match->home_team_id && $leg1Match->away_team_id) {
                $positionToFill = 'home';
                $existingTeamId = $leg1Match->away_team_id;
            } else {
                continue;
            }

            // CẬP NHẬT LEG 1
            $leg1Match->update([
                $positionToFill . '_team_id' => $bestLoser['team_id'],
                'is_bye' => false,
                'status' => Matches::STATUS_PENDING
            ]);
            $leg1Match->refresh();

            // ✅ TÌM VÀ CẬP NHẬT CÁC LEG KHÁC (theo round + teams)
            $allOtherLegs = Matches::where('tournament_type_id', $tournamentTypeId)
                ->where('round', $leg1Match->round)
                ->where('id', '!=', $leg1Match->id) // Loại chính nó
                ->where(function($query) use ($leg1Match) {
                    // Tìm matches có CẢ HAI teams giống với leg1Match (có thể đảo vị trí)
                    $query->where(function($q) use ($leg1Match) {
                        $q->where('home_team_id', $leg1Match->home_team_id)
                          ->where('away_team_id', $leg1Match->away_team_id);
                    })->orWhere(function($q) use ($leg1Match) {
                        $q->where('home_team_id', $leg1Match->away_team_id)
                          ->where('away_team_id', $leg1Match->home_team_id);
                    });
                })
                ->orderBy('leg')
                ->get();

            // ✅ CẬP NHẬT CÁC LEG KHÁC
            foreach ($allOtherLegs as $leg) {
                if ($leg->leg % 2 === 0) {
                    // Leg chẵn: Đảo
                    $leg->update([
                        'home_team_id' => $leg1Match->away_team_id,
                        'away_team_id' => $leg1Match->home_team_id,
                        'is_bye' => false,
                        'status' => Matches::STATUS_PENDING
                    ]);
                } else {
                    // Leg lẻ: Giữ nguyên
                    $leg->update([
                        'home_team_id' => $leg1Match->home_team_id,
                        'away_team_id' => $leg1Match->away_team_id,
                        'is_bye' => false,
                        'status' => Matches::STATUS_PENDING
                    ]);
                }
            }

            $loserIndex++;
        }
    }
    public function recalculateRankings($tournamentTypeId)
    {
        $tournamentType = TournamentType::find($tournamentTypeId);
        if (!$tournamentType) return;

        // Ép kiểu mảng ranking rules về Integer ngay từ đầu để tránh lỗi switch-case
        $config = $tournamentType->format_specific_config ?? [];
        if (is_array($config) && isset($config[0])) {
            $config = $config[0];
        }
        $rankingRules = collect($config['ranking'] ?? [1, 2])
            ->map(fn($id) => (int)$id)
            ->toArray();

        // ✅ Fallback: Tự động thêm HEAD_TO_HEAD nếu user không chọn
        if (!in_array(TournamentType::RANKING_HEAD_TO_HEAD, $rankingRules)) {
            $rankingRules[] = TournamentType::RANKING_HEAD_TO_HEAD;
        }

        $tournament_id = $tournamentType->tournament_id;

        // 1️⃣ Lấy danh sách teams
        $teams = Team::where('tournament_id', $tournament_id)->select('id')->distinct()->get();
        if ($teams->isEmpty()) return;

        // 2️⃣ Khởi tạo mảng thống kê
        $stats = [];
        foreach ($teams as $team) {
            $stats[$team->id] = [
                'team_id'    => $team->id,
                'played'     => 0,
                'wins'       => 0,
                'losses'     => 0,
                'points'     => 0,
                'sets_won'   => 0,
                'sets_lost'  => 0,
                'points_won' => 0,
                'points_lost' => 0,
                'set_diff'   => 0,
                'point_diff' => 0,
                'win_rate'   => 0,
            ];
        }

        // 3️⃣ Lấy dữ liệu trận đấu đã hoàn thành (không tính trận tranh hạng 3)
        $matches = Matches::where('tournament_type_id', $tournamentTypeId)
            ->where('status', 'completed')
            ->where('is_third_place', '!=', true)
            ->with('results')
            ->get();

        foreach ($matches as $match) {
            $home = $match->home_team_id;
            $away = $match->away_team_id;
            $winner = $match->winner_id;
            $loser = ($winner == $home) ? $away : (($winner == $away) ? $home : null);

            foreach ([$home, $away] as $tid) {
                if ($tid && isset($stats[$tid])) {
                    $stats[$tid]['played']++;
                }
            }

            if ($winner && $loser && isset($stats[$winner]) && isset($stats[$loser])) {
                $stats[$winner]['wins']++;
                $stats[$winner]['points'] += 3;
                $stats[$loser]['losses']++;
            } elseif (!$winner && $home && $away && isset($stats[$home]) && isset($stats[$away])) {
                // Trận hòa: mỗi đội được 1 điểm
                $stats[$home]['points'] += 1;
                $stats[$away]['points'] += 1;
            }
            // Trận bye (is_bye=true): không cộng điểm, vẫn tính vào played ở trên

            foreach ($match->results as $r) {
                if (isset($stats[$r->team_id])) {
                    $stats[$r->team_id]['points_won'] += $r->score;
                    if ($r->won_match) {
                        $stats[$r->team_id]['sets_won']++;
                    } else {
                        $stats[$r->team_id]['sets_lost']++;
                    }
                }
            }

            // Tính points_lost để tính point_diff
            if ($home && $away && isset($stats[$home]) && isset($stats[$away])) {
                $homeScore = $match->results->where('team_id', $home)->sum('score');
                $awayScore = $match->results->where('team_id', $away)->sum('score');
                $stats[$home]['points_lost'] += $awayScore;
                $stats[$away]['points_lost'] += $homeScore;
            }
        }

        // 4️⃣ Tính toán các chỉ số phụ
        foreach ($stats as &$s) {
            $s['set_diff'] = $s['sets_won'] - $s['sets_lost'];
            $s['point_diff'] = $s['points_won'] - $s['points_lost'];
            $s['win_rate'] = $s['played'] > 0 ? round($s['wins'] / $s['played'] * 100, 2) : 0;
        }
        unset($s);

        // 4b️⃣ Tính round cao nhất mà team thắng (dùng làm tie-breaker)
        $highestWinRound = [];
        foreach ($matches as $match) {
            if ($match->winner_id) {
                $round = $match->round ?? 0;
                if (!isset($highestWinRound[$match->winner_id]) || $round > $highestWinRound[$match->winner_id]) {
                    $highestWinRound[$match->winner_id] = $round;
                }
            }
        }
        foreach ($stats as &$s) {
            $s['highest_win_round'] = $highestWinRound[$s['team_id']] ?? 0;
        }
        unset($s);

        // 4c️⃣ Xác định trận đấu quyết định cuối cùng giữa 2 đội (dùng khi head-to-head hòa)
        // Lọc các trận head-to-head và sắp xếp theo round giảm dần
        $h2hDecidingMatch = [];
        foreach ($matches as $match) {
            $home = $match->home_team_id;
            $away = $match->away_team_id;
            $round = $match->round ?? 0;
            foreach ([$home, $away] as $teamA) {
                $other = ($teamA == $home) ? $away : $home;
                $key = $teamA < $other ? "{$teamA}-{$other}" : "{$other}-{$teamA}";
                if (!isset($h2hDecidingMatch[$key]) || $round > $h2hDecidingMatch[$key]['round']) {
                    $h2hDecidingMatch[$key] = [
                        'round' => $round,
                        'winner_id' => $match->winner_id,
                    ];
                }
            }
        }

        // 5️⃣ Sắp xếp linh hoạt theo Ranking Rules
        $sorted = collect($stats)->sort(function ($a, $b) use ($rankingRules, $matches, $h2hDecidingMatch) {
            // Đội đã đánh luôn đứng trên đội chưa đánh
            if ($a['played'] == 0 && $b['played'] > 0) return 1;
            if ($b['played'] == 0 && $a['played'] > 0) return -1;

            foreach ($rankingRules as $ruleId) {
                switch ($ruleId) {
                    case TournamentType::RANKING_WIN_DRAW_LOSE_POINTS: // Rule 1
                        if ($a['points'] !== $b['points']) return $b['points'] <=> $a['points'];
                        break;
                    case TournamentType::RANKING_WIN_RATE: // Rule 2
                        if ($a['win_rate'] !== $b['win_rate']) return $b['win_rate'] <=> $a['win_rate'];
                        break;
                    case TournamentType::RANKING_SETS_WON: // Rule 3
                        if ($a['set_diff'] !== $b['set_diff']) return $b['set_diff'] <=> $a['set_diff'];
                        break;
                    case TournamentType::RANKING_POINTS_WON: // Rule 4
                        if ($a['point_diff'] !== $b['point_diff']) return $b['point_diff'] <=> $a['point_diff'];
                        break;
                    case TournamentType::RANKING_HEAD_TO_HEAD: // Rule 5
                        $h2h = $this->getHeadToHeadResult($a['team_id'], $b['team_id'], $matches);
                        if ($h2h !== 0) return $h2h;
                        // Head-to-head hòa: xem trận quyết định cuối cùng (round cao nhất)
                        $key = $a['team_id'] < $b['team_id'] ? "{$a['team_id']}-{$b['team_id']}" : "{$b['team_id']}-{$a['team_id']}";
                        if (isset($h2hDecidingMatch[$key])) {
                            $decidingWinner = $h2hDecidingMatch[$key]['winner_id'];
                            if ($decidingWinner == $a['team_id']) return -1;
                            if ($decidingWinner == $b['team_id']) return 1;
                        }
                        break;
                    case TournamentType::RANKING_RANDOM_DRAW: // Rule 6
                        return $a['team_id'] <=> $b['team_id'];
                }
            }

            // Tie-breaker đặc biệt cho knockout: round cao nhất thắng được
            if ($a['highest_win_round'] !== $b['highest_win_round']) {
                return $b['highest_win_round'] <=> $a['highest_win_round'];
            }

            // Cầu chì cuối cùng: Nếu tất cả các luật cài đặt đều bằng nhau,
            // mặc định lấy Hiệu số điểm (Point Diff) để phân định, sau đó mới đến ID.
            if ($a['point_diff'] !== $b['point_diff']) return $b['point_diff'] <=> $a['point_diff'];
            return $a['team_id'] <=> $b['team_id'];
        })->values();

        // 6️⃣ Clear cũ & cập nhật mới
        TeamRanking::where('tournament_type_id', $tournamentTypeId)->delete();

        if (!empty($sorted)) {
            $records = [];
            $rank = 1;
            foreach ($sorted as $s) {
                $records[] = [
                    'tournament_type_id' => $tournamentTypeId,
                    'team_id' => $s['team_id'],
                    'rank' => $rank++,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
            TeamRanking::insert($records);
        }

        // ✅ Xoá cache rank của tournament (UserTournamentResource dùng cho stats)
        TournamentRankService::forgetTournament((int) $tournament_id);
    }

    /**
     * So sánh đối đầu giữa 2 đội
     * Return: -1 nếu team A thắng, 1 nếu team B thắng, 0 nếu hòa hoặc chưa gặp
     */
    private function getHeadToHeadResult($teamA, $teamB, $matches)
    {
        $h2hMatches = $matches->filter(function ($match) use ($teamA, $teamB) {
            return ($match->home_team_id == $teamA && $match->away_team_id == $teamB) ||
                ($match->home_team_id == $teamB && $match->away_team_id == $teamA);
        });

        if ($h2hMatches->isEmpty())
            return 0;

        $teamAWins = 0;
        $teamBWins = 0;

        foreach ($h2hMatches as $match) {
            if ($match->winner_id == $teamA)
                $teamAWins++;
            elseif ($match->winner_id == $teamB)
                $teamBWins++;
        }

        if ($teamAWins > $teamBWins)
            return -1;
        elseif ($teamBWins > $teamAWins)
            return 1;

        return 0;
    }

    public function swapTeams(Request $request, $matchId)
    {
        $match = Matches::find($matchId);
        if (!$match) {
            return ResponseHelper::error('Match not found', 404);
        }

        $validated = $request->validate([
            'home_team_id' => 'nullable|exists:teams,id',
            'away_team_id' => 'nullable|exists:teams,id',
        ]);
        if (!in_array($match->status, haystack: ['pending', 'not_started'])) {
            return ResponseHelper::error('Trận đã bắt đầu hoặc hoàn tất, không thể hoán đổi đội.', 403);
        }
        $tournamentType = TournamentType::find($match->tournament_type_id);
        if (in_array($tournamentType->format, [TournamentType::FORMAT_ROUND_ROBIN]) && $match->round == 1) {
            return ResponseHelper::error('Cài đặt thể thức không cho phép hoán đổi các đội đấu vòng tròn (round robin).', 403);
        }
        if ($tournamentType->format === TournamentType::FORMAT_MIXED && $match->group && $match->round == 1) {
            return $this->handleMixedSwap($request, $match, $tournamentType);
        }

        // chỉ cho phép swap ở round 1 và khi chưa diễn ra
        if ($match->round != 1) {
            return ResponseHelper::error('Chỉ được hoán đổi đội ở Round 1.', 403);
        }

        $targetTeamId = $validated['away_team_id'] ?? $validated['home_team_id'];
        if (!$targetTeamId) {
            return ResponseHelper::error('Thiếu team cần swap.', 400);
        }

        // Tìm trận chứa target team ở round 1
        $otherMatch = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', 1)
            ->where('id', '<>', $match->id)
            ->where(function ($q) use ($targetTeamId) {
                $q->where('home_team_id', $targetTeamId)
                    ->orWhere('away_team_id', $targetTeamId);
            })
            ->first();

        if (!$otherMatch) {
            return ResponseHelper::error('Có lỗi xảy ra khi đổi đội.', 404);
        }

        DB::transaction(function () use ($match, $otherMatch, $validated, $targetTeamId) {
            $swapIsHome = isset($validated['home_team_id']);

            // Xác định đội nào đang ở trận hiện tại cần bị thay thế
            $oldTeamToMove = $swapIsHome ? $match->home_team_id : $match->away_team_id;

            // Xác định vị trí của target team ở trận kia
            $targetIsHomeInOther = ($otherMatch->home_team_id == $targetTeamId);

            // Kiểm tra xem trận nào là bye
            $matchIsBye = ($match->home_team_id === null || $match->away_team_id === null);
            $otherMatchIsBye = ($otherMatch->home_team_id === null || $otherMatch->away_team_id === null);

            // Xác định đội nào đang có bye advantage
            $teamWithByeAdvantage = null;
            if ($matchIsBye) {
                $teamWithByeAdvantage = $match->home_team_id ?? $match->away_team_id;
            } elseif ($otherMatchIsBye) {
                $teamWithByeAdvantage = $otherMatch->home_team_id ?? $otherMatch->away_team_id;
            }

            // Bước 1: Thay đội ở trận hiện tại
            if ($swapIsHome) {
                $match->update(['home_team_id' => $targetTeamId]);
            } else {
                $match->update(['away_team_id' => $targetTeamId]);
            }

            // Bước 2: Đưa đội cũ vào vị trí của target team ở trận kia
            if ($targetIsHomeInOther) {
                $otherMatch->update(['home_team_id' => $oldTeamToMove]);
            } else {
                $otherMatch->update(['away_team_id' => $oldTeamToMove]);
            }

            // Bước 3: Cập nhật is_bye cho cả 2 trận
            $match->update([
                'is_bye' => ($match->home_team_id === null || $match->away_team_id === null),
            ]);
            $otherMatch->update([
                'is_bye' => ($otherMatch->home_team_id === null || $otherMatch->away_team_id === null),
            ]);

            // Bước 4: Nếu có đội có bye advantage, cập nhật tất cả các round sau
            if ($teamWithByeAdvantage) {
                // Tìm đội nào sẽ nhận bye advantage mới
                $newTeamWithBye = null;
                if ($match->is_bye) {
                    $newTeamWithBye = $match->home_team_id ?? $match->away_team_id;
                } elseif ($otherMatch->is_bye) {
                    $newTeamWithBye = $otherMatch->home_team_id ?? $otherMatch->away_team_id;
                }

                // Thay thế đội cũ có bye bằng đội mới trong tất cả các round sau
                if ($newTeamWithBye && $teamWithByeAdvantage != $newTeamWithBye) {
                    Matches::where('tournament_type_id', $match->tournament_type_id)
                        ->where('round', '>', 1)
                        ->where(function ($q) use ($teamWithByeAdvantage) {
                            $q->where('home_team_id', $teamWithByeAdvantage)
                                ->orWhere('away_team_id', $teamWithByeAdvantage);
                        })
                        ->get()
                        ->each(function ($m) use ($teamWithByeAdvantage, $newTeamWithBye) {
                            if ($m->home_team_id == $teamWithByeAdvantage) {
                                $m->update(['home_team_id' => $newTeamWithBye]);
                            }
                            if ($m->away_team_id == $teamWithByeAdvantage) {
                                $m->update(['away_team_id' => $newTeamWithBye]);
                            }
                        });
                }
            }

            // Reset kết quả & trạng thái cho round 1
            foreach ([$match, $otherMatch] as $m) {
                $m->update([
                    'winner_id' => null,
                    'status' => 'pending',
                ]);
                $m->results()->delete();
            }

            // Reset tất cả các trận từ round 2 trở đi
            Matches::where('tournament_type_id', $match->tournament_type_id)
                ->where('round', '>', 1)
                ->update([
                    'winner_id' => null,
                    'status' => 'pending',
                ]);
            Matches::where('tournament_type_id', $match->tournament_type_id)
                ->where('round', '>', 1)
                ->get()
                ->each(function ($m) {
                    $m->results()->delete();
                });
        });

        TournamentRealtimeService::teamsSwapped($match);

        return ResponseHelper::success([
            'message' => 'Hoán đổi đội thành công',
            'match_1' => $match->fresh(),
            'match_2' => $otherMatch->fresh(),
        ]);
    }

    private function handleMixedSwap(Request $request, Matches $match, TournamentType $tournamentType)
    {
        $validated = $request->validate([
            'from_team_id' => 'required|exists:teams,id',
            'to_team_id'   => 'required|exists:teams,id',
        ]);

        $fromTeamId = $validated['from_team_id'];
        $toTeamId   = $validated['to_team_id'];

        // 🚫 Cùng bảng thì cấm
        $sameGroup = Matches::where('tournament_type_id', $tournamentType->id)
            ->where('round', 1)
            ->where(function ($q) use ($fromTeamId, $toTeamId) {
                $q->where(function ($q) use ($fromTeamId) {
                    $q->where('home_team_id', $fromTeamId)
                        ->orWhere('away_team_id', $fromTeamId);
                });
            })
            ->where(function ($q) use ($toTeamId) {
                $q->where('home_team_id', $toTeamId)
                    ->orWhere('away_team_id', $toTeamId);
            })
            ->exists();

        if ($sameGroup) {
            return ResponseHelper::error(
                'Không cho phép hoán đổi đội trong cùng bảng của thể thức mixed.',
                403
            );
        }

        // ✅ Swap GLOBAL toàn bộ round 1
        DB::transaction(function () use ($tournamentType, $fromTeamId, $toTeamId) {

            $matches = Matches::where('tournament_type_id', $tournamentType->id)
                ->where('round', 1)
                ->where(function ($q) use ($fromTeamId, $toTeamId) {
                    $q->whereIn('home_team_id', [$fromTeamId, $toTeamId])
                        ->orWhereIn('away_team_id', [$fromTeamId, $toTeamId]);
                })
                ->lockForUpdate()
                ->get();

            foreach ($matches as $m) {

                if ($m->home_team_id == $fromTeamId) {
                    $m->home_team_id = $toTeamId;
                } elseif ($m->home_team_id == $toTeamId) {
                    $m->home_team_id = $fromTeamId;
                }

                if ($m->away_team_id == $fromTeamId) {
                    $m->away_team_id = $toTeamId;
                } elseif ($m->away_team_id == $toTeamId) {
                    $m->away_team_id = $fromTeamId;
                }

                $m->update([
                    'is_bye' => ($m->home_team_id === null || $m->away_team_id === null),
                    'winner_id' => null,
                    'status' => 'pending',
                ]);

                $m->results()->delete();
            }

            // reset các round sau
            Matches::where('tournament_type_id', $tournamentType->id)
                ->where('round', '>', 1)
                ->update([
                    'winner_id' => null,
                    'status' => 'pending',
                ]);

            Matches::where('tournament_type_id', $tournamentType->id)
                ->where('round', '>', 1)
                ->get()
                ->each(fn($m) => $m->results()->delete());
        });

        TournamentRealtimeService::teamsSwapped($match);

        return ResponseHelper::success(null, 'Đã hoán đổi toàn bộ các trận đấu giữa hai đội ở hai bảng khác nhau.', 200);
    }
    public function generateQr($matchId)
    {
        $match = Matches::findOrFail($matchId);
        $url = url("/api/matches/confirm-result/{$match->id}");

        return ResponseHelper::success(['qr_url' => $url], 'Thành công');
    }

    public function confirmResult($matchId)
    {
        $match = Matches::with([
            'group',
            'results',
            'tournamentType.tournament',
            'homeTeam.members',
            'awayTeam.members',
        ])->findOrFail($matchId);

        $tournament = $match->tournamentType->tournament->load('staff');
        $isOrganizer = $tournament->hasOrganizerOrStaff(Auth::id()) || User::isAppAdmin(Auth::id());
        $isReferee = $tournament->staff()
            ->wherePivot('user_id', Auth::id())
            ->wherePivot('role', TournamentStaff::ROLE_REFEREE)
            ->exists();
        $teamIds = [$match->home_team_id, $match->away_team_id];
        $userTeam = Team::whereIn('id', $teamIds)
            ->whereHas('members', function ($query) {
                $query->where('user_id', Auth::id());
            })
            ->first();

        // Kiểm tra quyền
        if (!$userTeam && !$isOrganizer && !$isReferee) {
            return ResponseHelper::error('Bạn không có quyền xác nhận kết quả trận đấu này', 403);
        }

        if ($match->status === Matches::STATUS_COMPLETED) {
            return ResponseHelper::error('Kết quả trận đấu đã được xác nhận trước đó', 400);
        }

        if ($match->isClaimedByAnotherReferee(Auth::id())) {
            return ResponseHelper::error('Trận đã giao cho trọng tài khác', 403, ['error_code' => 'NOT_MATCH_REFEREE']);
        }

        $rulesConfig = $match->tournamentType?->getMatchRuleConfig() ?? [];
        if (empty($rulesConfig)) {
            return ResponseHelper::error('Thể thức này chưa có luật thi đấu (match_rules).', 400);
        }

        $setsPerMatch = $rulesConfig['sets_per_match'] ?? 3;
        $numLegs = $match->tournamentType->num_legs ?? 1;

        // ===================================
        // RALLY: winner quyết định từ MatchStage (stage cuối, cumulative cao hơn)
        // ===================================
        $isRally = MatchStage::where('match_id', $match->id)->exists();
        if ($isRally) {
            return $this->confirmRallyResult($match, $tournament, $isOrganizer, $userTeam, $setsPerMatch);
        }

        // ===================================
        // VALIDATE TOÀN BỘ KẾT QUẢ CÁC SET
        // ===================================
        $validationError = $this->validateAllMatchSets($match, $rulesConfig);
        if ($validationError) {
            return ResponseHelper::error($validationError, 400);
        }

        // ===================================
        // XÁC ĐỊNH WINNER CỦA LEG (chỉ tính set thắng thực tế)
        // ===================================
        // reload để lấy won_match vừa được cập nhật bởi validateAllMatchSets
        $match->load('results');

        $sets = $match->results->groupBy('set_number');
        $wins = [];
        $pointTotals = []; // điểm tổng mỗi đội ghi được qua tất cả set (dùng phá hòa)

        foreach ($sets as $setNumber => $setResults) {
            // mỗi set phải có đủ kết quả của 2 đội
            if ($setResults->count() < 2) {
                continue;
            }

            // cộng điểm mỗi đội vào tổng (tất cả set, kể cả hòa điểm)
            foreach ($setResults as $r) {
                $tid = (int) $r->team_id;
                $pointTotals[$tid] = ($pointTotals[$tid] ?? 0) + (int) $r->score;
            }

            $sorted = $setResults->sortByDesc('score')->values();

            // hòa điểm → không tính set thắng, điểm vẫn giữ trong pointTotals
            if ($sorted[0]->score === $sorted[1]->score) {
                continue;
            }

            $winnerTeamId = $sorted[0]->team_id;
            $wins[$winnerTeamId] = ($wins[$winnerTeamId] ?? 0) + 1;
        }

        /**
         * Không có set hợp lệ
         */
        if (empty($wins)) {
            return ResponseHelper::error(
                "Chưa có set hợp lệ để xác định đội thắng",
                400
            );
        }

        /**
         * Tìm đội thắng nhiều set nhất; hòa → phá bằng tổng điểm ghi được
         */
        $maxWins = max($wins);
        $winnerTeamIds = array_keys(
            array_filter($wins, fn($count) => $count === $maxWins)
        );

        if (count($winnerTeamIds) > 1) {
            // so sánh tổng điểm ghi được
            $totals = [];
            foreach ($winnerTeamIds as $tid) {
                $totals[$tid] = $pointTotals[(int) $tid] ?? 0;
            }
            $maxPts = max($totals);
            $byPts = array_keys(array_filter($totals, fn($p) => $p === $maxPts));
            if (count($byPts) === 1) {
                $winnerTeamIds = $byPts; // phá hòa bằng điểm thành công
            } else {
                return ResponseHelper::error(
                    "Hai đội hoà số set thắng và bằng điểm, chưa xác định được đội thắng",
                    400
                );
            }
        }

        $legWinnerId = $winnerTeamIds[0];

        // Ghi nhận is_final TRƯỚC khi chốt trận (quan trọng với Round Robin:
        // trận cuối cùng sau khi chuyển status=completed sẽ còn 0 trận pending).
        $wasFinalBeforeConfirm = $match->isFinal();

        // ===================================
        // XỬ LÝ CONFIRM
        // ===================================
        if ($isOrganizer) {
            $match->home_team_confirm = true;
            $match->away_team_confirm = true;
        } else {
            if ($userTeam && $userTeam->id == $match->home_team_id) {
                $match->home_team_confirm = true;
            } elseif ($userTeam && $userTeam->id == $match->away_team_id) {
                $match->away_team_confirm = true;
            }
        }

        if ($match->home_team_confirm && $match->away_team_confirm) {
            $this->processMatchCompletionBig($match, $tournament, $setsPerMatch);
        }

        // Tăng phiên bản trận => FE bỏ qua event realtime đến lệch thứ tự.
        $match->match_version = DB::raw('match_version + 1');
        $match->save();

        Broadcast::event(new MatchScorePublicUpdated($match->fresh(['results'])));

        // Màn picker nghe kênh tournament.{id} — confirm làm is_going_on chuyển false,
        // nên phải đẩy lại snapshot để app bỏ chấm đỏ khỏi dòng trận này.
        $this->broadcastTournamentScore($match->fresh());

        // Trận vừa chốt có thể vừa điền đội vào vòng sau -> bắn riêng để màn
        // picker hiện tên đội ngay, không phải chờ refetch.
        $this->broadcastTournamentAdvanced($match->fresh());

        // Realtime lịch thi đấu + BXH các bảng (điểm + hiệu số) + BXH chung cuộc
        TournamentRealtimeService::matchConfirmed($match, $wasFinalBeforeConfirm || $match->isFinal());

        $confirmedByAdmin = $isOrganizer;
        $confirmedByUser  = !$isOrganizer && $userTeam;

        if ($confirmedByUser) {

            $opponentTeam = $userTeam->id == $match->home_team_id
                ? $match->awayTeam
                : $match->homeTeam;

            $opponentUserIds = $opponentTeam->members->pluck('id')->toArray();

            $this->pushToUsers(
                $opponentUserIds,
                'Xác nhận kết quả trận đấu',
                Auth::user()->full_name . ' đã xác nhận kết quả trận đấu. Vui lòng xác nhận kết quả',
                [
                    'type' => 'MATCH_CONFIRM',
                    'match_id' => $match->id,
                    'by' => 'player',
                ]
            );
        }

        if ($confirmedByAdmin) {

            $homeUserIds = $match->homeTeam->members->pluck('id')->toArray();
            $awayUserIds = $match->awayTeam->members->pluck('id')->toArray();

            $allUserIds = array_unique(array_merge($homeUserIds, $awayUserIds));

            $this->pushToUsers(
                $allUserIds,
                'Kết quả trận đấu đã được xác nhận',
                'Ban tổ chức đã xác nhận kết quả trận đấu',
                [
                    'type' => 'MATCH_CONFIRM',
                    'match_id' => $match->id,
                    'by' => 'admin',
                ]
            );
        }

        TournamentMatchUpdated::dispatch($match->fresh(['results', 'tournamentType.tournament', 'homeTeam.members', 'homeTeam.guestMembers.participant', 'homeTeam.guestMembers.participant.user', 'homeTeam.guestMembers.participant.guarantor', 'awayTeam.members', 'awayTeam.guestMembers.participant', 'awayTeam.guestMembers.participant.user', 'awayTeam.guestMembers.participant.guarantor']));

        $freshMatch = $match->fresh(['results', 'tournamentType.tournament', 'homeTeam.members', 'homeTeam.guestMembers.participant', 'homeTeam.guestMembers.participant.user', 'homeTeam.guestMembers.participant.guarantor', 'awayTeam.members', 'awayTeam.guestMembers.participant', 'awayTeam.guestMembers.participant.user', 'awayTeam.guestMembers.participant.guarantor']);
        if ($wasFinalBeforeConfirm) {
            $freshMatch->setIsFinalOverride(true);
        }

        return ResponseHelper::success(
            new MatchesResource($freshMatch),
            'Xác nhận kết quả thành công'
        );
    }

    // ============================================
    // 2b. CONFIRM RALLY RESULT — tổng kết từ MatchStage
    // ============================================
    private function confirmRallyResult($match, $tournament, bool $isOrganizer, $userTeam, int $setsPerMatch)
    {
        $stages = MatchStage::where('match_id', $match->id)->orderBy('stage_no')->get();
        if ($stages->isEmpty()) {
            return ResponseHelper::error('Trận rally chưa có dữ liệu chặng nào', 400);
        }

        $expected = app(MatchStageService::class)->resolveStagePoints($match);
        if ($stages->count() !== count($expected)) {
            return ResponseHelper::error(
                "Chưa đủ chặng để xác nhận: cần " . count($expected) . " chặng, hiện có {$stages->count()}",
                400
            );
        }

        foreach ($stages as $s) {
            if (!$s->isCompleted()) {
                return ResponseHelper::error("Chặng {$s->stage_no} chưa hoàn thành (chưa đạt mốc)", 400);
            }
        }

        $last = $stages->last();
        if ((int) $last->cumulative_score_a === (int) $last->cumulative_score_b) {
            return ResponseHelper::error('Hai đội bằng điểm tổng kết, không thể xác nhận', 400);
        }

        $winnerId = ((int) $last->cumulative_score_a > (int) $last->cumulative_score_b)
            ? (int) $match->home_team_id
            : (int) $match->away_team_id;

        // Ghi nhận is_final TRƯỚC khi chốt trận (quan trọng với Round Robin)
        $wasFinalBeforeConfirm = $match->isFinal();

        // Cập nhật confirm flags
        if ($isOrganizer) {
            $match->home_team_confirm = true;
            $match->away_team_confirm = true;
        } else {
            if ($userTeam && $userTeam->id == $match->home_team_id) {
                $match->home_team_confirm = true;
            } elseif ($userTeam && $userTeam->id == $match->away_team_id) {
                $match->away_team_confirm = true;
            }
        }

        if ($match->home_team_confirm && $match->away_team_confirm) {
            $match->status = Matches::STATUS_COMPLETED;
            $match->winner_id = $winnerId;
            $match->save();

            // Đồng bộ kết quả trận rally sang MatchResult (1 set duy nhất với điểm lũy kế chặng cuối)
            app(MatchStageService::class)->syncToMatchResult($match);
            $match->load('results');

            $this->processMatchCompletionBig($match, $tournament, $setsPerMatch);
        } else {
            $match->save();
        }

        Broadcast::event(new MatchScorePublicUpdated($match->fresh(['results'])));

        $freshRally = $match->fresh(['results', 'tournamentType']);
        $this->broadcastTournamentScore($freshRally);
        if ($freshRally?->home_team_confirm && $freshRally?->away_team_confirm) {
            $this->broadcastTournamentAdvanced($freshRally);
        }
        TournamentRealtimeService::matchConfirmed($freshRally, $wasFinalBeforeConfirm || (bool) $freshRally?->isFinal());

        TournamentMatchUpdated::dispatch($match->fresh([
            'results',
            'tournamentType.tournament',
            'homeTeam.members',
            'awayTeam.members',
            'stages.members.user',
        ]));

        $freshMatch = $match->fresh([
            'results',
            'tournamentType.tournament',
            'homeTeam.members',
            'homeTeam.guestMembers.participant',
            'homeTeam.guestMembers.participant.user',
            'awayTeam.members',
            'awayTeam.guestMembers.participant',
            'awayTeam.guestMembers.participant.user',
            'stages.members.user',
        ]);
        if ($wasFinalBeforeConfirm) {
            $freshMatch->setIsFinalOverride(true);
        }

        return ResponseHelper::success(
            new MatchesResource($freshMatch),
            'Xác nhận kết quả rally thành công'
        );
    }

    // ============================================
    // 3. VALIDATE ALL MATCH SETS - HÀM PHỤ
    // ============================================
    //     $pointsToWinSet = $rules['points_to_win_set'] ?? 11;
    //     $winningRule = $rules['winning_rule'] ?? 2;
    //     $maxPoints = $rules['max_points'] ?? $pointsToWinSet;

    //     $homeTeamId = $match->home_team_id;
    //     $awayTeamId = $match->away_team_id;

    //     $sets = $match->results->groupBy('set_number');

    //     if ($sets->isEmpty()) {
    //         return 'Trận đấu chưa có kết quả nào';
    //     }

    //     foreach ($sets as $setNumber => $setResults) {
    //         if ($setResults->count() !== 2) {
    //             return "Set $setNumber: Thiếu điểm số của một trong hai đội";
    //         }

    //         $teamA = $setResults->firstWhere('team_id', $homeTeamId);
    //         $teamB = $setResults->firstWhere('team_id', $awayTeamId);

    //         if (!$teamA || !$teamB) {
    //             return "Set $setNumber: Dữ liệu không hợp lệ";
    //         }

    //         $A = (int) $teamA->score;
    //         $B = (int) $teamB->score;

    //         // Validate logic thắng thua
    //         $validation = $this->validateMatchSetScore(
    //             $A,
    //             $B,
    //             $setNumber,
    //             $pointsToWinSet,
    //             $winningRule,
    //             $maxPoints,
    //             $homeTeamId,
    //             $awayTeamId
    //         );

    //         if ($validation['error']) {
    //             return $validation['message'];
    //         }

    //         // Cập nhật won_match với ID thực tế
    //         $winnerTeamId = $validation['winner'];
    //         $teamA->update(['won_match' => ($teamA->team_id == $winnerTeamId)]);
    //         $teamB->update(['won_match' => ($teamB->team_id == $winnerTeamId)]);
    //     }

    //     return null; // Không có lỗi
    // }

    // // ============================================
    // // 4. VALIDATE MATCH SET SCORE - LOGIC CHI TIẾT
    // // ============================================
    // private function validateMatchSetScore($A, $B, $setNumber, $pointsToWinSet, $winningRule, $maxPoints, $homeTeamId, $awayTeamId)
    // {
    //     if ($A < 0 || $B < 0) {
    //         return ['error' => true, 'message' => "Set $setNumber: Điểm số không hợp lệ"];
    //     }

    //     $scoreDiff = abs($A - $B);
    //     $isPointsToWinReached = ($A >= $pointsToWinSet || $B >= $pointsToWinSet);
    //     $isMaxPointsReached = ($A == $maxPoints || $B == $maxPoints);
    //     $winnerTeamId = null;
    //     $isSetCompleted = false;

    //     // Logic xác định thắng set
    //     if ($pointsToWinSet == $maxPoints) {
    //         if ($isMaxPointsReached) {
    //             $isSetCompleted = true;
    //             $winnerTeamId = $A > $B ? $homeTeamId : $awayTeamId;
    //         }
    //     } else {
    //         if ($isPointsToWinReached && $scoreDiff >= $winningRule) {
    //             $isSetCompleted = true;
    //             $winnerTeamId = $A > $B ? $homeTeamId : $awayTeamId;
    //         } elseif ($isMaxPointsReached) {
    //             if ($A == $B) {
    //                 return [
    //                     'error' => true,
    //                     'message' => "Set $setNumber: Điểm số hòa tại điểm tối đa $maxPoints. Set phải kết thúc với cách biệt."
    //                 ];
    //             }
    //             $isSetCompleted = true;
    //             $winnerTeamId = $A > $B ? $homeTeamId : $awayTeamId;
    //         }
    //     }

    //     if (!$isSetCompleted) {
    //         return [
    //             'error' => true,
    //             'message' => "Set $setNumber: Điểm số $A - $B chưa thỏa mãn luật thắng. Chỉ có thể lưu kết quả khi set đã hoàn thành."
    //         ];
    //     }

    //     // Anti-cheat điểm số
    //     $winningScore = max($A, $B);
    //     $losingScore = min($A, $B);

    //     if ($pointsToWinSet == $maxPoints) {
    //         if ($winningScore != $maxPoints) {
    //             return [
    //                 'error' => true,
    //                 'message' => "Set $setNumber: Điểm số $A - $B không hợp lệ với luật (thắng khi chạm $maxPoints)."
    //             ];
    //         }
    //         if ($losingScore == $maxPoints) {
    //             return [
    //                 'error' => true,
    //                 'message' => "Set $setNumber: Điểm số $A - $B không hợp lệ với luật (không thể hòa tại $maxPoints)."
    //             ];
    //         }
    //     } else {
    //         // Kết thúc trước maxPoints
    //         if ($winningScore < $maxPoints) {
    //             if (!($winningScore >= $pointsToWinSet && ($winningScore - $losingScore) >= $winningRule)) {
    //                 return [
    //                     'error' => true,
    //                     'message' => "Set $setNumber: Điểm số $A - $B không hợp lệ với luật (trước $maxPoints)."
    //                 ];
    //             }

    //             // Kiểm tra không kết thúc sớm hơn
    //             for ($i = $pointsToWinSet; $i < $winningScore; $i++) {
    //                 $diffAtPoint = $i - $losingScore;
    //                 if ($diffAtPoint >= $winningRule) {
    //                     return [
    //                         'error' => true,
    //                         'message' => "Set $setNumber: Điểm số $A - $B không hợp lệ. Set kết thúc sớm hơn tại $i - $losingScore."
    //                     ];
    //                 }
    //             }
    //         }
    //         // Kết thúc tại maxPoints
    //         else {
    //             if (!($winningScore == $maxPoints && $winningScore > $losingScore)) {
    //                 return [
    //                     'error' => true,
    //                     'message' => "Set $setNumber: Điểm số $A - $B không hợp lệ với luật (tại $maxPoints)."
    //                 ];
    //             }

    //             for ($i = $pointsToWinSet; $i < $maxPoints; $i++) {
    //                 $diffAtPoint = $i - $losingScore;
    //                 if ($diffAtPoint >= $winningRule) {
    //                     return [
    //                         'error' => true,
    //                         'message' => "Set $setNumber: Điểm số $A - $B không hợp lệ. Set kết thúc sớm hơn tại $i - $losingScore."
    //                     ];
    //                 }
    //             }
    //         }
    //     }

    //     if (!$winnerTeamId) {
    //         return ['error' => true, 'message' => "Set $setNumber: Lỗi xác định người thắng."];
    //     }

    //     return ['error' => false, 'winner' => $winnerTeamId];
    // }
    private function validateAllMatchSets($match, $rules)
    {
        $pointsToWinSet = $rules['points_to_win_set'] ?? 11;
        $winningRule = $rules['winning_rule'] ?? 2;
        $homeTeamId = $match->home_team_id;
        $awayTeamId = $match->away_team_id;

        $sets = $match->results->groupBy('set_number');

        if ($sets->isEmpty()) {
            return 'Trận đấu chưa có kết quả nào';
        }

        foreach ($sets as $setNumber => $setResults) {
            if ($setResults->count() !== 2) {
                return "Set $setNumber: Thiếu điểm số của một trong hai đội";
            }

            $teamA = $setResults->firstWhere('team_id', $homeTeamId);
            $teamB = $setResults->firstWhere('team_id', $awayTeamId);

            if (!$teamA || !$teamB) {
                return "Set $setNumber: Dữ liệu không hợp lệ";
            }

            $A = (int) $teamA->score;
            $B = (int) $teamB->score;

            // Validate logic thắng thua
            $validation = $this->validateMatchSetScore(
                $A,
                $B,
                $setNumber,
                $pointsToWinSet,
                $homeTeamId,
                $awayTeamId,
                $winningRule
            );

            if ($validation['error']) {
                return $validation['message'];
            }

            // Cập nhật won_match với ID thực tế
            $winnerTeamId = $validation['winner'];
            $teamA->update(['won_match' => ($teamA->team_id == $winnerTeamId)]);
            $teamB->update(['won_match' => ($teamB->team_id == $winnerTeamId)]);
        }

        return null; // Không có lỗi
    }

    // ============================================
    // 4. VALIDATE MATCH SET SCORE - LOGIC ĐƠN GIẢN
    // ============================================
    private function validateMatchSetScore($A, $B, $setNumber, $pointsToWinSet, $homeTeamId, $awayTeamId, $winningRule)
    {
        if ($A < 0 || $B < 0) {
            return ['error' => true, 'message' => "Set $setNumber: Điểm số không hợp lệ"];
        }

        // Check 1: Không được hòa
        if ($A == $B) {
            return ['error' => true, 'message' => "Set $setNumber: Không được có tỉ số hòa ($A - $B)"];
        }

        // Check 2: Ít nhất 1 đội phải đạt pointsToWinSet (11 điểm)
        $winningScore = max($A, $B);
        if ($winningScore < $pointsToWinSet) {
            return [
                'error' => true,
                'message' => "Set $setNumber: Ít nhất 1 đội phải đạt $pointsToWinSet điểm (hiện tại: $A - $B)"
            ];
        }

        // Check 3: Tính cách biệt điểm
        $scoreDiff = abs($A - $B);
        if ($scoreDiff < $winningRule) {
            return [
                'error' => true,
                'message' => "Set $setNumber: Điểm cách biệt phải lớn hơn hoặc bằng $winningRule"
            ];
        }

        // Xác định winner
        $winnerTeamId = $A > $B ? $homeTeamId : $awayTeamId;

        return ['error' => false, 'winner' => $winnerTeamId];
    }

    // ============================================
    // 5. PROCESS MATCH COMPLETION - LOGIC ELO
    // ============================================
    private function processMatchCompletionBig($match, $tournament, $setsPerMatch)
    {
        $match->status = Matches::STATUS_COMPLETED;
        // Trận đã chốt => live_status = 'finish' để màn chiếu và picker biết
        // trận đã xong mà không cần chờ FE gọi lại API (payload realtime không có
        // `status`/`is_finished`).
        $match->live_status = Matches::LIVE_STATUS_FINISHED;
        $match->finished_at = now();
        $match->save();
        // `match_version` tăng ở confirmResult (nơi save lần cuối) để tránh
        // tăng 2 lần do processMatchCompletionBig save trước đó.

        // Batch confirm all results
        $resultIds = $match->results->pluck('id');
        MatchResult::whereIn('id', $resultIds)->update(['confirmed' => true]);

        // ===== GUEST: skip VNDUPR + anchor counting for entire match if any guest is present =====
        // Guest matches should not affect any user's rating or anchor count.
        $hasGuest = $match->homeTeam->members->contains(fn($m) => $m->is_guest)
            || $match->awayTeam->members->contains(fn($m) => $m->is_guest);
        if ($hasGuest) {
            // Still mark qualified status (badge presence decides it, guests don't)
            app(LeaderboardQualifierService::class)->markQualified($match);
            $this->checkAndAdvanceFromMultiLeg($match, $setsPerMatch);
            return;
        }

        // ===== QUALIFIED_FOR_RANKING =====
        // Single source of truth for "this match counts toward leaderboard".
        // Set before the legacy ANCHOR MATCH LOGIC so both paths stay in sync.
        app(LeaderboardQualifierService::class)->markQualified($match);

        // ===== ANCHOR MATCH LOGIC =====
        $allUsersInMatch = collect()
            ->merge($match->homeTeam->members)
            ->merge($match->awayTeam->members)
            ->unique('id')
            ->values();

        $badgeService = app(BadgeService::class);

        $hasAnchorInMatch = $allUsersInMatch->contains(function ($user) use ($badgeService) {
            return $badgeService->has_any_badge($user->id);
        });

        if ($hasAnchorInMatch) {
            $nonAnchorIds = $allUsersInMatch
                ->filter(fn($user) => !$badgeService->has_any_badge($user->id))
                ->pluck('id');

            if ($nonAnchorIds->isNotEmpty()) {
                DB::table('users')
                    ->whereIn('id', $nonAnchorIds)
                    ->increment('total_matches_has_anchor');
            }
        }

        // Tính S (Actual Score)
        $scores = $match->results
            ->groupBy('team_id')
            ->map(fn($results) => $results->sum('score'));

        $homeScore = (int) $scores->get($match->home_team_id, 0);
        $awayScore = (int) $scores->get($match->away_team_id, 0);

        if ($homeScore > $awayScore) {
            $winnerTeamId = $match->home_team_id;
        } elseif ($awayScore > $homeScore) {
            $winnerTeamId = $match->away_team_id;
        } else {
            $winnerTeamId = null;
        }

        $homeUserIds = $match->homeTeam->members
            ->filter(fn ($m) => !$m->is_guest)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $awayUserIds = $match->awayTeam->members
            ->filter(fn ($m) => !$m->is_guest)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        // Phase 4: ủy thác toàn bộ logic rating cho VnduprRatingEngine (chỉ cho side-out; rally đã tính theo từng stage).
        $isRally = MatchStage::where('match_id', $match->id)->exists();
        if (!$isRally) {
            app(VnduprRatingEngine::class)->computeAndApply([
                'home_member_user_ids' => $homeUserIds,
                'away_member_user_ids' => $awayUserIds,
                'home_team_id' => (int) $match->home_team_id,
                'away_team_id' => (int) $match->away_team_id,
                'home_score' => $homeScore,
                'away_score' => $awayScore,
                'winner_team_id' => $winnerTeamId,
                'match_id' => (int) $match->id,
                'match_stage_id' => null, // side-out: 1 row per (user, match)
                'sport_id' => (int) $tournament->sport_id,
            ]);
        }

        $this->checkAndAdvanceFromMultiLeg($match, $setsPerMatch);
    }

    private function checkAndAdvanceFromMultiLeg($match, $setsPerMatch)
    {
        $tournamentType = $match->tournamentType;
        $numLegs = $tournamentType->num_legs ?? 1;

        if ($numLegs == 1) {
            $this->calculateMatchWinner($match, $setsPerMatch);
            return;
        }

        $this->calculateMatchWinner($match, $setsPerMatch);

        $allLegs = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $match->round)
            ->where(function ($q) use ($match) {
                $q->where(function ($q2) use ($match) {
                    $q2->where('home_team_id', $match->home_team_id)
                        ->where('away_team_id', $match->away_team_id);
                })->orWhere(function ($q2) use ($match) {
                    $q2->where('home_team_id', $match->away_team_id)
                        ->where('away_team_id', $match->home_team_id);
                });
            })->with('results')->get();

        $allCompleted = $allLegs->every(fn($m) => $m->status === Matches::STATUS_COMPLETED);

        if (!$allCompleted) {
            return;
        }

        $leg1 = $allLegs->firstWhere('leg', 1);
        $homeTeamId = $leg1 ? $leg1->home_team_id : $match->home_team_id;
        $awayTeamId = $leg1 ? $leg1->away_team_id : $match->away_team_id;

        // ===== BƯỚC 1: Đếm số LEGS thắng =====
        $legWins = [
            $homeTeamId => 0,
            $awayTeamId => 0,
        ];

        foreach ($allLegs as $leg) {
            if ($leg->winner_id == $homeTeamId) {
                $legWins[$homeTeamId]++;
            } elseif ($leg->winner_id == $awayTeamId) {
                $legWins[$awayTeamId]++;
            }
        }

        // ===== BƯỚC 2: Tính số SET thắng và điểm số =====
        $teamStats = [
            $homeTeamId => [
                'set_wins' => 0,
                'points_for' => 0,
                'points_against' => 0
            ],
            $awayTeamId => [
                'set_wins' => 0,
                'points_for' => 0,
                'points_against' => 0
            ],
        ];

        foreach ($allLegs as $leg) {
            $legHomeId = $leg->home_team_id;
            $legAwayId = $leg->away_team_id;

            foreach ($leg->results->groupBy('set_number') as $setNumber => $setResults) {
                if ($setResults->count() < 2) continue;

                $homeResult = $setResults->firstWhere('team_id', $legHomeId);
                $awayResult = $setResults->firstWhere('team_id', $legAwayId);

                if (!$homeResult || !$awayResult) continue;

                $homeScore = (int) $homeResult->score;
                $awayScore = (int) $awayResult->score;

                // Cập nhật điểm ghi được và điểm bị ghi
                if ($legHomeId == $homeTeamId) {
                    $teamStats[$homeTeamId]['points_for'] += $homeScore;
                    $teamStats[$homeTeamId]['points_against'] += $awayScore;
                    $teamStats[$awayTeamId]['points_for'] += $awayScore;
                    $teamStats[$awayTeamId]['points_against'] += $homeScore;
                } else {
                    $teamStats[$homeTeamId]['points_for'] += $awayScore;
                    $teamStats[$homeTeamId]['points_against'] += $homeScore;
                    $teamStats[$awayTeamId]['points_for'] += $homeScore;
                    $teamStats[$awayTeamId]['points_against'] += $awayScore;
                }

                // Đếm số SET thắng
                if ($homeScore > $awayScore) {
                    if ($legHomeId == $homeTeamId) {
                        $teamStats[$homeTeamId]['set_wins']++;
                    } else {
                        $teamStats[$awayTeamId]['set_wins']++;
                    }
                } elseif ($awayScore > $homeScore) {
                    if ($legAwayId == $homeTeamId) {
                        $teamStats[$homeTeamId]['set_wins']++;
                    } else {
                        $teamStats[$awayTeamId]['set_wins']++;
                    }
                }
            }
        }

        // ===== BƯỚC 3: Tính hiệu số =====
        $homeSetWins = $teamStats[$homeTeamId]['set_wins'];
        $awaySetWins = $teamStats[$awayTeamId]['set_wins'];

        $homePointDiff = $teamStats[$homeTeamId]['points_for'] - $teamStats[$homeTeamId]['points_against'];
        $awayPointDiff = $teamStats[$awayTeamId]['points_for'] - $teamStats[$awayTeamId]['points_against'];

        // ===== BƯỚC 4: Xác định winner theo thứ tự ưu tiên =====
        $finalWinnerId = null;

        // 1️⃣ Ưu tiên số LEGS thắng
        if ($legWins[$homeTeamId] > $legWins[$awayTeamId]) {
            $finalWinnerId = $homeTeamId;
        } elseif ($legWins[$awayTeamId] > $legWins[$homeTeamId]) {
            $finalWinnerId = $awayTeamId;
        } elseif ($homeSetWins > $awaySetWins) {
            $finalWinnerId = $homeTeamId;
        } elseif ($awaySetWins > $homeSetWins) {
            $finalWinnerId = $awayTeamId;
        } elseif ($homePointDiff > $awayPointDiff) {
            $finalWinnerId = $homeTeamId;
        } elseif ($awayPointDiff > $homePointDiff) {
            $finalWinnerId = $awayTeamId;
        }
        if (!$finalWinnerId) {
            foreach ($allLegs as $leg) {
                $leg->update(['winner_id' => null]);
            }
            return;
        }

        // Cập nhật winner cho tất cả legs qua Eloquent để trigger MatchCacheObserver
        foreach ($allLegs as $leg) {
            $leg->update(['winner_id' => $finalWinnerId]);
        }

        // ===== BƯỚC 6: Tiến vào vòng sau =====
        // ✅ XỬ LÝ ĐẶC BIỆT CHO ROUND 1 CỦA MIXED FORMAT (POOL STAGE)
        if ((int) $match->round === 1 && $tournamentType->format === TournamentType::FORMAT_MIXED) {
            $this->checkAndAdvanceFromPool($match);
            return;
        }

        // Xử lý các vòng knockout bình thường
        if (in_array($match->tournamentType->format, [
            TournamentType::FORMAT_MIXED,
            TournamentType::FORMAT_ELIMINATION,
        ])) {
            $this->syncWinnerToNextRoundLegs($leg1, $finalWinnerId);
            $this->handleLoserAdvancement($leg1);
        } else {
        }

        // ===== BƯỚC 7: Cập nhật bảng xếp hạng =====
        $this->recalculateRankings($match->tournament_type_id);
    }

    private function syncWinnerToNextRoundLegs($match, $finalWinnerId)
    {
        $nextMatchId = $match->next_match_id;
        $nextPosition = $match->next_position;

        if (!$nextMatchId || !$finalWinnerId) {
            return;
        }

        // 1. Tìm trận đấu đích (Leg 1 của vòng sau)
        $targetLeg1 = Matches::find($nextMatchId);
        if (!$targetLeg1) {
            return;
        }

        // 2. ✅ CẬP NHẬT LEG 1 TRƯỚC
        if ($nextPosition === 'home') {
            $targetLeg1->update([
                'home_team_id' => $finalWinnerId,
                'status' => Matches::STATUS_PENDING,
                'is_bye' => $targetLeg1->away_team_id ? false : $targetLeg1->is_bye,
            ]);
        } else {
            $targetLeg1->update([
                'away_team_id' => $finalWinnerId,
                'status' => Matches::STATUS_PENDING,
                'is_bye' => $targetLeg1->home_team_id ? false : $targetLeg1->is_bye,
            ]);
        }
        $targetLeg1->refresh();

        // 3. ✅ TÌM VÀ CẬP NHẬT CÁC LEG KHÁC (theo round + teams)
        // CHỈ tìm các legs của CÙNG CẶP ĐẤU (cùng 2 teams, có thể đảo vị trí)
        $allOtherLegs = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $targetLeg1->round)
            ->where('id', '!=', $targetLeg1->id) // Loại chính nó (leg 1)
            ->where(function($query) use ($targetLeg1) {
                // Tìm matches có CẢ HAI teams giống với targetLeg1 (có thể đảo vị trí)
                $query->where(function($q) use ($targetLeg1) {
                    $q->where('home_team_id', $targetLeg1->home_team_id)
                      ->where('away_team_id', $targetLeg1->away_team_id);
                })->orWhere(function($q) use ($targetLeg1) {
                    $q->where('home_team_id', $targetLeg1->away_team_id)
                      ->where('away_team_id', $targetLeg1->home_team_id);
                });
            })
            ->orderBy('leg')
            ->get();

        // 4. ✅ CẬP NHẬT CÁC LEG KHÁC
        foreach ($allOtherLegs as $leg) {
            if ($leg->leg % 2 === 0) {
                // Leg chẵn: Đảo home ↔ away
                $leg->update([
                    'home_team_id' => $targetLeg1->away_team_id,
                    'away_team_id' => $targetLeg1->home_team_id,
                    'is_bye' => false,
                    'status' => Matches::STATUS_PENDING
                ]);
            } else {
                // Leg lẻ: Giữ nguyên như leg 1
                $leg->update([
                    'home_team_id' => $targetLeg1->home_team_id,
                    'away_team_id' => $targetLeg1->away_team_id,
                    'is_bye' => false,
                    'status' => Matches::STATUS_PENDING
                ]);
            }
        }
    }

    public function advanceTeamManual(Request $request, $matchId)
    {
        $validated = $request->validate([
            'winner_team_id' => 'required|exists:teams,id',
        ]);

        $match = Matches::with('tournamentType.tournament.staff', 'homeTeam', 'awayTeam')
            ->findOrFail($matchId);

        // Kiểm tra quyền organizer
        $tournament = $match->tournamentType->tournament;
        $isOrganizer = $tournament->hasOrganizer(Auth::id());

        if (!$isOrganizer) {
            return ResponseHelper::error('Chỉ BTC mới có quyền thực hiện thao tác này', 403);
        }

        $winnerTeamId = $validated['winner_team_id'];

        // Validate winner_team_id có thuộc trận này không
        if (!in_array($winnerTeamId, [$match->home_team_id, $match->away_team_id])) {
            return ResponseHelper::error('Đội được chọn không thuộc trận đấu này', 400);
        }

        // Lấy TẤT CẢ các legs của cặp đấu này
        $allLegs = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $match->round)
            ->where(function ($q) use ($match) {
                $q->where(function ($q2) use ($match) {
                    $q2->where('home_team_id', $match->home_team_id)
                        ->where('away_team_id', $match->away_team_id);
                })->orWhere(function ($q2) use ($match) {
                    $q2->where('home_team_id', $match->away_team_id)
                        ->where('away_team_id', $match->home_team_id);
                });
            })->get();

        // Kiểm tra tất cả legs đã hoàn thành chưa
        $allCompleted = $allLegs->every(fn($m) => $m->status === Matches::STATUS_COMPLETED);
        if (!$allCompleted) {
            return ResponseHelper::error('Tất cả các leg phải hoàn thành trước khi chọn đội thắng', 400);
        }

        DB::beginTransaction();
        try {
            $tournamentType = $match->tournamentType;

            // 1. Cập nhật winner_id cho TẤT CẢ các legs
            foreach ($allLegs as $leg) {
                $leg->update(['winner_id' => $winnerTeamId]);
            }

            // 2. Cập nhật bảng xếp hạng (cần làm trước khi advance)
            $this->recalculateRankings($match->tournament_type_id);

            // 3. ✅ XỬ LÝ ĐẶC BIỆT CHO ROUND 1 CỦA MIXED FORMAT (POOL STAGE)
            if ((int) $match->round === 1 && $tournamentType->format === TournamentType::FORMAT_MIXED) {
                // 3a. Tính toán vị trí của team trong bảng
                $groupId = $match->group_id;
                if (!$groupId) {
                    throw new \Exception('Trận đấu không thuộc bảng nào');
                }

                // Lấy tất cả teams trong bảng này
                $allGroupMatches = Matches::where('group_id', $groupId)
                    ->where('round', 1)
                    ->get();

                $teamIdsInGroup = $allGroupMatches->pluck('home_team_id')
                    ->merge($allGroupMatches->pluck('away_team_id'))
                    ->unique()
                    ->filter();

                // Lấy ranking hiện tại
                $currentRankings = TeamRanking::where('tournament_type_id', $match->tournament_type_id)
                    ->whereIn('team_id', $teamIdsInGroup)
                    ->orderBy('rank', 'asc')
                    ->get();

                // 3b. Tìm vị trí của winner_team trong bảng
                $winnerRanking = $currentRankings->firstWhere('team_id', $winnerTeamId);
                if (!$winnerRanking) {
                    throw new \Exception('Không tìm thấy ranking của đội thắng');
                }

                $rankInGroup = $currentRankings->search(function($r) use ($winnerTeamId) {
                    return $r->team_id == $winnerTeamId;
                }) + 1; // +1 vì index bắt đầu từ 0

                // 3c. Tìm PoolAdvancementRule tương ứng
                $advancementRule = PoolAdvancementRule::where('group_id', $groupId)
                    ->where('rank', $rankInGroup)
                    ->first();

                if (!$advancementRule) {
                    // Nếu không có rule cho rank này, có thể đội không đi tiếp
                    // hoặc gọi checkAndAdvanceFromPool để xử lý toàn bộ bảng
                    $this->checkAndAdvanceFromPool($match);
                } else {
                    // 3d. Đưa team vào trận knockout theo rule
                    $nextMatch = Matches::find($advancementRule->next_match_id);
                    if ($nextMatch) {
                        $updateData = [];
                        if ($advancementRule->next_position === 'home') {
                            $updateData['home_team_id'] = $winnerTeamId;
                        } else {
                            $updateData['away_team_id'] = $winnerTeamId;
                        }
                        $updateData['status'] = Matches::STATUS_PENDING;

                        $nextMatch->update($updateData);
                    }

                    // Kiểm tra xem có cần xử lý các đội khác trong bảng không
                    $this->checkAllPoolsCompleted($match->tournament_type_id);
                }
            }
            // 4. Xử lý knockout bình thường
            elseif (in_array($tournamentType->format, [
                TournamentType::FORMAT_MIXED,
                TournamentType::FORMAT_ELIMINATION,
            ])) {
                $this->syncWinnerToNextRoundLegs($match, $winnerTeamId);

                // 4b. ✅ XỬ LÝ ĐỘI THUA VÀO TRẬN TRANH HẠNG 3
                $leg1 = $allLegs->firstWhere('leg', 1);
                if ($leg1 && $leg1->loser_next_match_id) {
                    // Xác định đội thua
                    $loserTeamId = ($winnerTeamId == $match->home_team_id)
                        ? $match->away_team_id
                        : $match->home_team_id;

                    // Lấy TẤT CẢ legs của trận tranh hạng 3
                    $loserNextMatch = Matches::find($leg1->loser_next_match_id);
                    if ($loserNextMatch) {
                        $thirdPlaceMatches = Matches::where('tournament_type_id', $match->tournament_type_id)
                            ->where('round', $loserNextMatch->round)
                            ->where('is_third_place', true)
                            ->orderBy('leg')
                            ->get();

                        // Fill loser vào tất cả legs của trận tranh hạng 3
                        foreach ($thirdPlaceMatches as $thirdMatch) {
                            $position = $leg1->loser_next_position;

                            $updateData = ['status' => Matches::STATUS_PENDING];

                            // Xử lý đảo vị trí cho leg chẵn/lẻ
                            if ($thirdMatch->leg % 2 !== 0) {
                                // Leg lẻ: giữ nguyên position
                                $updateData[$position . '_team_id'] = $loserTeamId;
                            } else {
                                // Leg chẵn: đảo position
                                $reversePosition = ($position === 'home') ? 'away' : 'home';
                                $updateData[$reversePosition . '_team_id'] = $loserTeamId;
                            }

                            $thirdMatch->update($updateData);
                        }
                    }
                }
            }

            DB::commit();

            // Sau commit: snapshot đọc được đội vừa ghi vào vòng sau.
            $this->broadcastTournamentAdvanced($match->fresh());
            TournamentRealtimeService::manualAdvanced($match);

            return ResponseHelper::success(
                [
                    'winner_team' => $winnerTeamId == $match->home_team_id
                        ? $match->homeTeam
                        : $match->awayTeam,
                    'updated_legs' => $allLegs->pluck('id'),
                    'advancement_info' => [
                        'is_pool_stage' => ((int) $match->round === 1 && $tournamentType->format === TournamentType::FORMAT_MIXED),
                        'group_id' => $match->group_id ?? null,
                        'rank_in_group' => $rankInGroup ?? null,
                        'third_place_advanced' => isset($loserTeamId) && isset($thirdPlaceMatches) && $thirdPlaceMatches->isNotEmpty(),
                    ]
                ],
                'Đã chọn đội thắng và tiến vào vòng trong thành công',
                200
            );
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (\Exception $e) {
            DB::rollBack();
            return ResponseHelper::error('Có lỗi xảy ra khi xử lý trận đấu', 500);
        }
    }
    private function handleLoserAdvancement(Matches $match)
    {
        // ✅ Tìm leg 1 của cặp đấu này để lấy thông tin loser advancement
        $leg1 = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $match->round)
            ->where('leg', 1)
            ->where(function($q) use ($match) {
                // Tìm leg 1 có cùng next_match_id (cùng cặp đấu)
                if ($match->next_match_id) {
                    $q->where('next_match_id', $match->next_match_id)
                      ->where('next_position', $match->next_position);
                } else {
                    // Nếu là trận cuối, tìm theo teams
                    $q->where(function($q2) use ($match) {
                        $q2->where('home_team_id', $match->home_team_id)
                           ->where('away_team_id', $match->away_team_id);
                    })->orWhere(function($q2) use ($match) {
                        $q2->where('home_team_id', $match->away_team_id)
                           ->where('away_team_id', $match->home_team_id);
                    });
                }
            })
            ->first();

        // Nếu không tìm thấy leg 1, thử tìm trong cùng round với is_bye = false
        if (!$leg1) {
            $allLegsInRound = Matches::where('tournament_type_id', $match->tournament_type_id)
                ->where('round', $match->round)
                ->where('is_bye', false)
                ->orderBy('leg')
                ->get();

            $leg1 = $allLegsInRound->firstWhere('leg', 1);
        }

        if (!$leg1 || !$leg1->loser_next_match_id) {
            return;
        }

        // Lấy TẤT CẢ legs của cặp đấu này
        $allLegs = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $match->round)
            ->where(function($q) use ($leg1) {
                if ($leg1->next_match_id) {
                    $q->where('next_match_id', $leg1->next_match_id)
                      ->where('next_position', $leg1->next_position);
                }
            })
            ->with('results')
            ->get();

        // Nếu không tìm thấy bằng next_match, tìm theo teams
        if ($allLegs->count() < 2) {
            $allLegs = Matches::where('tournament_type_id', $match->tournament_type_id)
                ->where('round', $match->round)
                ->where(function($q) use ($leg1) {
                    $q->where(function($q2) use ($leg1) {
                        $q2->where('home_team_id', $leg1->home_team_id)
                           ->where('away_team_id', $leg1->away_team_id);
                    })->orWhere(function($q2) use ($leg1) {
                        $q2->where('home_team_id', $leg1->away_team_id)
                           ->where('away_team_id', $leg1->home_team_id);
                    });
                })
                ->with('results')
                ->get();
        }

        // Kiểm tra tất cả legs đã hoàn thành chưa
        $allCompleted = $allLegs->every(fn($l) => $l->status === Matches::STATUS_COMPLETED);
        if (!$allCompleted) {
            return;
        }

        // Lấy winner_id (đã được set cho tất cả legs)
        $winnerId = $leg1->winner_id;
        if (!$winnerId) {
            return;
        }

        $baseHomeId = $leg1->home_team_id;
        $baseAwayId = $leg1->away_team_id;

        // Xác định loser
        $loserId = ($winnerId == $baseHomeId) ? $baseAwayId : $baseHomeId;

        // Lấy thông tin trận tranh hạng 3
        $loserNextMatch = Matches::find($leg1->loser_next_match_id);
        if (!$loserNextMatch) {
            return;
        }

        // Lấy TẤT CẢ legs của trận tranh hạng 3
        $thirdPlaceMatches = Matches::where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $loserNextMatch->round)
            ->where('is_third_place', true)
            ->orderBy('leg')
            ->get();

        // Fill loser vào tất cả legs
        foreach ($thirdPlaceMatches as $thirdMatch) {
            $position = $leg1->loser_next_position; // ✅ Lấy từ leg 1

            $updateData = ['status' => Matches::STATUS_PENDING];

            // Xử lý đảo vị trí cho leg chẵn/lẻ
            if ($thirdMatch->leg % 2 !== 0) {
                // Leg lẻ: giữ nguyên position
                $updateData[$position . '_team_id'] = $loserId;
            } else {
                // Leg chẵn: đảo position
                $reversePosition = ($position === 'home') ? 'away' : 'home';
                $updateData[$reversePosition . '_team_id'] = $loserId;
            }

            $thirdMatch->update($updateData);
        }
    }

    private function pushToUsers(array $userIds, string $title, string $body, array $data = [])
    {
        foreach ($userIds as $userId) {
            SendPushJob::dispatch($userId, $title, $body, $data);
        }
    }

    /**
     * Đẩy snapshot cấp giải lên kênh tournament.{id} cho màn picker.
     * Trận không thuộc giải (quick match) thì bỏ qua — không có tournament id.
     */
    private function broadcastTournamentScore(?Matches $match): void
    {
        $tournamentId = $match?->tournament?->id ?? $match?->tournamentType?->tournament_id;
        if (!$tournamentId || !$match) {
            return;
        }
        event(new TournamentScoreUpdated($tournamentId, $match));
    }

    /**
     * Đẩy đội vừa điền vào vòng sau lên kênh tournament.{id} (event riêng).
     * Xem TournamentAdvanced.
     */
    private function broadcastTournamentAdvanced(?Matches $match): void
    {
        $tournamentId = $match?->tournament?->id ?? $match?->tournamentType?->tournament_id;
        if (!$tournamentId || !$match) {
            return;
        }
        event(new TournamentAdvanced($tournamentId, $match));
    }

    /**
     * Logic tìm đội thua có thành tích tốt nhất trong round vừa kết thúc
     * và gán vào các trận placeholder ở round kế tiếp.
     */
    private function checkAndAssignBestLosersForElimination(Matches $match)
    {
        $tournamentTypeId = $match->tournament_type_id;
        $round = (int)$match->round;

        // 1. Kiểm tra xem tất cả các trận trong round này đã xong chưa
        $allRoundMatches = Matches::where('tournament_type_id', $tournamentTypeId)
            ->where('round', $round)
            ->get();
        if ($allRoundMatches->isEmpty() || !$allRoundMatches->every(fn($m) => $m->status === Matches::STATUS_COMPLETED)) {
            return;
        }

        // 2. Tìm match placeholder ở round tiếp theo
        // Ưu tiên tìm theo best_loser_source_round nếu có
        $waitingMatches = Matches::where('tournament_type_id', $tournamentTypeId)
            ->where('round', $round + 1)
            ->where('best_loser_source_round', $round)
            ->get();

        // 🔍 Nếu không thấy, tìm các trận "khuyết" (away_team_id null và không có trận nào trỏ tới nó)
        if ($waitingMatches->isEmpty()) {
            $potentialMatches = Matches::where('tournament_type_id', $tournamentTypeId)
                ->where('round', $round + 1)
                ->whereNull('away_team_id')
                ->where('is_bye', 0)
                ->get();

            foreach ($potentialMatches as $pm) {
                $hasIncoming = Matches::where('tournament_type_id', $tournamentTypeId)
                    ->where('round', $round)
                    ->where('next_match_id', $pm->id)
                    ->where('next_position', 'away')
                    ->exists();

                if (!$hasIncoming) {
                    $waitingMatches->push($pm);
                }
            }
        }

        if ($waitingMatches->isEmpty()) {
            return;
        }

        // 3. Tìm danh sách đội thua trong round này
        $losers = [];
        foreach ($allRoundMatches as $rm) {
            if ($rm->is_bye) continue;

            $loserId = ($rm->winner_id == $rm->home_team_id) ? $rm->away_team_id : $rm->home_team_id;
            if (!$loserId) continue;

            // Tính toán điểm dựa trên kết quả trận đấu (số set thắng)
            $loserSetsWon = DB::table('match_results')
                ->where('match_id', $rm->id)
                ->where('team_id', $loserId)
                ->where('won_match', true) // Giả định field này đánh dấu thắng set
                ->count();

            $loserTotalScore = DB::table('match_results')
                ->where('match_id', $rm->id)
                ->where('team_id', $loserId)
                ->sum('score');

            $losers[] = [
                'id' => $loserId,
                'sets_won' => (int)$loserSetsWon,
                'total_score' => (int)$loserTotalScore,
            ];
        }

        // Sắp xếp đội thua: Ưu tiên số set thắng, sau đó là tổng điểm
        usort($losers, function ($a, $b) {
            if ($b['sets_won'] !== $a['sets_won']) {
                return $b['sets_won'] <=> $a['sets_won'];
            }
            return $b['total_score'] <=> $a['total_score'];
        });

        foreach ($waitingMatches as $index => $wm) {
            if (isset($losers[$index])) {
                $bestLoserId = $losers[$index]['id'];
                $wm->update([
                    'away_team_id' => $bestLoserId,
                    'is_bye' => false,
                ]);
                Log::info("Assigned Best Loser Team ID {$bestLoserId} to Match ID {$wm->id}");

                // ✅ Tiếp tục đệ quy nếu đây là trận bye (trường hợp hiếm nhưng có thể xảy ra)
                if ($wm->status === Matches::STATUS_COMPLETED && $wm->winner_id) {
                    $this->advanceWinnerToNextRound($wm, $wm->winner_id);
                }
            }
        }
    }

    // ========================================================================
    // Phase 3 — Rally Scoring: lưu và đọc stage
    // ========================================================================

    /**
     * Helper dùng chung cho `update()` (standard) và `saveStages()` (rally):
     * Lưu thẳng `court_id` / `court` / `referee_id` cho Admin/BTC giải, chặn trọng tài thường tự ý đổi.
     */
    private function applyCourtAndRefereeUpdate(
        Matches $match,
        $tournament,
        array $validated,
        int $userId,
        bool $isAdminOrBtc
    ) {
        $wantsCourtIdChange = array_key_exists('court_id', $validated)
            && (int) ($validated['court_id'] ?? 0) !== (int) ($match->court_id ?? 0);
        $wantsCourtChange = array_key_exists('court', $validated)
            && !array_key_exists('court_id', $validated)
            && (int) ($validated['court'] ?? 0) !== (int) ($match->court ?? 0);
        $currentRefId = (int) ($match->leg == 1 ? ($match->referee_id ?? 0) : ($match->leg_referee_id ?? $match->referee_id ?? 0));
        $wantsRefereeChange = array_key_exists('referee_id', $validated)
            && (int) ($validated['referee_id'] ?? 0) !== $currentRefId;

        if (!$isAdminOrBtc && ($wantsCourtIdChange || $wantsCourtChange || $wantsRefereeChange)) {
            return ResponseHelper::error('Chỉ Admin/BTC giải mới có quyền gán sân và trọng tài.', 403);
        }

        if (!$isAdminOrBtc) {
            return null;
        }

        $matchUpdate = [];
        if (array_key_exists('court_id', $validated)) {
            if ($validated['court_id'] === null) {
                $matchUpdate['court_id'] = null;
                $matchUpdate['court'] = null;
            } else {
                $tournamentCourt = TournamentCourt::where('id', $validated['court_id'])
                    ->where('tournament_id', $tournament->id)
                    ->first();
                if (!$tournamentCourt) {
                    return ResponseHelper::error('Sân không thuộc giải đấu này.', 422);
                }
                $matchUpdate['court_id'] = $tournamentCourt->id;
                $matchUpdate['court'] = $tournamentCourt->sort_order;
            }
        } elseif (array_key_exists('court', $validated)) {
            if ($validated['court'] === null) {
                $matchUpdate['court'] = null;
                $matchUpdate['court_id'] = null;
            } else {
                $matchUpdate['court'] = (int) $validated['court'];
                $matchedCourt = TournamentCourt::where('tournament_id', $tournament->id)
                    ->where('sort_order', (int) $validated['court'])
                    ->first();
                $matchUpdate['court_id'] = $matchedCourt?->id;
            }
        }

        if (array_key_exists('referee_id', $validated)) {
            $matchUpdate['referee_id'] = $validated['referee_id'];
            if ((int) ($match->leg ?? 1) > 1) {
                $matchUpdate['leg_referee_id'] = $validated['referee_id'];
            }
        }

        if (!empty($matchUpdate)) {
            $match->update($matchUpdate);
        }

        return null;
    }

    /**
     * POST /api/matches/{matchId}/stages
     * Lưu stages (và/hoặc sân + trọng tài cho Admin/BTC giải) cho một trận rally.
     * Idempotent theo (match_id, stage_no).
     */
    public function saveStages(Request $request, $matchId)
    {
        $user = $request->user();
        $match = Matches::with('tournamentType.tournament.staff')->find($matchId);

        if (!$match) {
            return ResponseHelper::error('Match not found', 404);
        }

        $tournament = $match->tournamentType?->tournament;
        $isAdminOrBtc = $tournament && (
            $tournament->hasOrganizerOrStaff($user->id)
            || (int) $tournament->created_by === (int) $user->id
            || User::isAppAdmin($user->id)
        );

        if (!$match->hasScoringPermission($user->id) && !$isAdminOrBtc) {
            return ResponseHelper::error('Không có quyền', 403);
        }

        if (!$isAdminOrBtc && $match->isClaimedByAnotherReferee($user->id)) {
            return ResponseHelper::error('Trận đã giao cho trọng tài khác', 403, ['error_code' => 'NOT_MATCH_REFEREE']);
        }

        $validated = $request->validate([
            'court' => 'nullable|integer',
            'court_id' => 'nullable|integer|exists:tournament_courts,id',
            'referee_id' => 'nullable|integer|exists:users,id',
            'stages' => 'nullable|array',
            'stages.*.stage_no' => 'required|integer|min:1',
            'stages.*.cumulative_score_a' => 'required|integer|min:0',
            'stages.*.cumulative_score_b' => 'required|integer|min:0',
            'stages.*.members' => 'nullable|array',
            'stages.*.members.*.user_id' => 'required_with:stages.*.members|integer',
            'stages.*.members.*.team_id' => 'required_with:stages.*.members|integer',
        ]);

        if ($tournament) {
            $courtRefError = $this->applyCourtAndRefereeUpdate($match, $tournament, $validated, $user->id, $isAdminOrBtc);
            if ($courtRefError) {
                return $courtRefError;
            }
        }

        $wasFinalBeforeSave = $match->isFinal();
        $hasStages = array_key_exists('stages', $validated) && !empty($validated['stages']);

        if ($hasStages) {
            try {
                $savedStages = app(MatchStageService::class)
                    ->upsertStages($match, $validated['stages'], $user->id);
            } catch (ValidationException $e) {
                return ResponseHelper::error('Validation failed', 422, $e->errors());
            }
        } else {
            $savedStages = $match->stages()->orderBy('stage_no')->get();
        }

        $match = $match->fresh(['results', 'homeTeam', 'awayTeam', 'referee', 'legReferee', 'tournamentCourt', 'tournamentType']);
        $ref = ($match->leg ?? 1) == 1 ? $match->referee : ($match->legReferee ?? $match->referee);
        $isFinal = $wasFinalBeforeSave || $match->isFinal();
        TournamentRealtimeService::matchStagesUpdated($match, $isFinal);

        return ResponseHelper::success([
            'match_id' => $match->id,
            'status' => $match->status,
            'winner_id' => $match->winner_id,
            'is_final' => $isFinal,
            'court' => $match->court ?? $match->tournamentCourt?->sort_order,
            'court_id' => $match->court_id,
            'court_name' => $match->tournamentCourt?->name,
            'referee' => $ref ? ['id' => $ref->id, 'name' => $ref->full_name] : null,
            'stages' => $savedStages->map(fn ($s) => [
                'stage_no' => $s->stage_no,
                'cumulative_score_a' => $s->cumulative_score_a,
                'cumulative_score_b' => $s->cumulative_score_b,
                'stage_score_a' => $s->stage_score_a,
                'stage_score_b' => $s->stage_score_b,
                'status' => $s->status,
                'winner_team_id' => $s->winner_team_id,
                'target_point' => $s->target_point,
            ])->values(),
        ], 'Lưu stage thành công');
    }

    /**
     * GET /api/matches/{matchId}/stages
     * Đọc stages đã ghi cho một trận rally.
     */
    public function getStages(Request $request, $matchId)
    {
        $match = Matches::with('stages.members.user', 'homeTeam', 'awayTeam', 'tournamentType')->find($matchId);

        if (!$match) {
            return ResponseHelper::error('Match not found', 404);
        }

        $homeTeamId = $match->home_team_id;
        $awayTeamId = $match->away_team_id;

        $stages = $match->stages->map(function ($stage) use ($homeTeamId, $awayTeamId) {
            $homeMembers = $stage->members->where('team_id', $homeTeamId)->map(fn ($m) => [
                'user_id' => $m->user_id,
                'team_id' => $m->team_id,
                'role' => $m->role,
                'name' => $m->user?->full_name,
            ])->values();
            $awayMembers = $stage->members->where('team_id', $awayTeamId)->map(fn ($m) => [
                'user_id' => $m->user_id,
                'team_id' => $m->team_id,
                'role' => $m->role,
                'name' => $m->user?->full_name,
            ])->values();
            return [
                'stage_no' => $stage->stage_no,
                'cumulative_score_a' => $stage->cumulative_score_a,
                'cumulative_score_b' => $stage->cumulative_score_b,
                'stage_score_a' => $stage->stage_score_a,
                'stage_score_b' => $stage->stage_score_b,
                'status' => $stage->status,
                'winner_team_id' => $stage->winner_team_id,
                'target_point' => $stage->target_point,
                'completed_at' => $stage->completed_at,
                'members' => [
                    'team_a' => $homeMembers,
                    'team_b' => $awayMembers,
                ],
            ];
        })->values();

        return ResponseHelper::success([
            'match_id' => $match->id,
            'status' => $match->status,
            'winner_id' => $match->winner_id,
            'is_final' => $match->isFinal(),
            'stages' => $stages,
        ], 'Lấy stages thành công');
    }
}
