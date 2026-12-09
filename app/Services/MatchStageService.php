<?php

namespace App\Services;

use App\Events\SuperAdmin\TournamentMatchUpdated;
use App\Models\MatchResult;
use App\Models\MatchStage;
use App\Models\MatchStageMember;
use App\Models\Matches;
use App\Models\TeamMember;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\VnduprHistory;
use App\Services\VnduprRatingEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Http\Controllers\MatchesController;
use App\Models\Participant;
use Illuminate\Support\Collection;

class MatchStageService
{
    public function __construct(
        protected TournamentScoringTypeInferrer $scoringInferrer
    ) {}

    /**
     * Upsert stages for a rally match.
     *
     * @param Matches $match Match đã load kèm tournamentType.tournament.
     * @param array<int, array<string, mixed>> $stagesPayload Mảng các stage từ client, key: stage_no, cumulative_score_a, cumulative_score_b, members.
     * @param int $actorUserId User thực hiện (chỉ để log/audit; auth đã check ở controller).
     * @return \Illuminate\Support\Collection MatchStage collection vừa ghi.
     *
     * @throws ValidationException Khi validate thất bại.
     */
    public function upsertStages(Matches $match, array $stagesPayload, int $actorUserId): Collection
    {
        $this->loadMatchContext($match);

        if ($match->status === Matches::STATUS_COMPLETED) {
            throw ValidationException::withMessages([
                'stages' => ['Trận đấu đã hoàn thành, không thể cập nhật stage.'],
            ]);
        }

        // Sắp xếp theo stage_no và validate từng stage
        usort($stagesPayload, fn ($a, $b) => ($a['stage_no'] ?? 0) <=> ($b['stage_no'] ?? 0));

        $stagePoints = $this->resolveStagePoints($match);
        $maxStages = count($stagePoints);

        // Validate: stage đầu tiên phải là stage_no=1
        if (empty($stagesPayload) || (int) $stagesPayload[0]['stage_no'] !== 1) {
            throw ValidationException::withMessages([
                'stages' => ['Phải bắt đầu từ stage_no=1.'],
            ]);
        }

        $validated = [];
        $prevCumulativeA = 0;
        $prevCumulativeB = 0;

        foreach ($stagesPayload as $idx => $stage) {
            $stageNo = (int) ($stage['stage_no'] ?? 0);
            $cumA = (int) ($stage['cumulative_score_a'] ?? 0);
            $cumB = (int) ($stage['cumulative_score_b'] ?? 0);

            if ($stageNo < 1 || $stageNo > $maxStages) {
                throw ValidationException::withMessages([
                    "stages.{$idx}.stage_no" => ["stage_no phải trong khoảng 1..{$maxStages}."],
                ]);
            }

            if ($cumA < 0 || $cumB < 0) {
                throw ValidationException::withMessages([
                    "stages.{$idx}.cumulative_score_a" => ["Điểm lũy kế phải ≥ 0."],
                ]);
            }

            $target = (int) $stagePoints[$stageNo - 1];
            if ($cumA > $target || $cumB > $target) {
                throw ValidationException::withMessages([
                    "stages.{$idx}.cumulative_score_a" => ["Điểm lũy kế vượt mốc chặng {$stageNo} ({$target})."],
                ]);
            }

            // Cấm gửi stage n+1 trước khi stage n đạt target (status completed).
            // Ngoại lệ: stage 1 không có prev.
            // Ngoại lệ 2: stage này chưa ghi (cumA=0 && cumB=0) → coi như placeholder, bỏ qua validate.
            $isPlaceholder = $cumA === 0 && $cumB === 0;
            if ($idx > 0 && !$isPlaceholder) {
                $prev = $validated[$idx - 1];
                $prevTarget = (int) $stagePoints[$prev['stage_no'] - 1];
                $prevReached = $prev['cumulative_score_a'] === $prevTarget
                    || $prev['cumulative_score_b'] === $prevTarget;
                if (!$prevReached) {
                    throw ValidationException::withMessages([
                        "stages.{$idx}.stage_no" => ["Chặng {$stageNo} chỉ ghi được sau khi chặng {$prev['stage_no']} chạm mốc."],
                    ]);
                }
                if ($cumA < $prev['cumulative_score_a'] || $cumB < $prev['cumulative_score_b']) {
                    throw ValidationException::withMessages([
                        "stages.{$idx}.cumulative_score_a" => ["Điểm lũy kế phải ≥ chặng trước."],
                    ]);
                }
            }

            // Stage placeholder (0/0) hoặc chưa có prev → stageScore = 0
            $stageA = $isPlaceholder ? 0 : ($cumA - $prevCumulativeA);
            $stageB = $isPlaceholder ? 0 : ($cumB - $prevCumulativeB);

            if (!$isPlaceholder && ($stageA < 0 || $stageB < 0)) {
                throw ValidationException::withMessages([
                    "stages.{$idx}" => ["Điểm riêng stage phải ≥ 0."],
                ]);
            }

            if (!$isPlaceholder && $cumA === $target && $cumB === $target) {
                throw ValidationException::withMessages([
                    "stages.{$idx}.cumulative_score_a" => ["Cả hai đội cùng chạm mốc — không hợp lệ."],
                ]);
            }

            $reached = $isPlaceholder ? false : (($cumA === $target) || ($cumB === $target));
            $validated[] = [
                'stage_no' => $stageNo,
                'cumulative_score_a' => $cumA,
                'cumulative_score_b' => $cumB,
                'stage_score_a' => $stageA,
                'stage_score_b' => $stageB,
                'target_point' => $target,
                'status' => $reached ? MatchStage::STATUS_COMPLETED : MatchStage::STATUS_PENDING,
                'completed_at' => $reached ? now() : null,
                'members' => $stage['members'] ?? null,
            ];

            $prevCumulativeA = $cumA;
            $prevCumulativeB = $cumB;
        }

        return DB::transaction(function () use ($match, $validated) {
            // Lock match + load lại stages để idempotent
            $lockedMatch = Matches::lockForUpdate()->find($match->id);
            if ($lockedMatch->status === Matches::STATUS_COMPLETED) {
                throw ValidationException::withMessages([
                    'stages' => ['Trận đấu vừa hoàn thành trong lúc xử lý.'],
                ]);
            }

            $savedStages = collect();
            foreach ($validated as $row) {
                $existing = MatchStage::where('match_id', $match->id)
                    ->where('stage_no', $row['stage_no'])
                    ->lockForUpdate()
                    ->first();

                if ($existing && VnduprHistory::where('match_stage_id', $existing->id)->exists()) {
                    app(VnduprRatingEngine::class)->reverse($match->id, $existing->id);
                }

                $stageWinner = null;
                $completedAt = null;
                if ($row['status'] === MatchStage::STATUS_COMPLETED) {
                    $stageWinner = $row['cumulative_score_a'] > $row['cumulative_score_b']
                        ? $match->home_team_id
                        : $match->away_team_id;
                    $completedAt = $existing?->completed_at ?? $row['completed_at'] ?? now();
                }

                $stage = MatchStage::updateOrCreate(
                    ['match_id' => $match->id, 'stage_no' => $row['stage_no']],
                    [
                        'cumulative_score_a' => $row['cumulative_score_a'],
                        'cumulative_score_b' => $row['cumulative_score_b'],
                        'stage_score_a' => $row['stage_score_a'],
                        'stage_score_b' => $row['stage_score_b'],
                        'status' => $row['status'],
                        'winner_team_id' => $stageWinner,
                        'target_point' => $row['target_point'],
                        'completed_at' => $completedAt,
                    ],
                );

                $this->syncStageMembers($stage, $row['members'], $match);

                // Phase 4: trigger VNDUPR rating cho stage completed (idempotent).
                $this->applyStageRatingIfReady($stage, $match);

                $savedStages->push($stage);
            }

            // Xoá các stage thừa (nếu client gửi lại danh sách chặng ngắn hơn để ghi đè)
            $sentStageNos = array_column($validated, 'stage_no');
            $staleStages = MatchStage::where('match_id', $match->id)
                ->whereNotIn('stage_no', $sentStageNos)
                ->lockForUpdate()
                ->get();
            foreach ($staleStages as $stale) {
                if (VnduprHistory::where('match_stage_id', $stale->id)->exists()) {
                    app(VnduprRatingEngine::class)->reverse($match->id, $stale->id);
                }
                $stale->delete();
            }

            // Quyết định trạng thái trận
            $this->maybeDecideMatchCompletion($match);

            // Đồng bộ kết quả trận rally sang MatchResult (1 set duy nhất với điểm lũy kế)
            $this->syncToMatchResult($match);

            // Re-fetch match từ DB để lấy attributes mới (winner_id, status, ...).
            // Dùng fresh() thay vì refresh() để tránh eager-load relations cũ (đã load từ controller)
            // mà có thể trả null khi DB state đã đổi.
            $fresh = Matches::with(['stages.members.user'])->find($match->id);
            if ($fresh) {
                $match->setRawAttributes($fresh->getAttributes(), true);
                $match->setRelations($fresh->getRelations());
            }

            return $savedStages;
        });
    }

