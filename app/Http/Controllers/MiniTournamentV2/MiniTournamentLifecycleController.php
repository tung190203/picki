<?php

namespace App\Http\Controllers\MiniTournamentV2;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MiniTournamentV2\Concerns\MiniTournamentV2Helpers;
use App\Http\Resources\MiniTournamentResource;
use App\Models\Club\ClubMember;
use App\Models\MiniMatch;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTournament;
use App\Models\MiniTournamentAuditLog;
use App\Models\MiniTournamentDuty;
use App\Models\MiniTournamentMessage;
use App\Models\MiniTournamentRefund;
use App\Models\User;
use App\Services\MiniTournamentAuditService;
use App\Services\RoundRobinSchedulerService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class MiniTournamentLifecycleController extends Controller
{
    use MiniTournamentV2Helpers;

    public function __construct(
        protected MiniTournamentAuditService $audit,
        protected RoundRobinSchedulerService $scheduler
    ) {}

    /**
     * PATCH /api/mini-tournaments/{id}/info
     * Sửa thông tin chung — KHÔNG BAO GIỜ chặn vì thiếu QR.
     */
    public function updateInfo(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền sửa thông tin kèo này', 403);
        }

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string|max:5000',
            'play_mode' => 'sometimes|integer|in:1,2,3',
            'format' => 'sometimes|integer|in:1,2,3,4,5',
            'allow_participant_add_friends' => 'sometimes|boolean',
            'creator_join' => 'sometimes|boolean',
            'start_time' => 'sometimes|date',
            'end_time' => 'sometimes|nullable|date',
            'duration' => 'sometimes|nullable|integer|min:15|max:1440',
            'competition_location_id' => 'sometimes|nullable|integer|exists:competition_locations,id',
            'max_players' => 'sometimes|integer|min:2|max:500',
            'is_private' => 'sometimes|boolean',
            'gender' => 'sometimes|integer|in:1,2,3',
            'min_rating' => 'sometimes|nullable|numeric|min:0|max:10',
            'max_rating' => 'sometimes|nullable|numeric|min:0|max:10',
            'apply_rule' => 'sometimes|boolean',
            'set_number' => 'sometimes|nullable|integer|min:1|max:7',
            'base_points' => 'sometimes|nullable|integer|min:1|max:99',
            'points_difference' => 'sometimes|nullable|integer|min:1|max:10',
            'max_points' => 'sometimes|nullable|integer|min:1|max:99',
            'allow_cancellation' => 'sometimes|boolean',
            'cancellation_duration' => 'sometimes|nullable|integer|min:0|max:10080',
            'zalo_link' => 'sometimes|nullable|string|max:500',
            'main_phone' => 'sometimes|nullable|string|max:30',
            'sub_phone' => 'sometimes|nullable|string|max:30',
            'recurring_schedule' => 'sometimes|nullable|array',
            'recurrence_end_date' => 'sometimes|nullable|date',
            'recurrence_count' => 'sometimes|nullable|integer|min:1|max:52',
            'edit_scope' => 'sometimes|string|in:this_occurrence,this_and_following,entire_series',
        ]);

        // Không cho giảm max_players xuống dưới số người đang có chỗ (confirmed)
        if (array_key_exists('max_players', $validated)) {
            $confirmedCount = $tournament->participants()
                ->where(function ($q) {
                    $q->where('slot_status', MiniParticipant::SLOT_CONFIRMED)
                        ->orWhere('is_confirmed', true);
                })
                ->count();

            if ((int) $validated['max_players'] < $confirmedCount) {
                return ResponseHelper::error(
                    "Không thể giảm số người tối đa xuống {$validated['max_players']} vì đã có {$confirmedCount} người có chỗ.",
                    422
                );
            }
        }

        $scope = $validated['edit_scope'] ?? 'this_occurrence';
        unset($validated['edit_scope'], $validated['recurrence_end_date'], $validated['recurrence_count']);

        $oldStart = $tournament->start_time?->toIso8601String();
        $oldLocationId = $tournament->competition_location_id;

        $targets = $this->resolveSeriesTargets($tournament, $scope);

        DB::transaction(function () use ($targets, $tournament, $validated, $scope, $actorId) {
            foreach ($targets as $target) {
                $payload = $validated;

                // Với buổi khác trong chuỗi, giữ ngày gốc và chỉ dịch giờ nếu đổi start_time
                if ($target->id !== $tournament->id && isset($payload['start_time']) && $tournament->start_time && $target->start_time) {
                    $newStart = Carbon::parse($payload['start_time']);
                    $shifted = $target->start_time->copy()->setTime($newStart->hour, $newStart->minute, $newStart->second);
                    $payload['start_time'] = $shifted;
                    if (isset($payload['duration'])) {
                        $payload['end_time'] = $shifted->copy()->addMinutes((int) $payload['duration']);
                    } elseif ($target->duration) {
                        $payload['end_time'] = $shifted->copy()->addMinutes((int) $target->duration);
                    }
                } elseif (isset($payload['start_time']) && !isset($payload['end_time'])) {
                    $duration = (int) ($payload['duration'] ?? $target->duration ?? 60);
                    $payload['end_time'] = Carbon::parse($payload['start_time'])->addMinutes($duration);
                }

                if ($scope === 'this_occurrence' && $target->recurrence_series_id) {
                    $payload['is_series_customized'] = true;
                }

                $before = $target->only(array_keys($payload));
                $target->update($payload);
                $after = $target->fresh()->only(array_keys($payload));

                if (($before['start_time'] ?? null) != ($after['start_time'] ?? null)) {
                    $this->audit->record($target->id, $actorId, 'time_changed', 'mini_tournament', $target->id, $before, $after);
                }
                if (($before['competition_location_id'] ?? null) != ($after['competition_location_id'] ?? null)) {
                    $this->audit->record($target->id, $actorId, 'location_changed', 'mini_tournament', $target->id, $before, $after);
                }
            }
        });

        $tournament->refresh();
        $timeChanged = array_key_exists('start_time', $validated) && $oldStart !== $tournament->start_time?->toIso8601String();
        $locationChanged = array_key_exists('competition_location_id', $validated) && (int) $oldLocationId !== (int) $tournament->competition_location_id;

        if ($timeChanged || $locationChanged) {
            $recipients = $tournament->participants()
                ->with('user')
                ->whereIn('slot_status', [
                    MiniParticipant::SLOT_CONFIRMED,
                    MiniParticipant::SLOT_WAITLIST,
                    MiniParticipant::SLOT_PENDING,
                ])
                ->get()
                ->pluck('user')
                ->filter();

            $this->notifyUsersExceptActor(
                $recipients,
                $actorId,
                'mini_tournament_schedule_changed',
                'Kèo đấu có thay đổi lịch/sân',
                "Kèo {$tournament->name} vừa cập nhật thời gian hoặc địa điểm.",
                [
                    'mini_tournament_id' => $tournament->id,
                    'old_start_time' => $oldStart,
                    'new_start_time' => $tournament->start_time?->toIso8601String(),
                    'old_location_id' => $oldLocationId,
                    'new_location_id' => $tournament->competition_location_id,
                ]
            );
        }

        $this->broadcastTournamentUpdated($tournament->id, ['tournament']);

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->loadFullRelations()),
            'updated_count' => $targets->count(),
        ], 'Cập nhật thông tin kèo thành công');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/fee
     * Lưu cấu hình tiền riêng — KHÔNG BAO GIỜ chặn vì thiếu QR.
     */
    public function updateFee(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền sửa cấu hình tiền của kèo này', 403);
        }

        $validated = $request->validate([
            'has_fee' => 'sometimes|boolean',
            'fee_amount' => 'sometimes|nullable|integer|min:0',
            'auto_split_fee' => 'sometimes|boolean',
            'use_club_fund' => 'sometimes|boolean',
            'included_in_club_fund' => 'sometimes|boolean',
            'fee_description' => 'sometimes|nullable|string|max:2000',
            'qr_code_url' => 'sometimes|nullable',
            'payment_account_id' => 'sometimes|nullable|integer',
            'use_cached_qr' => 'sometimes|boolean',
            'edit_scope' => 'sometimes|string|in:this_occurrence,this_and_following,entire_series',
        ]);

        $scope = $validated['edit_scope'] ?? 'this_occurrence';
        $useCachedQr = (bool) ($validated['use_cached_qr'] ?? false);
        unset($validated['edit_scope'], $validated['use_cached_qr']);

        if ($request->hasFile('qr_code_url')) {
            $path = $request->file('qr_code_url')->store('mini_tournaments/qr_codes', 'public');
            $validated['qr_code_url'] = $path;
        } elseif ($useCachedQr && empty($validated['qr_code_url'])) {
            $cachedQr = MiniTournament::where('created_by', $tournament->created_by)
                ->whereNotNull('qr_code_url')
                ->where('qr_code_url', '!=', '')
                ->latest('id')
                ->value('qr_code_url');
            if ($cachedQr) {
                $validated['qr_code_url'] = $cachedQr;
            }
        }

        $targets = $this->resolveSeriesTargets($tournament, $scope);

        DB::transaction(function () use ($targets, $validated, $actorId) {
            foreach ($targets as $target) {
                $before = $target->only(['has_fee', 'fee_amount', 'auto_split_fee', 'qr_code_url', 'use_club_fund', 'included_in_club_fund']);
                $target->update($validated);
                $after = $target->fresh()->only(['has_fee', 'fee_amount', 'auto_split_fee', 'qr_code_url', 'use_club_fund', 'included_in_club_fund']);

                // Nếu đổi mức phí cố định: cập nhật amount_due cho các khoản hiện tại nhưng GIỮ NGUYÊN amount_paid
                if (array_key_exists('fee_amount', $validated) && !$target->auto_split_fee) {
                    $newDue = $target->has_fee ? (int) ($validated['fee_amount'] ?? 0) : 0;
                    MiniParticipantPayment::where('mini_tournament_id', $target->id)
                        ->where('payment_method', '!=', MiniParticipantPayment::METHOD_EXEMPT)
                        ->update(['amount_due' => $newDue]);
                }

                if (($before['fee_amount'] ?? null) !== ($after['fee_amount'] ?? null) || ($before['has_fee'] ?? null) !== ($after['has_fee'] ?? null)) {
                    $this->audit->record($target->id, $actorId, 'fee_changed', 'mini_tournament', $target->id, $before, $after);
                }
                if (($before['qr_code_url'] ?? null) !== ($after['qr_code_url'] ?? null)) {
                    $this->audit->record($target->id, $actorId, 'qr_changed', 'mini_tournament', $target->id, $before, $after);
                }
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, ['tournament', 'money']);

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
            'updated_count' => $targets->count(),
        ], 'Cập nhật cấu hình tiền thành công');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/branding
     * Lưu ảnh bìa & nhận diện riêng.
     */
    public function updateBranding(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền sửa nhận diện kèo này', 403);
        }

        $validated = $request->validate([
            'mode' => 'sometimes|string|in:club,custom,none',
            'preset' => 'sometimes|nullable|string|max:50',
            'bg_color' => 'sometimes|nullable|string|max:30',
            'cover_url' => 'sometimes|nullable|string|max:1000',
            'cover_image' => 'sometimes|nullable|image|max:5120',
            'show_club_logo' => 'sometimes|boolean',
            'show_sponsors' => 'sometimes|boolean',
            'edit_scope' => 'sometimes|string|in:this_occurrence,this_and_following,entire_series',
        ]);

        $scope = $validated['edit_scope'] ?? 'this_occurrence';
        unset($validated['edit_scope']);

        $uploadedPath = null;
        if ($request->hasFile('cover_image')) {
            $uploadedPath = $request->file('cover_image')->store('mini_tournaments/posters', 'public');
        }

        $targets = $this->resolveSeriesTargets($tournament, $scope);

        DB::transaction(function () use ($targets, $validated, $uploadedPath) {
            foreach ($targets as $target) {
                $branding = is_array($target->branding) ? $target->branding : [];

                if ($uploadedPath !== null) {
                    $branding['cover_url'] = $uploadedPath;
                    $target->poster = $uploadedPath;
                } elseif (array_key_exists('cover_url', $validated)) {
                    $branding['cover_url'] = $validated['cover_url'];
                    $target->poster = $validated['cover_url'];
                }

                foreach (['mode', 'preset', 'bg_color', 'show_club_logo', 'show_sponsors'] as $field) {
                    if (array_key_exists($field, $validated)) {
                        $branding[$field] = $validated[$field];
                    }
                }

                $target->branding = $branding;
                $target->save();
            }
        });

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
            'branding' => $tournament->fresh()->branding,
            'updated_count' => $targets->count(),
        ], 'Cập nhật ảnh bìa & nhận diện thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/publish
     * Công bố kèo (draft -> published). Nếu là buổi đầu chuỗi thì công bố cả chuỗi.
     * KHÔNG BAO GIỜ chặn vì thiếu QR.
     */
    public function publish(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền công bố kèo này', 403);
        }

        if (in_array($tournament->lifecycle_status, [MiniTournament::LIFECYCLE_CLOSED, MiniTournament::LIFECYCLE_CANCELLED], true)) {
            return ResponseHelper::error('Không thể công bố kèo đã chốt hoặc đã huỷ', 422);
        }

        $publishedIds = [];

        DB::transaction(function () use ($tournament, $actorId, &$publishedIds) {
            $targets = collect([$tournament]);

            if ($tournament->recurrence_series_id) {
                $firstInSeries = MiniTournament::where('recurrence_series_id', $tournament->recurrence_series_id)
                    ->orderBy('start_time')
                    ->orderBy('id')
                    ->first();

                if ($firstInSeries && $firstInSeries->id === $tournament->id) {
                    $targets = MiniTournament::where('recurrence_series_id', $tournament->recurrence_series_id)
                        ->where(function ($q) {
                            $q->where('lifecycle_status', MiniTournament::LIFECYCLE_DRAFT)
                                ->orWhere('status', MiniTournament::STATUS_DRAFT);
                        })
                        ->get();
                }
            }

            foreach ($targets as $target) {
                $before = ['lifecycle_status' => $target->lifecycle_status, 'status' => $target->status];
                $target->update([
                    'lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED,
                    'status' => MiniTournament::STATUS_OPEN,
                ]);
                $publishedIds[] = $target->id;

                $this->audit->record(
                    $target->id,
                    $actorId,
                    'status_changed',
                    'mini_tournament',
                    $target->id,
                    $before,
                    ['lifecycle_status' => MiniTournament::LIFECYCLE_PUBLISHED, 'status' => MiniTournament::STATUS_OPEN]
                );
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, ['tournament']);

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
            'published_ids' => $publishedIds,
        ], 'Công bố kèo thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/unpublish
     * Huỷ công bố (published -> draft), giữ nguyên danh sách người. Chặn khi playing/closed.
     */
    public function unpublish(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền huỷ công bố kèo này', 403);
        }

        if (in_array($tournament->lifecycle_status, [MiniTournament::LIFECYCLE_PLAYING, MiniTournament::LIFECYCLE_CLOSED, MiniTournament::LIFECYCLE_CANCELLED], true)) {
            return ResponseHelper::error('Không thể huỷ công bố khi kèo đang chơi, đã chốt hoặc đã huỷ', 422);
        }

        $before = ['lifecycle_status' => $tournament->lifecycle_status, 'status' => $tournament->status];
        $tournament->update([
            'lifecycle_status' => MiniTournament::LIFECYCLE_DRAFT,
            'status' => MiniTournament::STATUS_DRAFT,
        ]);

        $this->audit->record(
            $tournament->id,
            $actorId,
            'status_changed',
            'mini_tournament',
            $tournament->id,
            $before,
            ['lifecycle_status' => MiniTournament::LIFECYCLE_DRAFT, 'status' => MiniTournament::STATUS_DRAFT]
        );

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
        ], 'Đã chuyển kèo về nháp');
    }

    /**
     * POST /api/mini-tournaments/{id}/start
     * Bắt đầu buổi chơi (dùng chung cho cả 4 thể thức: Tiêu chuẩn, Xoay vòng, Mix nam nữ, Ghép hạng A/B).
     */
    public function startSessionV2(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền bắt đầu buổi chơi', 403);
        }

        if (in_array($tournament->lifecycle_status, [MiniTournament::LIFECYCLE_CLOSED, MiniTournament::LIFECYCLE_CANCELLED], true)) {
            return ResponseHelper::error('Không thể bắt đầu kèo đã chốt hoặc đã huỷ', 422);
        }

        $validated = $request->validate([
            'match_format' => 'sometimes|nullable|string|in:standard,partner_rotation,mixed_gender,rank_pairing',
        ]);

        $before = ['lifecycle_status' => $tournament->lifecycle_status, 'match_format' => $tournament->match_format];
        $update = [
            'lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING,
            'status' => MiniTournament::STATUS_OPEN,
            'started_at_actual' => $tournament->started_at_actual ?? now(),
            'is_session_started' => true,
            'session_status' => MiniTournament::SESSION_STATUS_ONGOING,
        ];
        if (!empty($validated['match_format'])) {
            $update['match_format'] = $validated['match_format'];
        }

        $tournament->update($update);

        $this->audit->record(
            $tournament->id,
            $actorId,
            'status_changed',
            'mini_tournament',
            $tournament->id,
            $before,
            ['lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING, 'match_format' => $tournament->match_format]
        );

        $this->broadcastTournamentUpdated($tournament->id, ['tournament', 'matches']);

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
        ], 'Đã bắt đầu buổi chơi');
    }

    /**
     * POST /api/mini-tournaments/{id}/close-session
     * Chốt buổi — ghi closed_at_actual, bỏ trận chưa đấu, gửi BXH vào Chat.
     * Chốt được kể cả còn người chưa trả tiền.
     */
    public function closeSession(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền chốt buổi kèo này', 403);
        }

        if ($tournament->lifecycle_status === MiniTournament::LIFECYCLE_CANCELLED) {
            return ResponseHelper::error('Không thể chốt kèo đã huỷ', 422);
        }

        $droppedMatchesCount = 0;

        DB::transaction(function () use ($tournament, $actorId, &$droppedMatchesCount) {
            $before = ['lifecycle_status' => $tournament->lifecycle_status, 'status' => $tournament->status];

            // Soft-delete các trận chưa xác nhận
            $unplayed = MiniMatch::where('mini_tournament_id', $tournament->id)
                ->where('status', '!=', MiniMatch::STATUS_COMPLETED)
                ->get();

            $droppedMatchesCount = $unplayed->count();
            foreach ($unplayed as $match) {
                $match->delete();
            }

            $tournament->update([
                'lifecycle_status' => MiniTournament::LIFECYCLE_CLOSED,
                'status' => MiniTournament::STATUS_CLOSED,
                'session_status' => MiniTournament::SESSION_STATUS_FINISHED,
                'closed_at_actual' => now(),
            ]);

            $this->audit->record(
                $tournament->id,
                $actorId,
                'status_changed',
                'mini_tournament',
                $tournament->id,
                $before,
                ['lifecycle_status' => MiniTournament::LIFECYCLE_CLOSED, 'dropped_unplayed_matches' => $droppedMatchesCount]
            );
        });

        // Gửi tóm tắt BXH vào Chat kèo
        $leaderboardData = $this->scheduler->calculateLeaderboard($tournament->id);
        $topLines = collect($leaderboardData['leaderboard'] ?? [])
            ->take(5)
            ->map(fn ($row) => "#{$row['rank']} {$row['name']} ({$row['wins']}T / {$row['total_matches']} trận, HS {$row['total_point_diff']})")
            ->implode("\n");

        $chatContent = "Buổi chơi đã chốt.\n" . ($topLines !== '' ? "BXH top 5:\n{$topLines}" : 'Chưa có trận nào được xác nhận.');

        MiniTournamentMessage::create([
            'mini_tournament_id' => $tournament->id,
            'user_id' => $actorId,
            'type' => 'text',
            'content' => $chatContent,
            'meta' => [
                'event' => 'session_closed',
                'leaderboard' => $leaderboardData['leaderboard'] ?? [],
            ],
        ]);

        $this->broadcastTournamentUpdated($tournament->id, ['tournament', 'matches']);

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
            'dropped_unplayed_matches' => $droppedMatchesCount,
            'leaderboard' => $leaderboardData['leaderboard'] ?? [],
        ], 'Chốt buổi thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/reopen-session
     * Mở lại buổi (closed -> playing) cho chủ kèo.
     */
    public function reopenSession(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Chỉ chủ kèo mới có thể mở lại buổi', 403);
        }

        if ($tournament->lifecycle_status !== MiniTournament::LIFECYCLE_CLOSED && (int) $tournament->status !== MiniTournament::STATUS_CLOSED) {
            return ResponseHelper::error('Kèo hiện chưa ở trạng thái đã chốt', 422);
        }

        $before = ['lifecycle_status' => $tournament->lifecycle_status, 'status' => $tournament->status];
        $tournament->update([
            'lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING,
            'status' => MiniTournament::STATUS_OPEN,
            'session_status' => MiniTournament::SESSION_STATUS_ONGOING,
            'closed_at_actual' => null,
        ]);

        $this->audit->record(
            $tournament->id,
            $actorId,
            'status_changed',
            'mini_tournament',
            $tournament->id,
            $before,
            ['lifecycle_status' => MiniTournament::LIFECYCLE_PLAYING]
        );

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
        ], 'Đã mở lại buổi chơi');
    }

    /**
     * POST /api/mini-tournaments/{id}/cancel
     * Huỷ kèo 3 phạm vi (this_occurrence | this_and_following | entire_series).
     * Huỷ được khi CHƯA có trận nào xác nhận điểm (kể cả đã tới giờ hoặc đã thu tiền -> tự sinh Khoản hoàn).
     */
    public function cancel(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền huỷ kèo này', 403);
        }

        $validated = $request->validate([
            'scope' => 'sometimes|string|in:this_occurrence,this_and_following,entire_series',
            'reason' => 'sometimes|nullable|string|max:500',
        ]);

        $scope = $validated['scope'] ?? 'this_occurrence';
        $targets = $this->resolveSeriesTargets($tournament, $scope);

        $cancelledIds = [];
        $skipped = [];
        $refundsCreated = 0;

        DB::transaction(function () use ($targets, $actorId, &$cancelledIds, &$skipped, &$refundsCreated) {
            foreach ($targets as $target) {
                $confirmedMatchCount = MiniMatch::where('mini_tournament_id', $target->id)
                    ->where('status', MiniMatch::STATUS_COMPLETED)
                    ->where('is_bye', false)
                    ->count();

                if ($confirmedMatchCount > 0) {
                    $skipped[] = [
                        'id' => $target->id,
                        'name' => $target->name,
                        'reason' => "Đã có {$confirmedMatchCount} trận xác nhận điểm nên không thể huỷ",
                    ];

                    continue;
                }

                $before = ['lifecycle_status' => $target->lifecycle_status, 'status' => $target->status];

                // Tự sinh Khoản hoàn cho mọi người đã đóng tiền
                $participants = $target->participants()->with('user')->get();
                foreach ($participants as $participant) {
                    $refund = $this->createPendingRefundIfPaid(
                        $target,
                        $participant,
                        MiniTournamentRefund::REASON_EVENT_CANCELLED
                    );
                    if ($refund) {
                        $refundsCreated++;
                    }
                }

                $target->update([
                    'lifecycle_status' => MiniTournament::LIFECYCLE_CANCELLED,
                    'status' => MiniTournament::STATUS_CANCELLED,
                    'recurrence_series_cancelled_at' => $target->recurrence_series_id ? now() : $target->recurrence_series_cancelled_at,
                ]);

                $cancelledIds[] = $target->id;

                $this->audit->record(
                    $target->id,
                    $actorId,
                    'status_changed',
                    'mini_tournament',
                    $target->id,
                    $before,
                    ['lifecycle_status' => MiniTournament::LIFECYCLE_CANCELLED]
                );
            }
        });

        if (empty($cancelledIds) && !empty($skipped)) {
            return ResponseHelper::error(
                $skipped[0]['reason'],
                422,
                ['skipped' => $skipped]
            );
        }

        $this->broadcastTournamentUpdated($tournament->id, ['tournament', 'money']);

        return ResponseHelper::success([
            'cancelled_count' => count($cancelledIds),
            'cancelled_ids' => $cancelledIds,
            'skipped' => $skipped,
            'refunds_created' => $refundsCreated,
        ], 'Huỷ kèo thành công');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/delegation
     * Giao việc ở mức chuỗi: giữ tiền, điều phối, chế độ ghi điểm. Không giao cho khách.
     */
    public function updateDelegation(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Chỉ chủ kèo mới có quyền giao việc', 403);
        }

        $validated = $request->validate([
            'treasurer_user_id' => 'sometimes|nullable|integer|exists:users,id',
            'coordinator_user_id' => 'sometimes|nullable|integer|exists:users,id',
            'scoring_mode' => 'sometimes|string|in:owner_only,single_user,club_members',
        ]);

        // Không cho giao việc cho khách (is_guest = true)
        foreach (['treasurer_user_id', 'coordinator_user_id'] as $roleField) {
            if (!empty($validated[$roleField])) {
                $assignee = User::find($validated[$roleField]);
                if ($assignee && (bool) $assignee->is_guest) {
                    return ResponseHelper::error('Không thể giao việc cho tài khoản khách', 422);
                }
            }
        }

        $targets = $this->resolveSeriesTargets($tournament, 'entire_series');

        DB::transaction(function () use ($targets, $validated, $actorId) {
            foreach ($targets as $target) {
                $before = $target->only(['treasurer_user_id', 'coordinator_user_id', 'scoring_mode']);
                $target->update($validated);
                $after = $target->fresh()->only(['treasurer_user_id', 'coordinator_user_id', 'scoring_mode']);

                $this->audit->record(
                    $target->id,
                    $actorId,
                    'role_assigned',
                    'mini_tournament',
                    $target->id,
                    $before,
                    $after
                );
            }
        });

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
            'updated_series_count' => $targets->count(),
        ], 'Cập nhật phân công thành công');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/settings
     * Lưu nhanh 2 công tắc: auto_approve, invite_auto_join.
     */
    public function updateSettings(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền sửa cài đặt kèo này', 403);
        }

        $validated = $request->validate([
            'auto_approve' => 'sometimes|boolean',
            'invite_auto_join' => 'sometimes|boolean',
            'allow_participant_add_friends' => 'sometimes|boolean',
            'creator_join' => 'sometimes|boolean',
        ]);

        $autoJoinedCount = 0;

        DB::transaction(function () use ($tournament, $validated, &$autoJoinedCount) {
            $wasInviteAutoJoin = (bool) $tournament->invite_auto_join;
            $tournament->update($validated);

            // Khi bật invite_auto_join từ tắt -> bật: tự chuyển lời mời đang chờ của người quen vào kèo / dự bị
            if (!$wasInviteAutoJoin && !empty($validated['invite_auto_join'])) {
                $clubUserIds = $tournament->club_id
                    ? ClubMember::where('club_id', $tournament->club_id)
                        ->where('membership_status', 'joined')
                        ->pluck('user_id')
                        ->all()
                    : [];

                $pendingInvites = $tournament->participants()
                    ->where('is_invited', true)
                    ->where('is_confirmed', false)
                    ->whereNull('declined_at')
                    ->orderBy('id')
                    ->get();

                $confirmedCount = $tournament->participants()
                    ->where('is_confirmed', true)
                    ->count();

                $maxWaitlist = (int) ($tournament->participants()->max('waitlist_position') ?? 0);

                foreach ($pendingInvites as $invite) {
                    $isKnown = $invite->user_id && (empty($clubUserIds) || in_array((int) $invite->user_id, $clubUserIds, true));
                    if (!$isKnown) {
                        continue;
                    }

                    if ($tournament->max_players && $confirmedCount >= (int) $tournament->max_players) {
                        $maxWaitlist++;
                        $invite->update([
                            'slot_status' => MiniParticipant::SLOT_WAITLIST,
                            'waitlist_position' => $maxWaitlist,
                        ]);
                    } else {
                        $invite->update([
                            'is_confirmed' => true,
                            'slot_status' => MiniParticipant::SLOT_CONFIRMED,
                            'waitlist_position' => null,
                        ]);
                        $confirmedCount++;
                    }
                    $autoJoinedCount++;
                }
            }
        });

        return ResponseHelper::success([
            'mini_tournament' => new MiniTournamentResource($tournament->fresh()->loadFullRelations()),
            'auto_joined_invites' => $autoJoinedCount,
        ], 'Cập nhật cài đặt kèo thành công');
    }

    /**
     * PUT /api/mini-tournaments/{id}/duties
     * Giao 1..3 việc độc lập (treasurer | coordinator | referee) cho 1 user trong kèo này.
     * - Chỉ Admin kèo (người tạo kèo) được gán.
     * - 1 user có thể giữ cùng lúc tối đa cả 3 việc.
     * - KHÔNG clone sang các buổi sau trong chuỗi.
     * - Người giữ vai treasurer (Giữ tiền) vẫn phải đóng tiền kèo bình thường.
     */
    public function updateUserDuties(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Chỉ admin kèo (người tạo kèo) mới có quyền giao việc', 403);
        }

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'duties' => 'required|array|max:3',
            'duties.*' => 'string|in:treasurer,coordinator,referee',
        ]);

        $targetUser = User::find($validated['user_id']);
        if ($targetUser && (bool) $targetUser->is_guest) {
            return ResponseHelper::error('Không thể giao việc cho tài khoản khách', 422);
        }

        $duties = array_values(array_unique($validated['duties']));

        $before = MiniTournamentDuty::where('mini_tournament_id', $tournament->id)
            ->where('user_id', $validated['user_id'])
            ->pluck('duty')
            ->all();

        DB::transaction(function () use ($tournament, $validated, $duties) {
            MiniTournamentDuty::where('mini_tournament_id', $tournament->id)
                ->where('user_id', $validated['user_id'])
                ->delete();

            foreach ($duties as $duty) {
                MiniTournamentDuty::create([
                    'mini_tournament_id' => $tournament->id,
                    'user_id' => $validated['user_id'],
                    'duty' => $duty,
                ]);
            }
        });

        $this->audit->record(
            $tournament->id,
            $actorId,
            'role_assigned',
            'user',
            (int) $validated['user_id'],
            ['duties' => $before],
            ['duties' => $duties]
        );

        $this->broadcastTournamentUpdated($tournament->id, ['tournament', 'participants']);

        return ResponseHelper::success([
            'mini_tournament_id' => $tournament->id,
            'user_id' => (int) $validated['user_id'],
            'duties' => $duties,
        ], 'Cập nhật giao việc trong kèo thành công');
    }

    /**
     * GET /api/mini-tournaments/{id}/audit-logs
     * Nhật ký thay đổi của kèo (chỉ chủ kèo xem).
     */
    public function auditLogs(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->isOwnerOrAdmin($tournament, $actorId)) {
            return ResponseHelper::error('Chỉ chủ kèo mới được xem nhật ký thay đổi', 403);
        }

        $perPage = min(max((int) $request->input('per_page', 20), 1), 100);
        $logs = MiniTournamentAuditLog::with('actor:id,full_name,avatar_url')
            ->where('mini_tournament_id', $tournament->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return ResponseHelper::success($logs, 'Lấy nhật ký thay đổi thành công');
    }

    /**
     * GET /api/mini-tournaments/{id}/series
     * Lấy danh sách tất cả các buổi trong cùng chuỗi.
     */
    public function series(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        if (!$tournament->recurrence_series_id) {
            return ResponseHelper::success([
                'recurrence_series_id' => null,
                'occurrences' => [
                    [
                        'id' => $tournament->id,
                        'name' => $tournament->name,
                        'start_time' => $tournament->start_time?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
                        'end_time' => $tournament->end_time?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
                        'lifecycle_status' => $tournament->lifecycle_status,
                        'status' => $tournament->status,
                        'series_occurrence_index' => 1,
                        'is_series_customized' => false,
                    ],
                ],
            ], 'Lấy danh sách buổi trong chuỗi thành công');
        }

        $occurrences = MiniTournament::where('recurrence_series_id', $tournament->recurrence_series_id)
            ->orderBy('start_time')
            ->orderBy('id')
            ->get()
            ->values()
            ->map(fn ($t, $idx) => [
                'id' => $t->id,
                'name' => $t->name,
                'start_time' => $t->start_time?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
                'end_time' => $t->end_time?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
                'lifecycle_status' => $t->lifecycle_status,
                'status' => $t->status,
                'series_occurrence_index' => $t->series_occurrence_index ?? ($idx + 1),
                'is_series_customized' => (bool) $t->is_series_customized,
                'confirmed_participants_count' => $t->participants()->where('is_confirmed', true)->count(),
                'max_players' => $t->max_players,
            ]);

        return ResponseHelper::success([
            'recurrence_series_id' => $tournament->recurrence_series_id,
            'occurrences' => $occurrences,
        ], 'Lấy danh sách buổi trong chuỗi thành công');
    }

    private function resolveSeriesTargets(MiniTournament $tournament, string $scope)
    {
        if (!$tournament->recurrence_series_id || $scope === 'this_occurrence') {
            return collect([$tournament]);
        }

        $query = MiniTournament::where('recurrence_series_id', $tournament->recurrence_series_id)
            ->where('lifecycle_status', '!=', MiniTournament::LIFECYCLE_CANCELLED);

        if ($scope === 'this_and_following' && $tournament->start_time) {
            $query->where('start_time', '>=', $tournament->start_time);
        }

        $list = $query->orderBy('start_time')->orderBy('id')->get();

        return $list->isNotEmpty() ? $list : collect([$tournament]);
    }
}
