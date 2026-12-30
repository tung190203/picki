<?php

namespace App\Http\Controllers\MiniTournamentV2;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MiniMatchController;
use App\Http\Controllers\MiniTournamentV2\Concerns\MiniTournamentV2Helpers;
use App\Http\Resources\MiniMatchResource;
use App\Models\MiniMatch;
use App\Models\MiniMatchResult;
use App\Models\MiniParticipant;
use App\Models\MiniTeam;
use App\Models\MiniTeamMember;
use App\Models\MiniTournament;
use App\Models\VnduprHistory;
use App\Services\MiniTournamentAuditService;
use App\Services\MiniTournamentUndoService;
use App\Services\RoundRobinSchedulerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class MiniMatchV2Controller extends Controller
{
    use MiniTournamentV2Helpers;

    public function __construct(
        protected MiniTournamentAuditService $audit,
        protected MiniTournamentUndoService $undoService,
        protected RoundRobinSchedulerService $scheduler
    ) {}

    /**
     * POST /api/mini-matches/{matchId}/score
     * Lưu tạm (draft) hoặc Xác nhận (confirm) — nhận MỌI tỉ số (kể cả hoà, chưa tới mốc, vượt trần).
     * Optimistic locking qua match_version: trả 409 VERSION_CONFLICT kèm current_match nếu lệch.
     */
    public function score(Request $request, int $matchId)
    {
        $match = MiniMatch::with(['miniTournament', 'team1.members', 'team2.members', 'results'])
            ->find($matchId);

        if (!$match || !$match->miniTournament) {
            return ResponseHelper::error('Trận đấu không tồn tại', 404);
        }

        $tournament = $match->miniTournament;
        $actorId = (int) $request->user()->id;

        if (!$this->canScoreMatch($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền nhập điểm trận đấu này', 403);
        }

        $validated = $request->validate([
            'mode' => 'sometimes|string|in:draft,confirm',
            'action' => 'sometimes|string|in:draft,confirm',
            'sets' => 'required|array|min:1',
            'sets.*.set_number' => 'required|integer|min:1|max:15',
            'sets.*.team1_score' => 'required|integer|min:0|max:999',
            'sets.*.team2_score' => 'required|integer|min:0|max:999',
            'match_version' => 'sometimes|nullable|integer|min:1',
            'version' => 'sometimes|nullable|integer|min:1',
            'force_overwrite' => 'sometimes|boolean',
            'note' => 'sometimes|nullable|string|max:500',
            'disable_scoring' => 'sometimes|boolean',
        ]);

        $mode = $validated['mode'] ?? $validated['action'] ?? null;
        if (!$mode) {
            return ResponseHelper::error('Thiếu trường mode hoặc action (draft | confirm)', 422);
        }

        // Trọng tài (referee) chỉ được chấm điểm nháp (draft), KHÔNG được xác nhận trận (confirm)
        if ($mode === 'confirm' && !$this->canConfirmScore($tournament, $actorId)) {
            return ResponseHelper::error('Trọng tài chỉ được chấm điểm tạm, không có quyền xác nhận trận đấu', 403);
        }

        $clientVersion = isset($validated['match_version'])
            ? (int) $validated['match_version']
            : (isset($validated['version']) ? (int) $validated['version'] : null);
        $forceOverwrite = (bool) ($validated['force_overwrite'] ?? false);
        $currentVersion = (int) ($match->match_version ?? 1);

        if ($clientVersion !== null && $clientVersion < $currentVersion && !$forceOverwrite) {
            return response()->json([
                'status' => false,
                'error_code' => 'VERSION_CONFLICT',
                'message' => 'Trận đấu vừa được người khác cập nhật. Vui lòng chọn giữ bản mới hoặc ghi đè.',
                'data' => [
                    'current_version' => $currentVersion,
                    'current_match' => new MiniMatchResource($match->fresh()->loadFullRelations()),
                ],
            ], 409, [], JSON_UNESCAPED_UNICODE);
        }

        $wasCompleted = $match->status === MiniMatch::STATUS_COMPLETED;
        $previousResultsSnapshot = $match->results->map(fn ($r) => $r->only([
            'team_id', 'set_number', 'score', 'won_set', 'status',
        ]))->values()->all();
        $before = [
            'status' => $match->status,
            'team_1_score' => $match->team_1_score,
            'team_2_score' => $match->team_2_score,
            'team_win_id' => $match->team_win_id,
            'participant_win_id' => $match->participant_win_id,
            'team1_confirm' => (bool) $match->team1_confirm,
            'team2_confirm' => (bool) $match->team2_confirm,
            'match_version' => $currentVersion,
        ];

        $sets = $validated['sets'];

        DB::transaction(function () use ($match, $tournament, $sets, $mode, $actorId, $wasCompleted, $before, $currentVersion, $validated) {
            MiniMatchResult::where('mini_match_id', $match->id)->delete();

            $s1Sets = 0;
            $s2Sets = 0;
            $t1Total = 0;
            $t2Total = 0;

            $resultStatus = $mode === 'confirm'
                ? MiniMatchResult::STATUS_APPROVED
                : MiniMatchResult::STATUS_PENDING;

            foreach ($sets as $set) {
                $setNumber = (int) $set['set_number'];
                $score1 = (int) $set['team1_score'];
                $score2 = (int) $set['team2_score'];
                $t1Total += $score1;
                $t2Total += $score2;

                $team1Won = $score1 > $score2;
                $team2Won = $score2 > $score1;
                if ($team1Won) {
                    $s1Sets++;
                } elseif ($team2Won) {
                    $s2Sets++;
                }

                if ($match->team1_id) {
                    MiniMatchResult::create([
                        'mini_match_id' => $match->id,
                        'team_id' => $match->team1_id,
                        'set_number' => $setNumber,
                        'score' => $score1,
                        'won_set' => $team1Won ? 1 : 0,
                        'status' => $resultStatus,
                    ]);
                }

                if ($match->team2_id) {
                    MiniMatchResult::create([
                        'mini_match_id' => $match->id,
                        'team_id' => $match->team2_id,
                        'set_number' => $setNumber,
                        'score' => $score2,
                        'won_set' => $team2Won ? 1 : 0,
                        'status' => $resultStatus,
                    ]);
                }
            }

            $update = [
                'team_1_score' => $t1Total,
                'team_2_score' => $t2Total,
                'match_version' => $currentVersion + 1,
            ];

            if (array_key_exists('note', $validated)) {
                $update['note'] = $validated['note'];
            }
            if (array_key_exists('disable_scoring', $validated)) {
                $update['disable_scoring'] = (bool) $validated['disable_scoring'];
            }

            if ($mode === 'confirm') {
                $teamWinId = null;
                $participantWinId = null;
                if ($s1Sets > $s2Sets) {
                    $teamWinId = $match->team1_id;
                    $participantWinId = $match->participant1_id;
                } elseif ($s2Sets > $s1Sets) {
                    $teamWinId = $match->team2_id;
                    $participantWinId = $match->participant2_id;
                }
                // Hoà ($s1Sets === $s2Sets): team_win_id = null, participant_win_id = null, vẫn là STATUS_COMPLETED

                $update['status'] = MiniMatch::STATUS_COMPLETED;
                $update['team_win_id'] = $teamWinId;
                $update['participant_win_id'] = $participantWinId;
                $update['team1_confirm'] = true;
                $update['team2_confirm'] = true;
                $update['score_reported_by'] = null;
                $update['score_reported_at'] = null;
                $update['score_report_note'] = null;

                // Tự động chuyển kèo sang playing nếu đang ở published
                if (in_array($tournament->lifecycle_status, [MiniTournament::LIFECYCLE_PUBLISHED, MiniTournament::LIFECYCLE_DRAFT], true)) {
                    $tournament->update([
                        'lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING,
                        'status' => MiniTournament::STATUS_OPEN,
                        'started_at_actual' => $tournament->started_at_actual ?? now(),
                        'is_session_started' => true,
                        'session_status' => MiniTournament::SESSION_STATUS_ONGOING,
                    ]);
                }
            } else {
                if (!$wasCompleted) {
                    $update['status'] = MiniMatch::STATUS_GOING_ON;
                }
            }

            $match->update($update);

            $auditAction = $mode === 'confirm'
                ? ($wasCompleted ? 'match_edited' : 'match_confirmed')
                : 'match_scored';

            $this->audit->record(
                $tournament->id,
                $actorId,
                $auditAction,
                'mini_match',
                $match->id,
                $before,
                [
                    'mode' => $mode,
                    'status' => $match->status,
                    'team_1_score' => $t1Total,
                    'team_2_score' => $t2Total,
                    'team_win_id' => $match->team_win_id,
                    'match_version' => $match->match_version,
                ]
            );
        });

        // Tính điểm trình VN-DUPR & đếm trận thống nhất với luồng confirm-result cũ (idempotent qua VnduprHistory)
        if ($mode === 'confirm' && !$wasCompleted && !VnduprHistory::where('mini_match_id', $match->id)->exists()) {
            $freshMatch = $match->fresh()->load(['miniTournament', 'team1.members.user', 'team2.members.user', 'results']);
            if ($freshMatch && $freshMatch->team1 && $freshMatch->team2) {
                app(MiniMatchController::class)->processMatchCompletion(
                    $freshMatch,
                    $tournament->sport_id,
                    (bool) $freshMatch->disable_scoring
                );
            }
        }

        $leaderboard = $mode === 'confirm'
            ? $this->scheduler->calculateLeaderboard($tournament->id)
            : null;

        $undoToken = null;
        if ($mode === 'confirm') {
            $undoToken = $this->undoService->createToken($tournament->id, $actorId, 'score_confirm', [
                'match_id' => $match->id,
                'before_match' => $before,
                'before_results' => $previousResultsSnapshot,
            ]);
        }

        $this->broadcastTournamentUpdated($tournament->id, ['matches'], $match->id);

        return ResponseHelper::success([
            'match' => new MiniMatchResource($match->fresh()->loadFullRelations()),
            'match_version' => $match->fresh()->match_version,
            'is_draw' => $mode === 'confirm' && $match->fresh()->team_win_id === null && $match->fresh()->participant_win_id === null,
            'leaderboard' => $leaderboard,
            'undo_token' => $undoToken,
            'undo_ttl_seconds' => $undoToken ? MiniTournamentUndoService::TTL_SECONDS : null,
        ], $mode === 'confirm' ? 'Xác nhận tỉ số thành công' : 'Lưu tạm tỉ số thành công');
    }

    /**
     * POST /api/mini-matches/{matchId}/report-score
     * Người chơi bấm "Báo sai điểm" -> chuyển trận về waiting_confirm + thông báo chủ kèo.
     */
    public function reportScore(Request $request, int $matchId)
    {
        $match = MiniMatch::with('miniTournament.creator')->find($matchId);
        if (!$match || !$match->miniTournament) {
            return ResponseHelper::error('Trận đấu không tồn tại', 404);
        }

        $tournament = $match->miniTournament;
        $actorId = (int) $request->user()->id;

        $isParticipant = $tournament->participants()
            ->where('user_id', $actorId)
            ->where('is_confirmed', true)
            ->exists();

        if (!$isParticipant && !$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền báo sai điểm trận này', 403);
        }

        $validated = $request->validate([
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        $before = ['status' => $match->status];
        $match->update([
            'status' => MiniMatch::STATUS_WAITING_CONFIRM,
            'score_reported_by' => $actorId,
            'score_reported_at' => now(),
            'score_report_note' => $validated['note'] ?? null,
            'match_version' => ((int) ($match->match_version ?? 1)) + 1,
        ]);

        $this->audit->record(
            $tournament->id,
            $actorId,
            'match_reported',
            'mini_match',
            $match->id,
            $before,
            ['status' => MiniMatch::STATUS_WAITING_CONFIRM, 'note' => $validated['note'] ?? null]
        );

        if ($tournament->creator) {
            $this->notifyUsersExceptActor(
                [$tournament->creator],
                $actorId,
                'mini_match_score_reported',
                'Có người báo sai điểm trận đấu',
                "Trận #{$match->id} ở kèo {$tournament->name} vừa được báo sai điểm.",
                ['mini_tournament_id' => $tournament->id, 'mini_match_id' => $match->id]
            );
        }

        $this->broadcastTournamentUpdated($tournament->id, ['matches'], $match->id);

        return ResponseHelper::success([
            'match' => new MiniMatchResource($match->fresh()->loadFullRelations()),
        ], 'Đã gửi báo sai điểm cho chủ kèo');
    }

    /**
     * POST /api/mini-matches/{matchId}/swap-player
     * Đổi 1 người trong trận (chỉ đổi trong trận đó, không ảnh hưởng trận khác).
     */
    public function swapPlayer(Request $request, int $matchId)
    {
        $match = MiniMatch::with(['miniTournament', 'team1.members', 'team2.members'])->find($matchId);
        if (!$match || !$match->miniTournament) {
            return ResponseHelper::error('Trận đấu không tồn tại', 404);
        }

        $tournament = $match->miniTournament;
        $actorId = (int) $request->user()->id;

        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền đổi người trong trận đấu', 403);
        }

        $validated = $request->validate([
            'old_participant_id' => 'required|integer',
            'new_participant_id' => 'required|integer|different:old_participant_id',
        ]);

        $oldP = MiniParticipant::where('mini_tournament_id', $tournament->id)->find($validated['old_participant_id']);
        $newP = MiniParticipant::where('mini_tournament_id', $tournament->id)->find($validated['new_participant_id']);

        if (!$oldP || !$newP) {
            return ResponseHelper::error('Người chơi không thuộc kèo đấu này', 404);
        }

        $swapped = false;

        DB::transaction(function () use ($match, $oldP, $newP, &$swapped) {
            // Singles direct participant columns
            if ((int) $match->participant1_id === (int) $oldP->id) {
                $match->participant1_id = $newP->id;
                $swapped = true;
            } elseif ((int) $match->participant2_id === (int) $oldP->id) {
                $match->participant2_id = $newP->id;
                $swapped = true;
            }

            // Team members (clone team if shared across multiple matches)
            foreach (['team1', 'team2'] as $slot) {
                $teamIdCol = $slot . '_id';
                /** @var MiniTeam|null $team */
                $team = $match->$slot;
                if (!$team) {
                    continue;
                }

                $targetMember = $team->members->first(function (MiniTeamMember $m) use ($oldP) {
                    if ($oldP->user_id !== null && $m->user_id !== null) {
                        return (int) $m->user_id === (int) $oldP->user_id;
                    }

                    return $oldP->is_guest && $m->is_guest && $m->guest_name === $oldP->guest_name;
                });

                if (!$targetMember) {
                    continue;
                }

                $sharedCount = MiniMatch::where('mini_tournament_id', $match->mini_tournament_id)
                    ->where(function ($q) use ($team) {
                        $q->where('team1_id', $team->id)->orWhere('team2_id', $team->id);
                    })
                    ->count();

                if ($sharedCount > 1) {
                    // Clone team riêng cho trận này để không ảnh hưởng trận khác
                    $clonedTeam = MiniTeam::create([
                        'name' => $team->name,
                        'mini_tournament_id' => $team->mini_tournament_id,
                    ]);
                    foreach ($team->members as $m) {
                        if ($m->id === $targetMember->id) {
                            MiniTeamMember::create([
                                'mini_team_id' => $clonedTeam->id,
                                'user_id' => $newP->user_id,
                                'is_guest' => (bool) $newP->is_guest,
                                'guest_name' => $newP->guest_name,
                                'guest_avatar' => $newP->guest_avatar,
                            ]);
                        } else {
                            MiniTeamMember::create([
                                'mini_team_id' => $clonedTeam->id,
                                'user_id' => $m->user_id,
                                'is_guest' => (bool) $m->is_guest,
                                'guest_name' => $m->guest_name,
                                'guest_avatar' => $m->guest_avatar,
                            ]);
                        }
                    }
                    $match->$teamIdCol = $clonedTeam->id;
                } else {
                    $targetMember->update([
                        'user_id' => $newP->user_id,
                        'is_guest' => (bool) $newP->is_guest,
                        'guest_name' => $newP->guest_name,
                        'guest_avatar' => $newP->guest_avatar,
                    ]);
                }

                $swapped = true;
            }

            if ($swapped) {
                $match->match_version = ((int) ($match->match_version ?? 1)) + 1;
                $match->save();
            }
        });

        if (!$swapped) {
            return ResponseHelper::error('Người chơi cần đổi không có mặt trong trận đấu này', 422);
        }

        return ResponseHelper::success([
            'match' => new MiniMatchResource($match->fresh()->loadFullRelations()),
        ], 'Đổi người trong trận thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/matches/batch-cancel
     * Huỷ nhiều trận chưa xác nhận (SoftDelete + trả undo_token).
     */
    public function batchCancel(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền huỷ trận đấu', 403);
        }

        $validated = $request->validate([
            'match_ids' => 'required|array|min:1',
            'match_ids.*' => 'integer',
        ]);

        $matches = MiniMatch::where('mini_tournament_id', $tournament->id)
            ->whereIn('id', $validated['match_ids'])
            ->get();

        $cancelledIds = [];
        $skipped = [];

        DB::transaction(function () use ($matches, &$cancelledIds, &$skipped) {
            foreach ($matches as $match) {
                if ($match->status === MiniMatch::STATUS_COMPLETED) {
                    $skipped[] = ['id' => $match->id, 'reason' => 'Trận đã xác nhận điểm không thể huỷ'];

                    continue;
                }
                $match->delete();
                $cancelledIds[] = $match->id;
            }
        });

        $undoToken = !empty($cancelledIds)
            ? $this->undoService->createToken($tournament->id, $actorId, 'batch_cancel_matches', [
                'cancelled_match_ids' => $cancelledIds,
            ])
            : null;

        return ResponseHelper::success([
            'cancelled_ids' => $cancelledIds,
            'skipped' => $skipped,
            'undo_token' => $undoToken,
            'undo_ttl_seconds' => $undoToken ? MiniTournamentUndoService::TTL_SECONDS : null,
        ], 'Đã huỷ các trận chưa xác nhận');
    }

    /**
     * POST /api/mini-tournaments/{id}/matches/undo
     * Hoàn tác huỷ trận hoặc xếp lại lịch trong cửa sổ TTL.
     */
    public function undo(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền hoàn tác thao tác trận đấu', 403);
        }

        $validated = $request->validate([
            'undo_token' => 'required|string',
        ]);

        $record = $this->undoService->consumeToken($tournament->id, $validated['undo_token']);
        if (!$record) {
            return ResponseHelper::error('Mã hoàn tác đã hết hạn hoặc không hợp lệ', 410);
        }

        $action = $record['action'] ?? '';
        $payload = $record['payload'] ?? [];
        $restoredIds = [];

        DB::transaction(function () use ($tournament, $action, $payload, &$restoredIds) {
            if ($action === 'batch_cancel_matches') {
                $ids = $payload['cancelled_match_ids'] ?? [];
                $matches = MiniMatch::withTrashed()
                    ->where('mini_tournament_id', $tournament->id)
                    ->whereIn('id', $ids)
                    ->get();
                foreach ($matches as $m) {
                    if ($m->trashed()) {
                        $m->restore();
                    }
                    $restoredIds[] = $m->id;
                }
            } elseif ($action === 'reschedule_remaining') {
                $newIds = $payload['created_match_ids'] ?? [];
                if (!empty($newIds)) {
                    MiniMatch::where('mini_tournament_id', $tournament->id)
                        ->whereIn('id', $newIds)
                        ->forceDelete();
                }
                $oldIds = $payload['deleted_match_ids'] ?? [];
                $oldMatches = MiniMatch::withTrashed()
                    ->where('mini_tournament_id', $tournament->id)
                    ->whereIn('id', $oldIds)
                    ->get();
                foreach ($oldMatches as $m) {
                    if ($m->trashed()) {
                        $m->restore();
                    }
                    $restoredIds[] = $m->id;
                }
            } elseif ($action === 'score_confirm') {
                $mId = (int) ($payload['match_id'] ?? 0);
                $m = MiniMatch::where('mini_tournament_id', $tournament->id)->find($mId);
                if ($m) {
                    $beforeMatch = $payload['before_match'] ?? [];
                    $m->update([
                        'status' => $beforeMatch['status'] ?? MiniMatch::STATUS_PENDING,
                        'team_1_score' => $beforeMatch['team_1_score'] ?? null,
                        'team_2_score' => $beforeMatch['team_2_score'] ?? null,
                        'team_win_id' => $beforeMatch['team_win_id'] ?? null,
                        'participant_win_id' => $beforeMatch['participant_win_id'] ?? null,
                        'team1_confirm' => (bool) ($beforeMatch['team1_confirm'] ?? false),
                        'team2_confirm' => (bool) ($beforeMatch['team2_confirm'] ?? false),
                        'match_version' => ((int) ($m->match_version ?? 1)) + 1,
                    ]);
                    MiniMatchResult::where('mini_match_id', $m->id)->delete();
                    foreach ($payload['before_results'] ?? [] as $r) {
                        MiniMatchResult::create(array_merge($r, ['mini_match_id' => $m->id]));
                    }
                    $restoredIds[] = $m->id;
                }
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, ['matches']);

        return ResponseHelper::success([
            'action' => $action,
            'restored_match_ids' => $restoredIds,
            'leaderboard' => $action === 'score_confirm' ? $this->scheduler->calculateLeaderboard($tournament->id) : null,
        ], 'Hoàn tác trận đấu thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/reschedule-remaining
     * Giữ nguyên toàn bộ trận đã xác nhận, xếp lại các trận chưa đấu theo danh sách người đang có mặt & số sân mới.
     */
    public function rescheduleRemaining(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền xếp lại lịch đấu', 403);
        }

        $validated = $request->validate([
            'court_count' => 'sometimes|nullable|integer|min:1|max:50',
            'match_format' => 'sometimes|nullable|string|in:standard,partner_rotation,mixed_gender,rank_pairing',
            'groups' => 'sometimes|array',
            'excluded_participant_ids' => 'sometimes|array',
            'excluded_participant_ids.*' => 'integer',
        ]);

        if (isset($validated['court_count'])) {
            $tournament->scheduled_court_count = (int) $validated['court_count'];
        }
        if (isset($validated['match_format'])) {
            $tournament->match_format = $validated['match_format'];
        }
        $tournament->save();

        if (!empty($validated['groups'])) {
            foreach ($validated['groups'] as $pid => $grp) {
                if (in_array($grp, ['male', 'female', 'a', 'b'], true)) {
                    MiniParticipant::where('mini_tournament_id', $tournament->id)
                        ->where('id', (int) $pid)
                        ->update(['player_group' => $grp]);
                }
            }
        }

        $excludedIds = array_map('intval', $validated['excluded_participant_ids'] ?? []);

        $activeParticipants = $tournament->participants()
            ->with('user')
            ->where(function ($q) {
                $q->where('slot_status', MiniParticipant::SLOT_CONFIRMED)
                    ->orWhere('is_confirmed', true);
            })
            ->where('is_absent', false)
            ->whereNotIn('attendance_status', [
                MiniParticipant::ATTENDANCE_ABSENT,
                MiniParticipant::ATTENDANCE_LEFT_EARLY,
            ])
            ->when(!empty($excludedIds), fn ($q) => $q->whereNotIn('id', $excludedIds))
            ->get()
            ->keyBy('id');

        $deletedMatchIds = [];
        $createdMatchIds = [];
        $courtCount = max(1, (int) ($tournament->scheduled_court_count ?? 1));

        DB::transaction(function () use ($tournament, $activeParticipants, $courtCount, &$deletedMatchIds, &$createdMatchIds) {
            // Soft-delete toàn bộ trận chưa xác nhận; giữ nguyên trận đã completed
            $unplayed = MiniMatch::where('mini_tournament_id', $tournament->id)
                ->where('status', '!=', MiniMatch::STATUS_COMPLETED)
                ->get();

            foreach ($unplayed as $m) {
                $deletedMatchIds[] = $m->id;
                $m->delete();
            }

            $maxRound = (int) (MiniMatch::where('mini_tournament_id', $tournament->id)
                ->where('status', MiniMatch::STATUS_COMPLETED)
                ->max('round_number') ?? 0);

            $format = $tournament->match_format ?: MiniTournament::MATCH_FORMAT_PARTNER_ROTATION;
            $playerIds = $activeParticipants->keys()->values()->all();

            if (count($playerIds) < 4 || $format === MiniTournament::MATCH_FORMAT_STANDARD) {
                return;
            }

            $schedule = null;
            if ($format === MiniTournament::MATCH_FORMAT_PARTNER_ROTATION) {
                $schedule = $this->scheduler->generatePartnerRotationSchedule($playerIds, RoundRobinSchedulerService::MATCH_TYPE_DOUBLE);
            } elseif ($format === MiniTournament::MATCH_FORMAT_MIXED_GENDER) {
                $males = $activeParticipants->filter(fn ($p) => $p->player_group === 'male' || (int) $p->modify_gender === 1)->keys()->values()->all();
                $females = $activeParticipants->filter(fn ($p) => $p->player_group === 'female' || (int) $p->modify_gender === 2)->keys()->values()->all();
                if (count($males) >= 1 && count($females) >= 1) {
                    $schedule = $this->scheduler->generateMixedGenderSchedule($males, $females, RoundRobinSchedulerService::MATCH_TYPE_DOUBLE);
                }
            } elseif ($format === MiniTournament::MATCH_FORMAT_RANK_PAIRING) {
                $groupA = $activeParticipants->filter(fn ($p) => $p->player_group === 'a')->keys()->values()->all();
                $groupB = $activeParticipants->filter(fn ($p) => $p->player_group === 'b')->keys()->values()->all();
                if (count($groupA) >= 1 && count($groupB) >= 1) {
                    $schedule = $this->scheduler->generateRankPairingSchedule($groupA, $groupB, RoundRobinSchedulerService::MATCH_TYPE_DOUBLE);
                }
            }

            if (!$schedule || empty($schedule['rounds'])) {
                return;
            }

            foreach ($schedule['rounds'] as $roundIdx => $roundData) {
                $roundNumber = $maxRound + $roundIdx + 1;
                $matchesInRound = $roundData['matches'] ?? [];
                foreach ($matchesInRound as $matchIdx => $mData) {
                    if (!empty($mData['is_bye'])) {
                        continue;
                    }
                    $t1Pids = $mData['team1'] ?? [];
                    $t2Pids = $mData['team2'] ?? [];
                    if (empty($t1Pids) || empty($t2Pids)) {
                        continue;
                    }

                    $team1 = $this->createTeamFromParticipants($tournament->id, $t1Pids, $activeParticipants);
                    $team2 = $this->createTeamFromParticipants($tournament->id, $t2Pids, $activeParticipants);

                    $created = MiniMatch::create([
                        'mini_tournament_id' => $tournament->id,
                        'team1_id' => $team1->id,
                        'team2_id' => $team2->id,
                        'status' => MiniMatch::STATUS_PENDING,
                        'round_number' => $roundNumber,
                        'court_number' => ($matchIdx % $courtCount) + 1,
                        'is_bye' => false,
                        'match_version' => 1,
                    ]);
                    $createdMatchIds[] = $created->id;
                }
            }
        });

        $undoToken = $this->undoService->createToken($tournament->id, $actorId, 'reschedule_remaining', [
            'deleted_match_ids' => $deletedMatchIds,
            'created_match_ids' => $createdMatchIds,
        ]);

        $this->broadcastTournamentUpdated($tournament->id, ['matches']);

        return ResponseHelper::success([
            'deleted_unplayed_count' => count($deletedMatchIds),
            'created_match_count' => count($createdMatchIds),
            'created_match_ids' => $createdMatchIds,
            'undo_token' => $undoToken,
            'undo_ttl_seconds' => MiniTournamentUndoService::TTL_SECONDS,
        ], 'Đã xếp lại các trận chưa đấu');
    }

    /**
     * POST /api/mini-tournaments/{id}/schedule/preview
     * Màn 5: Xem trước lịch (số vòng, số trận, ước tính thời gian) tính ở server để App & Web khớp nhau.
     */
    public function schedulePreview(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $validated = $request->validate([
            'match_format' => 'sometimes|string|in:standard,partner_rotation,mixed_gender,rank_pairing',
            'excluded_participant_ids' => 'sometimes|array',
            'excluded_participant_ids.*' => 'integer',
            'groups' => 'sometimes|array',
            'minutes_per_match' => 'sometimes|integer|min:5|max:60',
        ]);

        $format = $validated['match_format'] ?? $tournament->match_format ?? MiniTournament::MATCH_FORMAT_PARTNER_ROTATION;
        $excluded = $validated['excluded_participant_ids'] ?? [];
        $groupsMap = $validated['groups'] ?? [];
        $minutesPerMatch = (int) ($validated['minutes_per_match'] ?? 15);

        $participants = $tournament->participants()
            ->where(function ($q) {
                $q->where('slot_status', MiniParticipant::SLOT_CONFIRMED)
                    ->orWhere('is_confirmed', true);
            })
            ->where('is_absent', false)
            ->when(!empty($excluded), fn ($q) => $q->whereNotIn('id', $excluded))
            ->get();

        $playerCount = $participants->count();

        if ($format === MiniTournament::MATCH_FORMAT_STANDARD) {
            return ResponseHelper::success([
                'format' => $format,
                'player_count' => $playerCount,
                'rounds_count' => 0,
                'matches_count' => 0,
                'estimated_minutes' => 0,
            ], 'Xem trước lịch thành công');
        }

        $roundsCount = 0;
        $matchesCount = 0;

        try {
            if ($format === MiniTournament::MATCH_FORMAT_PARTNER_ROTATION && $playerCount >= 4) {
                $res = $this->scheduler->generatePartnerRotationSchedule($participants->pluck('id')->all(), RoundRobinSchedulerService::MATCH_TYPE_DOUBLE);
                $roundsCount = count($res['rounds'] ?? []);
                foreach ($res['rounds'] ?? [] as $r) {
                    $matchesCount += collect($r['matches'] ?? [])->where('is_bye', false)->count();
                }
            } elseif ($format === MiniTournament::MATCH_FORMAT_MIXED_GENDER) {
                $males = $participants->filter(fn ($p) => ($groupsMap[$p->id] ?? $p->player_group) === 'male' || (int) $p->modify_gender === 1)->pluck('id')->all();
                $females = $participants->filter(fn ($p) => ($groupsMap[$p->id] ?? $p->player_group) === 'female' || (int) $p->modify_gender === 2)->pluck('id')->all();
                if (count($males) >= 1 && count($females) >= 1) {
                    $res = $this->scheduler->generateMixedGenderSchedule($males, $females, RoundRobinSchedulerService::MATCH_TYPE_DOUBLE);
                    $roundsCount = count($res['rounds'] ?? []);
                    foreach ($res['rounds'] ?? [] as $r) {
                        $matchesCount += collect($r['matches'] ?? [])->where('is_bye', false)->count();
                    }
                }
            } elseif ($format === MiniTournament::MATCH_FORMAT_RANK_PAIRING) {
                $groupA = $participants->filter(fn ($p) => ($groupsMap[$p->id] ?? $p->player_group) === 'a')->pluck('id')->all();
                $groupB = $participants->filter(fn ($p) => ($groupsMap[$p->id] ?? $p->player_group) === 'b')->pluck('id')->all();
                if (count($groupA) >= 1 && count($groupB) >= 1) {
                    $res = $this->scheduler->generateRankPairingSchedule($groupA, $groupB, RoundRobinSchedulerService::MATCH_TYPE_DOUBLE);
                    $roundsCount = count($res['rounds'] ?? []);
                    foreach ($res['rounds'] ?? [] as $r) {
                        $matchesCount += collect($r['matches'] ?? [])->where('is_bye', false)->count();
                    }
                }
            }
        } catch (Throwable $e) {
            return ResponseHelper::error($e->getMessage(), 422);
        }

        return ResponseHelper::success([
            'format' => $format,
            'player_count' => $playerCount,
            'rounds_count' => $roundsCount,
            'matches_count' => $matchesCount,
            'estimated_minutes' => $roundsCount * $minutesPerMatch,
        ], 'Xem trước lịch thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/matches/save-v2
     * Tạo mới hoặc cập nhật trận đấu dùng participant_id (hỗ trợ cả khách không có user_id),
     * kèm note, disable_scoring, version và sets.
     */
    public function saveMatch(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canScoreMatch($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền tạo/sửa trận đấu', 403);
        }

        $validated = $request->validate([
            'match_id' => 'sometimes|nullable|integer',
            'team1' => 'required|array|min:1|max:2',
            'team1.*' => 'integer',
            'team2' => 'required|array|min:1|max:2',
            'team2.*' => 'integer',
            'round_number' => 'sometimes|nullable|integer|min:1',
            'court_number' => 'sometimes|nullable|integer|min:1|max:50',
            'note' => 'sometimes|nullable|string|max:500',
            'disable_scoring' => 'sometimes|boolean',
            'action' => 'sometimes|string|in:draft,confirm',
            'version' => 'sometimes|nullable|integer|min:1',
            'force_overwrite' => 'sometimes|boolean',
            'sets' => 'sometimes|array',
            'sets.*.set_number' => 'required_with:sets|integer|min:1|max:15',
            'sets.*.team1_score' => 'required_with:sets|integer|min:0|max:999',
            'sets.*.team2_score' => 'required_with:sets|integer|min:0|max:999',
        ]);

        $allPids = array_values(array_unique(array_merge($validated['team1'], $validated['team2'])));
        $participantsById = MiniParticipant::with('user')
            ->where('mini_tournament_id', $tournament->id)
            ->whereIn('id', $allPids)
            ->get()
            ->keyBy('id');

        if ($participantsById->count() !== count($allPids)) {
            return ResponseHelper::error('Một hoặc nhiều người chơi không thuộc kèo đấu này', 422);
        }

        $match = null;
        if (!empty($validated['match_id'])) {
            $match = MiniMatch::where('mini_tournament_id', $tournament->id)->find($validated['match_id']);
            if (!$match) {
                return ResponseHelper::error('Trận đấu không tồn tại', 404);
            }
        }

        $match = DB::transaction(function () use ($tournament, $validated, $participantsById, $match) {
            $team1 = $this->createTeamFromParticipants($tournament->id, $validated['team1'], $participantsById);
            $team2 = $this->createTeamFromParticipants($tournament->id, $validated['team2'], $participantsById);

            if ($match) {
                $match->update([
                    'team1_id' => $team1->id,
                    'team2_id' => $team2->id,
                    'participant1_id' => count($validated['team1']) === 1 ? $validated['team1'][0] : null,
                    'participant2_id' => count($validated['team2']) === 1 ? $validated['team2'][0] : null,
                    'court_number' => array_key_exists('court_number', $validated) ? $validated['court_number'] : $match->court_number,
                    'note' => $validated['note'] ?? $match->note,
                    'disable_scoring' => array_key_exists('disable_scoring', $validated) ? (bool) $validated['disable_scoring'] : $match->disable_scoring,
                ]);
            } else {
                $match = MiniMatch::create([
                    'mini_tournament_id' => $tournament->id,
                    'team1_id' => $team1->id,
                    'team2_id' => $team2->id,
                    'participant1_id' => count($validated['team1']) === 1 ? $validated['team1'][0] : null,
                    'participant2_id' => count($validated['team2']) === 1 ? $validated['team2'][0] : null,
                    'status' => MiniMatch::STATUS_PENDING,
                    'round_number' => $validated['round_number'] ?? null,
                    'court_number' => $validated['court_number'] ?? null,
                    'note' => $validated['note'] ?? null,
                    'disable_scoring' => (bool) ($validated['disable_scoring'] ?? false),
                    'is_bye' => false,
                    'match_version' => 1,
                ]);
            }

            return $match;
        });

        // Nếu có kèm sets + action -> chấm điểm luôn qua score()
        if (!empty($validated['sets']) && !empty($validated['action'])) {
            $request->merge(['mode' => $validated['action']]);

            return $this->score($request, $match->id);
        }

        $this->broadcastTournamentUpdated($tournament->id, ['matches'], $match->id);

        return ResponseHelper::success([
            'match' => new MiniMatchResource($match->fresh()->loadFullRelations()),
            'match_version' => $match->fresh()->match_version,
        ], 'Lưu trận đấu thành công');
    }

    private function createTeamFromParticipants(int $tournamentId, array $pids, $participantsById): MiniTeam
    {
        $names = [];
        foreach ($pids as $pid) {
            $p = $participantsById->get($pid);
            if ($p) {
                $names[] = $this->participantDisplayName($p);
            }
        }

        $team = MiniTeam::create([
            'name' => implode(' & ', $names) ?: 'Team',
            'mini_tournament_id' => $tournamentId,
        ]);

        foreach ($pids as $pid) {
            $p = $participantsById->get($pid);
            if (!$p) {
                continue;
            }
            MiniTeamMember::create([
                'mini_team_id' => $team->id,
                'user_id' => $p->user_id,
                'is_guest' => (bool) $p->is_guest,
                'guest_name' => $p->guest_name,
                'guest_avatar' => $p->guest_avatar,
            ]);
        }

        return $team;
    }
}