    /**
     * Lấy stage_points từ match_rules; fallback default nếu thiếu.
     *
     * @return array<int, int>
     */
    protected function resolveStagePoints(Matches $match): array
    {
        $rules = $match->tournamentType?->getMatchRuleConfig() ?? [];
        $raw = $rules['stage_points'] ?? null;

        if (!is_array($raw) || empty($raw)) {
            return $this->scoringInferrer->defaultStagePoints();
        }

        // Dùng validateStagePoints để đảm bảo tăng nghiêm ngặt
        return $this->scoringInferrer->validateStagePoints($raw);
    }

    /**
     * Validate match phải là rally, có 2 đội, đủ member.
     */
    protected function loadMatchContext(Matches $match): void
    {
        $match->loadMissing('tournamentType.tournament');

        $tournament = $match->tournamentType?->tournament;
        if (!$tournament) {
            throw ValidationException::withMessages([
                'match' => ['Không tìm thấy tournament cho trận đấu này.'],
            ]);
        }

        $scoringType = $match->tournamentType?->getScoringType();
        if ($scoringType !== TournamentScoringTypeInferrer::RALLY) {
            throw ValidationException::withMessages([
                'match' => ['Trận đấu này không dùng Rally Scoring (player_per_team=2).'],
            ]);
        }

        if (!$match->home_team_id || !$match->away_team_id) {
            throw ValidationException::withMessages([
                'match' => ['Trận đấu chưa có đủ 2 đội.'],
            ]);
        }
    }

