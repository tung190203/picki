<?php

namespace App\Http\Controllers\MiniTournamentV2;

use App\Enums\PaymentStatusEnum;
use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MiniTournamentV2\Concerns\MiniTournamentV2Helpers;
use App\Http\Resources\MiniParticipantResource;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTournament;
use App\Models\MiniTournamentRefund;
use App\Models\User;
use App\Services\MiniTournamentAuditService;
use App\Services\MiniTournamentUndoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MiniParticipantV2Controller extends Controller
{
    use MiniTournamentV2Helpers;

    public function __construct(
        protected MiniTournamentAuditService $audit,
        protected MiniTournamentUndoService $undoService
    ) {}

    /**
     * POST /api/mini-tournaments/{id}/participants/batch-action
     * Thao tác 1 chạm cho nhiều người: approve | check_in | remind_payment | remove.
     */
    public function batchAction(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        $validated = $request->validate([
            'action' => 'required|string|in:approve,check_in,remind_payment,remove',
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $action = $validated['action'];
        if ($action === 'remind_payment') {
            if (!$this->canManageMoney($tournament, $actorId)) {
                return ResponseHelper::error('Bạn không có quyền nhắc tiền kèo này', 403);
            }
        } elseif (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền thao tác danh sách người chơi', 403);
        }

        $participants = MiniParticipant::with('user')
            ->where('mini_tournament_id', $tournament->id)
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy người chơi hợp lệ', 404);
        }

        $snapshots = [];
        $processedIds = [];
        $skipped = [];
        $refundIds = [];

        DB::transaction(function () use ($tournament, $participants, $action, $actorId, &$snapshots, &$processedIds, &$skipped, &$refundIds) {
            foreach ($participants as $p) {
                if ($action === 'approve') {
                    $snapshots[] = [
                        'id' => $p->id,
                        'is_confirmed' => (bool) $p->is_confirmed,
                        'slot_status' => $p->slot_status,
                        'waitlist_position' => $p->waitlist_position,
                    ];
                    $p->update([
                        'is_confirmed' => true,
                        'slot_status' => MiniParticipant::SLOT_CONFIRMED,
                        'waitlist_position' => null,
                        'is_pending_confirmation' => false,
                    ]);
                    $processedIds[] = $p->id;
                } elseif ($action === 'check_in') {
                    $snapshots[] = [
                        'id' => $p->id,
                        'attendance_status' => $p->attendance_status,
                        'checked_in_at' => $p->checked_in_at?->toIso8601String(),
                        'is_absent' => (bool) $p->is_absent,
                    ];
                    $p->update([
                        'attendance_status' => MiniParticipant::ATTENDANCE_ARRIVED,
                        'checked_in_at' => now(),
                        'is_absent' => false,
                    ]);
                    $processedIds[] = $p->id;
                } elseif ($action === 'remove') {
                    if ($p->user_id && (int) $p->user_id === (int) $tournament->created_by) {
                        $skipped[] = ['id' => $p->id, 'reason' => 'Không thể xoá chủ kèo'];

                        continue;
                    }
                    $refund = $this->createPendingRefundIfPaid($tournament, $p, MiniTournamentRefund::REASON_REMOVED_BY_HOST);
                    if ($refund) {
                        $refundIds[] = $refund->id;
                    }
                    $snapshots[] = [
                        'id' => $p->id,
                        'slot_status' => $p->slot_status,
                    ];
                    $p->update(['slot_status' => MiniParticipant::SLOT_LEFT]);
                    $p->delete();
                    $processedIds[] = $p->id;

                    $this->audit->record(
                        $tournament->id,
                        $actorId,
                        'participant_removed',
                        'mini_participant',
                        $p->id,
                        ['name' => $this->participantDisplayName($p)],
                        ['refund_id' => $refund?->id]
                    );
                } elseif ($action === 'remind_payment') {
                    $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                        ->where('participant_id', $p->id)
                        ->first();
                    if ($payment && $payment->reminded_at && $payment->reminded_at->gt(now()->subHours(12))) {
                        $skipped[] = [
                            'id' => $p->id,
                            'reason' => 'Đã nhắc lúc ' . $payment->reminded_at->timezone('Asia/Ho_Chi_Minh')->format('H:i'),
                        ];

                        continue;
                    }
                    if ($payment) {
                        $payment->update(['reminded_at' => now()]);
                    }
                    if ($p->user) {
                        $this->notifyUsersExceptActor(
                            [$p->user],
                            $actorId,
                            'mini_tournament_payment_reminder',
                            'Nhắc đóng tiền kèo đấu',
                            "Bạn có khoản phí chưa hoàn tất ở kèo {$tournament->name}.",
                            ['mini_tournament_id' => $tournament->id]
                        );
                    }
                    $processedIds[] = $p->id;
                }
            }
        });

        $undoToken = null;
        if (in_array($action, ['approve', 'check_in', 'remove'], true) && !empty($snapshots)) {
            $undoToken = $this->undoService->createToken($tournament->id, $actorId, $action, [
                'snapshots' => $snapshots,
                'refund_ids' => $refundIds,
            ]);
        }

        $this->broadcastTournamentUpdated($tournament->id, ['participants']);

        return ResponseHelper::success([
            'action' => $action,
            'processed_ids' => $processedIds,
            'skipped' => $skipped,
            'undo_token' => $undoToken,
            'undo_ttl_seconds' => $undoToken ? MiniTournamentUndoService::TTL_SECONDS : null,
        ], 'Thao tác hàng loạt thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/participants/{pid}/promote
     * Đưa người dự bị vào chính thức (nếu đủ chỗ tự tăng max_players thêm 1).
     */
    public function promote(Request $request, int $id, int $pid)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền đưa dự bị vào chính thức', 403);
        }

        $participant = MiniParticipant::where('mini_tournament_id', $tournament->id)->find($pid);
        if (!$participant) {
            return ResponseHelper::error('Người chơi không tồn tại trong kèo', 404);
        }

        $maxPlayersIncremented = false;

        DB::transaction(function () use ($tournament, $participant, &$maxPlayersIncremented) {
            $confirmedCount = $tournament->participants()
                ->where(function ($q) {
                    $q->where('slot_status', MiniParticipant::SLOT_CONFIRMED)
                        ->orWhere('is_confirmed', true);
                })
                ->where('id', '!=', $participant->id)
                ->count();

            if ($tournament->max_players !== null && $confirmedCount >= (int) $tournament->max_players) {
                $tournament->increment('max_players');
                $maxPlayersIncremented = true;
            }

            $participant->update([
                'is_confirmed' => true,
                'slot_status' => MiniParticipant::SLOT_CONFIRMED,
                'waitlist_position' => null,
            ]);
        });

        return ResponseHelper::success([
            'participant' => new MiniParticipantResource($participant->fresh()->loadFullRelations()),
            'max_players' => $tournament->fresh()->max_players,
            'max_players_incremented' => $maxPlayersIncremented,
        ], 'Đã đưa người chơi vào danh sách chính thức');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/participants/{pid}/attendance
     * Đổi trạng thái có mặt độc lập với trạng thái chỗ.
     */
    public function updateAttendance(Request $request, int $id, int $pid)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        $participant = MiniParticipant::where('mini_tournament_id', $tournament->id)->find($pid);
        if (!$participant) {
            return ResponseHelper::error('Người chơi không tồn tại trong kèo', 404);
        }

        $isSelf = $participant->user_id !== null && (int) $participant->user_id === $actorId;
        if (!$isSelf && !$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền cập nhật trạng thái có mặt', 403);
        }

        $validated = $request->validate([
            'attendance_status' => 'required|string|in:not_arrived,arrived,late,absent,left_early',
        ]);

        $newStatus = $validated['attendance_status'];
        $promotedParticipant = null;
        $suggestReschedule = false;

        DB::transaction(function () use ($tournament, $participant, $newStatus, &$promotedParticipant, &$suggestReschedule) {
            $update = [
                'attendance_status' => $newStatus,
                'is_absent' => $newStatus === MiniParticipant::ATTENDANCE_ABSENT,
            ];

            if (in_array($newStatus, [MiniParticipant::ATTENDANCE_ARRIVED, MiniParticipant::ATTENDANCE_LATE], true)) {
                $update['checked_in_at'] = $participant->checked_in_at ?? now();
            } elseif ($newStatus === MiniParticipant::ATTENDANCE_NOT_ARRIVED) {
                $update['checked_in_at'] = null;
            }

            $participant->update($update);

            $isPlaying = $tournament->lifecycle_status === MiniTournament::LIFECYCLE_PLAYING;

            // Nếu báo vắng TRƯỚC giờ chơi -> tự đẩy dự bị #1 lên thay
            if ($newStatus === MiniParticipant::ATTENDANCE_ABSENT && !$isPlaying) {
                $firstWaitlist = $tournament->participants()
                    ->where('slot_status', MiniParticipant::SLOT_WAITLIST)
                    ->orderByRaw('COALESCE(waitlist_position, 999999) ASC')
                    ->orderBy('id')
                    ->first();

                if ($firstWaitlist) {
                    $firstWaitlist->update([
                        'is_confirmed' => true,
                        'slot_status' => MiniParticipant::SLOT_CONFIRMED,
                        'waitlist_position' => null,
                    ]);
                    $promotedParticipant = $firstWaitlist->fresh();
                }
            }

            // Nếu vắng / về sớm KHI ĐANG CHƠI -> gợi ý xếp lại các trận chưa đấu
            if ($isPlaying && in_array($newStatus, [MiniParticipant::ATTENDANCE_ABSENT, MiniParticipant::ATTENDANCE_LEFT_EARLY], true)) {
                $suggestReschedule = true;
            }
        });

        return ResponseHelper::success([
            'participant' => new MiniParticipantResource($participant->fresh()->loadFullRelations()),
            'promoted_waitlist_participant' => $promotedParticipant ? new MiniParticipantResource($promotedParticipant->loadFullRelations()) : null,
            'suggest_reschedule' => $suggestReschedule,
        ], 'Cập nhật trạng thái có mặt thành công');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/participants/{pid}/event-profile
     * Sửa giới tính, điểm trình, nhóm A/B, hạng đấu riêng trong kèo (không ghi ngược hồ sơ).
     */
    public function updateEventProfile(Request $request, int $id, int $pid)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền sửa thông tin người chơi trong kèo', 403);
        }

        $participant = MiniParticipant::where('mini_tournament_id', $tournament->id)->find($pid);
        if (!$participant) {
            return ResponseHelper::error('Người chơi không tồn tại trong kèo', 404);
        }

        $validated = $request->validate([
            'modify_gender' => 'sometimes|nullable|integer|in:1,2',
            'modified_score' => 'sometimes|nullable|numeric|min:0|max:10',
            'player_group' => 'sometimes|nullable|string|max:20',
            'match_tier' => 'sometimes|nullable|string|max:30',
        ]);

        $participant->update($validated);

        return ResponseHelper::success([
            'participant' => new MiniParticipantResource($participant->fresh()->loadFullRelations()),
        ], 'Cập nhật thông tin riêng cho kèo thành công');
    }

    /**
     * DELETE /api/mini-tournaments/{id}/participants/{pid}
     * Xoá người khỏi kèo: không cho xoá chủ kèo; nếu đã trả tiền tự sinh Khoản hoàn; trả undo_token.
     */
    public function remove(Request $request, int $id, int $pid)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền xoá người chơi khỏi kèo', 403);
        }

        $participant = MiniParticipant::with('user')
            ->where('mini_tournament_id', $tournament->id)
            ->find($pid);

        if (!$participant) {
            return ResponseHelper::error('Người chơi không tồn tại trong kèo', 404);
        }

        if ($participant->user_id !== null && (int) $participant->user_id === (int) $tournament->created_by) {
            return ResponseHelper::error('Không thể xoá chủ kèo khỏi danh sách', 422);
        }

        $refund = null;
        $previousSlotStatus = $participant->slot_status;

        DB::transaction(function () use ($tournament, $participant, $actorId, &$refund) {
            $refund = $this->createPendingRefundIfPaid(
                $tournament,
                $participant,
                MiniTournamentRefund::REASON_REMOVED_BY_HOST
            );

            $participant->update(['slot_status' => MiniParticipant::SLOT_LEFT]);
            $participant->delete();

            $this->audit->record(
                $tournament->id,
                $actorId,
                'participant_removed',
                'mini_participant',
                $participant->id,
                ['name' => $this->participantDisplayName($participant)],
                ['refund_id' => $refund?->id]
            );
        });

        $undoToken = $this->undoService->createToken($tournament->id, $actorId, 'remove', [
            'snapshots' => [
                ['id' => $participant->id, 'slot_status' => $previousSlotStatus],
            ],
            'refund_ids' => $refund ? [$refund->id] : [],
        ]);

        $this->broadcastTournamentUpdated($tournament->id, ['participants', 'money']);

        return ResponseHelper::success([
            'removed_participant_id' => $participant->id,
            'refund' => $refund,
            'undo_token' => $undoToken,
            'undo_ttl_seconds' => MiniTournamentUndoService::TTL_SECONDS,
        ], 'Đã xoá người chơi khỏi kèo');
    }

    /**
     * POST /api/mini-tournaments/{id}/participants/undo
     * Hoàn tác thao tác người chơi trong cửa sổ TTL (approve | check_in | remove).
     */
    public function undo(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền hoàn tác thao tác này', 403);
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
            $snapshots = $payload['snapshots'] ?? [];
            foreach ($snapshots as $snap) {
                $p = MiniParticipant::withTrashed()
                    ->where('mini_tournament_id', $tournament->id)
                    ->find($snap['id']);
                if (!$p) {
                    continue;
                }

                if ($action === 'remove') {
                    if ($p->trashed()) {
                        $p->restore();
                    }
                    $p->update(['slot_status' => $snap['slot_status'] ?? MiniParticipant::SLOT_CONFIRMED]);
                    $restoredIds[] = $p->id;
                } elseif ($action === 'approve') {
                    $p->update([
                        'is_confirmed' => (bool) ($snap['is_confirmed'] ?? false),
                        'slot_status' => $snap['slot_status'] ?? MiniParticipant::SLOT_PENDING,
                        'waitlist_position' => $snap['waitlist_position'] ?? null,
                    ]);
                    $restoredIds[] = $p->id;
                } elseif ($action === 'check_in') {
                    $p->update([
                        'attendance_status' => $snap['attendance_status'] ?? MiniParticipant::ATTENDANCE_NOT_ARRIVED,
                        'checked_in_at' => $snap['checked_in_at'] ?? null,
                        'is_absent' => (bool) ($snap['is_absent'] ?? false),
                    ]);
                    $restoredIds[] = $p->id;
                }
            }

            if ($action === 'remove' && !empty($payload['refund_ids'])) {
                MiniTournamentRefund::where('mini_tournament_id', $tournament->id)
                    ->whereIn('id', $payload['refund_ids'])
                    ->where('status', MiniTournamentRefund::STATUS_PENDING)
                    ->delete();
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, ['participants']);

        return ResponseHelper::success([
            'action' => $action,
            'restored_ids' => $restoredIds,
        ], 'Hoàn tác thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/leave
     * Người chơi tự rời kèo: nếu đã đóng tiền -> tự sinh Khoản hoàn; nếu trước giờ chơi -> đẩy dự bị #1 lên thay.
     */
    public function leave(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if ((int) $tournament->created_by === $actorId) {
            return ResponseHelper::error('Chủ kèo không thể tự rời kèo', 422);
        }

        $participant = MiniParticipant::with('user')
            ->where('mini_tournament_id', $tournament->id)
            ->where('user_id', $actorId)
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Bạn chưa tham gia kèo đấu này', 404);
        }

        $refund = null;
        $promoted = null;

        DB::transaction(function () use ($tournament, $participant, &$refund, &$promoted) {
            $refund = $this->createPendingRefundIfPaid(
                $tournament,
                $participant,
                MiniTournamentRefund::REASON_PLAYER_LEFT
            );

            $wasConfirmed = (bool) $participant->is_confirmed || $participant->slot_status === MiniParticipant::SLOT_CONFIRMED;
            $participant->update([
                'is_confirmed' => false,
                'slot_status' => MiniParticipant::SLOT_LEFT,
            ]);
            $participant->delete();

            if ($wasConfirmed && $tournament->lifecycle_status !== MiniTournament::LIFECYCLE_PLAYING) {
                $firstWaitlist = $tournament->participants()
                    ->where('slot_status', MiniParticipant::SLOT_WAITLIST)
                    ->orderByRaw('COALESCE(waitlist_position, 999999) ASC')
                    ->orderBy('id')
                    ->first();

                if ($firstWaitlist) {
                    $firstWaitlist->update([
                        'is_confirmed' => true,
                        'slot_status' => MiniParticipant::SLOT_CONFIRMED,
                        'waitlist_position' => null,
                    ]);
                    $promoted = $firstWaitlist->fresh();
                }
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, $refund ? ['participants', 'money'] : ['participants']);

        return ResponseHelper::success([
            'left_participant_id' => $participant->id,
            'refund' => $refund,
            'promoted_waitlist_participant_id' => $promoted?->id,
        ], 'Bạn đã rời kèo thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/withdraw
     * Người chơi rút lại yêu cầu xin vào / lời mời đang chờ.
     */
    public function withdraw(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        $participant = MiniParticipant::where('mini_tournament_id', $tournament->id)
            ->where('user_id', $actorId)
            ->where('is_confirmed', false)
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Không có yêu cầu chờ duyệt để rút lại', 404);
        }

        $participant->update(['slot_status' => MiniParticipant::SLOT_LEFT]);
        $participant->delete();

        $this->broadcastTournamentUpdated($tournament->id, ['participants']);

        return ResponseHelper::success([
            'withdrawn_participant_id' => $participant->id,
        ], 'Đã rút yêu cầu tham gia');
    }

    /**
     * POST /api/mini-tournaments/{id}/guests/batch
     * Thêm nhiều khách 1 lượt (hỗ trợ gender, estimated_level, guest_scope: event_only | club).
     * Khách scope=event_only KHÔNG tạo ClubGuestProfile. Tự tăng max_players nếu đã đủ chỗ.
     */
    public function batchAddGuests(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        $isStaff = $this->canCoordinate($tournament, $actorId);
        $isParticipant = $tournament->participants()->where('user_id', $actorId)->where('is_confirmed', true)->exists();

        if (!$isStaff && !$isParticipant) {
            return ResponseHelper::error('Bạn không có quyền thêm khách vào kèo này', 403);
        }

        $validated = $request->validate([
            'guests' => 'required|array|min:1|max:30',
            'guests.*.name' => 'required|string|max:150',
            'guests.*.phone' => 'sometimes|nullable|string|max:30',
            'guests.*.gender' => 'sometimes|nullable|integer|in:1,2',
            'guests.*.estimated_level' => 'sometimes|nullable|numeric|min:0|max:10',
            'guests.*.avatar' => 'sometimes|nullable|string|max:1000',
            'guests.*.guest_avatar' => 'sometimes|nullable|string|max:1000',
            'guests.*.guarantor_user_id' => 'sometimes|nullable|integer|exists:users,id',
            'guest_scope' => 'sometimes|string|in:event_only,club',
            'guarantor_user_id' => 'sometimes|nullable|integer|exists:users,id',
        ]);

        $scope = $validated['guest_scope'] ?? MiniParticipant::GUEST_SCOPE_EVENT_ONLY;
        $guarantorId = $validated['guarantor_user_id'] ?? $actorId;
        $created = [];

        DB::transaction(function () use ($tournament, $validated, $isStaff, $scope, $guarantorId, &$created) {
            $confirmedCount = $tournament->participants()->where('is_confirmed', true)->count();

            foreach ($validated['guests'] as $g) {
                if ($isStaff && $tournament->max_players !== null && $confirmedCount >= (int) $tournament->max_players) {
                    $tournament->increment('max_players');
                }

                $guestAvatar = $g['guest_avatar'] ?? $g['avatar'] ?? null;
                $guestPhone = !empty($g['phone']) ? trim((string) $g['phone']) : null;

                // Tạo User is_guest=true riêng cho mỗi khách (giống POST /{id}/guests) để app đếm đúng
                // và 2 khách trùng tên không bị gộp thành 1 người trên BXH.
                $guestUser = null;
                if ($guestPhone) {
                    $existingByPhone = User::where('phone', $guestPhone)->first();
                    if ($existingByPhone) {
                        $guestUser = $existingByPhone;
                        if ($guestUser->is_guest) {
                            $updates = ['full_name' => $g['name'], 'last_active_at' => now()];
                            if ($guestAvatar) {
                                $updates['avatar_url'] = $guestAvatar;
                            }
                            $guestUser->updateQuietly($updates);
                        }
                    }
                }
                if (!$guestUser) {
                    $guestUser = User::create([
                        'full_name' => $g['name'],
                        'phone' => $guestPhone,
                        'avatar_url' => $guestAvatar,
                        'password' => Str::random(12),
                        'visibility' => User::VISIBILITY_PRIVATE,
                        'is_guest' => true,
                        'last_active_at' => now(),
                    ]);
                }

                $p = MiniParticipant::create([
                    'mini_tournament_id' => $tournament->id,
                    'user_id' => $guestUser->id,
                    'is_guest' => true,
                    'guest_name' => $g['name'],
                    'guest_phone' => $guestPhone,
                    'guest_avatar' => $guestAvatar,
                    'modify_gender' => $g['gender'] ?? null,
                    'estimated_level' => $g['estimated_level'] ?? null,
                    'modified_score' => $g['estimated_level'] ?? null,
                    'guarantor_user_id' => $g['guarantor_user_id'] ?? $guarantorId,
                    'guest_scope' => $scope,
                    'is_confirmed' => $isStaff,
                    'is_pending_confirmation' => !$isStaff,
                    'slot_status' => $isStaff ? MiniParticipant::SLOT_CONFIRMED : MiniParticipant::SLOT_PENDING,
                    'attendance_status' => MiniParticipant::ATTENDANCE_NOT_ARRIVED,
                    'payment_status' => $tournament->has_fee
                        ? PaymentStatusEnum::PENDING
                        : PaymentStatusEnum::CONFIRMED,
                ]);

                if ($isStaff) {
                    $confirmedCount++;
                }

                $created[] = $p->load('user');
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, ['participants']);

        return ResponseHelper::success([
            'guests' => MiniParticipantResource::collection(collect($created)),
            'count' => count($created),
            'max_players' => $tournament->fresh()->max_players,
        ], 'Đã thêm khách vào kèo thành công');
    }
}