    /**
     * Sync members cho một stage.
     * - Nếu client gửi members: validate từng user_id thuộc đúng team.
     * - Nếu client KHÔNG gửi: KHÔNG auto-fill — để mảng rỗng. Phase 3 trước đây
     *   auto-fill toàn bộ team_members, nhưng điều đó làm stage 2/3 "ăn theo"
     *   danh sách member của stage 1 (mặc dù stage 1 mới là stage user thật sự
     *   chọn) — gây hiểu nhầm. Behavior mới: members phản ánh đúng intent của user.
     */
    protected function syncStageMembers(MatchStage $stage, ?array $membersPayload, Matches $match): void
    {
        $homeTeamId = $match->home_team_id;
        $awayTeamId = $match->away_team_id;

        $rows = [];

        if (is_array($membersPayload) && !empty($membersPayload)) {
            // Validate từng user phải thuộc đúng team
            $seen = [];
            foreach ($membersPayload as $idx => $m) {
                $userId = (int) ($m['user_id'] ?? 0);
                $teamId = (int) ($m['team_id'] ?? 0);
                if (!in_array($teamId, [$homeTeamId, $awayTeamId], true)) {
                    throw ValidationException::withMessages([
                        "members.{$idx}.team_id" => ["team_id không thuộc trận đấu."],
                    ]);
                }
                if ($userId <= 0) {
                    throw ValidationException::withMessages([
                        "members.{$idx}.user_id" => ["user_id bắt buộc."],
                    ]);
                }
                $exists = TeamMember::where('team_id', $teamId)
                    ->where('user_id', $userId)
                    ->exists();
                if (!$exists) {
                    throw ValidationException::withMessages([
                        "members.{$idx}.user_id" => ["User {$userId} không thuộc team {$teamId}."],
                    ]);
                }
                $key = "{$stage->id}:{$userId}";
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $rows[] = [
                    'match_stage_id' => $stage->id,
                    'team_id' => $teamId,
                    'user_id' => $userId,
                    'role' => $m['role'] ?? 'player',
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        } elseif ($membersPayload === null) {
            // Fallback: nếu caller không gửi members (null) -> lấy default từ team_members
            foreach ([$homeTeamId, $awayTeamId] as $teamId) {
                if (!$teamId) continue;
                $teamMembers = TeamMember::where('team_id', $teamId)
                    ->whereNotNull('user_id')
                    ->get();
                foreach ($teamMembers as $tm) {
                    $rows[] = [
                        'match_stage_id' => $stage->id,
                        'team_id' => $teamId,
                        'user_id' => (int) $tm->user_id,
                        'role' => 'player',
                        'created_at' => now(),
                        'updated_at' => now(),
                    ];
                }
            }
        }

        // Replace
        MatchStageMember::where('match_stage_id', $stage->id)->delete();
        if (!empty($rows)) {
            MatchStageMember::insert($rows);
        }
    }

    /**
     * Đồng bộ kết quả trận rally sang MatchResult.
     * Trận rally là 1 set duy nhất (set_number = 1), điểm số là điểm lũy kế của chặng đang thi đấu / chặng cuối.
     * Xóa các set_number > 1 để đảm bảo tính hiệu số và BXH không bị cộng dồn sai.
     */
    public function syncToMatchResult(Matches $match): void
    {
        $stages = MatchStage::where('match_id', $match->id)->orderBy('stage_no')->get();
        if ($stages->isEmpty()) {
            return;
        }

        // Active/latest stage: stage cuối cùng có score hoặc completed, fallback stage 1
        $activeStage = null;
        for ($i = $stages->count() - 1; $i >= 0; $i--) {
            $s = $stages[$i];
            if ($s->isCompleted() || $s->cumulative_score_a > 0 || $s->cumulative_score_b > 0) {
                $activeStage = $s;
                break;
            }
        }
        if (!$activeStage) {
            $activeStage = $stages->first();
        }

        $homeTeamId = (int) $match->home_team_id;
        $awayTeamId = (int) $match->away_team_id;
        $homeScore = (int) $activeStage->cumulative_score_a;
        $awayScore = (int) $activeStage->cumulative_score_b;

        $isCompleted = ($match->status === Matches::STATUS_COMPLETED);
        $homeWon = $isCompleted && ((int) $match->winner_id === $homeTeamId);
        $awayWon = $isCompleted && ((int) $match->winner_id === $awayTeamId);

        MatchResult::updateOrCreate(
            ['match_id' => $match->id, 'team_id' => $homeTeamId, 'set_number' => 1],
            [
                'score' => $homeScore,
                'team_score' => $homeScore,
                'opponent_score' => $awayScore,
                'serving_position' => 0,
                'won_match' => $homeWon,
                'confirmed' => $isCompleted,
            ]
        );

        MatchResult::updateOrCreate(
            ['match_id' => $match->id, 'team_id' => $awayTeamId, 'set_number' => 1],
            [
                'score' => $awayScore,
                'team_score' => $awayScore,
                'opponent_score' => $homeScore,
                'serving_position' => 0,
                'won_match' => $awayWon,
                'confirmed' => $isCompleted,
            ]
        );

        // Xóa các set_number > 1 vì trận rally chỉ có duy nhất 1 set tổng
        MatchResult::where('match_id', $match->id)
            ->where('set_number', '>', 1)
            ->delete();
    }

    protected function mirrorToMatchResult(MatchStage $stage, Matches $match): void
    {
        $this->syncToMatchResult($match);
    }

    /**
     * Lấy hoặc tạo 1 Participant row đại diện cho team ở stage_no cụ thể.
     * Trả về participant_id.
     *
     * LƯU Ý: schema match_results có unique (match_id, participant_id) cũ
     * mà migration 2025_10_15 đã cố drop nhưng đôi khi vẫn còn (silent fail).
     * Để tránh vi phạm unique, mỗi (team, stage) có participant riêng.
     */
    protected function ensureParticipant(Matches $match, int $teamId, int $stageNo): int
    {
        $tournament = $match->tournamentType?->tournament;
        $key = '__stage_team_' . $teamId . '_' . $stageNo;
        $existing = Participant::where('tournament_id', $tournament->id)
            ->where('guest_name', $key)
            ->first();
        if ($existing) {
            return $existing->id;
        }
        $created = Participant::create([
            'tournament_id' => $tournament->id,
            'is_guest' => true,
            'guest_name' => $key,
        ]);
        return $created->id;
    }

    /**
     * Phase 4: trigger tính VNDUPR cho stage vừa completed.
     *
     * - Chỉ chạy khi stage.status === completed.
     * - Idempotent: nếu đã có VnduprHistory row cho stage → skip.
     * - Lấy members THỰC TẾ từ match_stage_members (chỉ user thật, không guest).
     * - Dùng stage_score (không phải cumulative) làm score input.
     * - Skip nếu trận có guest (giữ rule cũ của processMatchCompletionBig).
     */
    protected function applyStageRatingIfReady(MatchStage $stage, Matches $match): void
    {
        if (!$stage->isCompleted()) {
            return;
        }
        if (VnduprHistory::where('match_stage_id', $stage->id)->exists()) {
            return; // idempotent
        }

        $homeUserIds = $stage->members()
            ->where('team_id', $match->home_team_id)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $awayUserIds = $stage->members()
            ->where('team_id', $match->away_team_id)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($homeUserIds) && empty($awayUserIds)) {
            return;
        }

        // Skip nếu có guest trong members (giữ rule cũ)
        $hasGuest = TeamMember::whereIn('team_id', [$match->home_team_id, $match->away_team_id])
            ->whereIn('user_id', array_merge($homeUserIds, $awayUserIds))
            ->whereNotNull('participant_id')
            ->whereNull('user_id')
            ->exists();
        if ($hasGuest) {
            return;
        }

        $tournament = $match->tournamentType?->tournament;
        $sportId = (int) ($tournament->sport_id ?? 0);
        if ($sportId <= 0) {
            return;
        }

        app(VnduprRatingEngine::class)->computeAndApply([
            'home_member_user_ids' => $homeUserIds,
            'away_member_user_ids' => $awayUserIds,
            'home_team_id' => (int) $match->home_team_id,
            'away_team_id' => (int) $match->away_team_id,
            'home_score' => (int) $stage->stage_score_a,
            'away_score' => (int) $stage->stage_score_b,
            'winner_team_id' => $stage->winner_team_id,
            'match_id' => (int) $match->id,
            'match_stage_id' => (int) $stage->id,
            'sport_id' => $sportId,
        ]);
    }

    /**
     * Phase 4: Sửa kết quả 1 stage đã completed. Reverse rating cũ, cập nhật stage, recompute.
     *
     * Flow:
     *  1. lockForUpdate match + stage.
     *  2. engine.reverse($matchId, $stageId) undo rating cũ.
     *  3. update stage với payload mới (validate giống upsertStages).
     *  4. Re-tính rating nếu stage.status vẫn completed.
     *
     * Chỉ được sửa stage khi match.status chưa COMPLETED tổng. Sau khi tất cả stage
     * completed thì match auto COMPLETED; revision ở đây xử lý được cả khi đó.
     *
     * @param array $newPayload ['cumulative_score_a', 'cumulative_score_b', 'members'?]
     */
    public function reviseStage(Matches $match, int $stageNo, array $newPayload, int $actorUserId): MatchStage
    {
        $this->loadMatchContext($match);

        return DB::transaction(function () use ($match, $stageNo, $newPayload) {
            $lockedMatch = Matches::lockForUpdate()->find($match->id);
            $stage = MatchStage::where('match_id', $lockedMatch->id)
                ->where('stage_no', $stageNo)
                ->lockForUpdate()
                ->firstOrFail();

            // Reverse rating cũ của stage này (nếu có)
            if (VnduprHistory::where('match_stage_id', $stage->id)->exists()) {
                app(VnduprRatingEngine::class)->reverse($lockedMatch->id, $stage->id);
            }

            // Validate payload mới (tái sử dụng logic upsert)
            $cumA = (int) ($newPayload['cumulative_score_a'] ?? 0);
            $cumB = (int) ($newPayload['cumulative_score_b'] ?? 0);
            if ($cumA < 0 || $cumB < 0) {
                throw ValidationException::withMessages([
                    'cumulative_score_a' => ['Điểm lũy kế phải ≥ 0.'],
                ]);
            }
            $stagePoints = $this->resolveStagePoints($lockedMatch);
            $target = (int) $stagePoints[$stage->stage_no - 1];
            if ($cumA > $target || $cumB > $target) {
                throw ValidationException::withMessages([
                    'cumulative_score_a' => ["Vượt mốc chặng {$stage->stage_no} ({$target})."],
                ]);
            }

            // Tính lại stage_score từ cumulative hiện tại của các stage trước đó
            $prev = MatchStage::where('match_id', $lockedMatch->id)
                ->where('stage_no', '<', $stage->stage_no)
                ->orderByDesc('stage_no')
                ->first();
            $prevCumA = $prev ? (int) $prev->cumulative_score_a : 0;
            $prevCumB = $prev ? (int) $prev->cumulative_score_b : 0;
            $stageScoreA = $cumA - $prevCumA;
            $stageScoreB = $cumB - $prevCumB;
            if ($stageScoreA < 0 || $stageScoreB < 0) {
                throw ValidationException::withMessages([
                    'cumulative_score_a' => ['Điểm lũy kế nhỏ hơn chặng trước.'],
                ]);
            }
            if ($cumA === $target && $cumB === $target) {
                throw ValidationException::withMessages([
                    'cumulative_score_a' => ['Cả hai đội cùng chạm mốc — không hợp lệ.'],
                ]);
            }

            $reached = ($cumA === $target) || ($cumB === $target);
            $stageWinner = $reached
                ? ($cumA > $cumB ? $lockedMatch->home_team_id : $lockedMatch->away_team_id)
                : null;

            $stage->update([
                'cumulative_score_a' => $cumA,
                'cumulative_score_b' => $cumB,
                'stage_score_a' => $stageScoreA,
                'stage_score_b' => $stageScoreB,
                'status' => $reached ? MatchStage::STATUS_COMPLETED : MatchStage::STATUS_PENDING,
                'winner_team_id' => $stageWinner,
                'completed_at' => $reached ? ($stage->completed_at ?? now()) : null,
            ]);

            // Nếu payload có members thì re-sync
            if (array_key_exists('members', $newPayload)) {
                $this->syncStageMembers($stage, $newPayload['members'], $lockedMatch);
            }

            // Tính lại rating nếu stage completed
            $this->applyStageRatingIfReady($stage->fresh(), $lockedMatch);

            // Recompute match completion + re-evaluate winner
            $this->maybeDecideMatchCompletion($lockedMatch);

            // Đồng bộ kết quả trận rally sang MatchResult
            $this->syncToMatchResult($lockedMatch);

            return $stage->fresh();
        });
    }

    /**
     * Nếu TẤT CẢ stages đã hoàn thành → set match.status=completed, winner_id.
     * Đánh won_match cho MatchResult để ranking/VNDUPR có thể chạy.
     *
     * Quy tắc: chỉ complete khi số stage đã ghi bằng đúng số stage_points dự kiến
     * VÀ tất cả chúng đều status=completed. Nếu thiếu stage → vẫn để pending.
     */
    public function maybeDecideMatchCompletion(Matches $match): void
    {
        $expectedStages = $this->resolveStagePoints($match);
        $stages = MatchStage::where('match_id', $match->id)->orderBy('stage_no')->get();
        if ($stages->isEmpty() || $stages->count() !== count($expectedStages)) {
            return;
        }

        foreach ($stages as $s) {
            if (!$s->isCompleted()) {
                return;
            }
        }

        $last = $stages->last();
        $winnerId = $last->cumulative_score_a > $last->cumulative_score_b
            ? $match->home_team_id
            : $match->away_team_id;

        $match->status = Matches::STATUS_COMPLETED;
        $match->winner_id = $winnerId;
        $match->save();

        // Đồng bộ won_match và điểm lũy kế cho MatchResult theo winner
        $this->syncToMatchResult($match);

        // Cập nhật BXH + tự động đẩy đội vào vòng kế tiếp (vòng bảng -> knockout, bán kết -> chung kết / tranh hạng 3)
        app(MatchesController::class)->handleCompletedMatchAdvancement($match);

        TournamentMatchUpdated::dispatch($match);
    }
}
