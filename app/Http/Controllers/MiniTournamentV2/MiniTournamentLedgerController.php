<?php

namespace App\Http\Controllers\MiniTournamentV2;

use App\Enums\PaymentStatusEnum;
use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MiniTournamentV2\Concerns\MiniTournamentV2Helpers;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTournament;
use App\Models\MiniTournamentMessage;
use App\Models\MiniTournamentRefund;
use App\Services\MiniTournamentAuditService;
use App\Services\MiniTournamentUndoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MiniTournamentLedgerController extends Controller
{
    use MiniTournamentV2Helpers;

    public function __construct(
        protected MiniTournamentAuditService $audit,
        protected MiniTournamentUndoService $undoService
    ) {}

    /**
     * GET /api/mini-tournaments/{id}/ledger
     * Sổ tiền tổng hợp: cash/transfer totals, missing, 4 danh sách + gợi ý chia lại.
     */
    public function ledger(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền xem sổ tiền kèo này', 403);
        }

        $participants = $tournament->participants()
            ->with(['user:id,full_name,avatar_url'])
            ->where(function ($q) {
                $q->where('slot_status', MiniParticipant::SLOT_CONFIRMED)
                    ->orWhere('is_confirmed', true);
            })
            ->get();

        $paymentsByParticipant = MiniParticipantPayment::with(['paidBy:id,full_name', 'recorder:id,full_name'])
            ->where('mini_tournament_id', $tournament->id)
            ->orderByDesc('id')
            ->get()
            ->groupBy('participant_id');

        $currentFeePerPerson = $this->resolveCurrentFeePerPerson($tournament, $participants->count());

        $unpaid = [];
        $pendingReview = [];
        $paid = [];
        $cashTotal = 0;
        $transferTotal = 0;
        $missingTotal = 0;

        foreach ($participants as $participant) {
            /** @var MiniParticipantPayment|null $payment */
            $payment = $paymentsByParticipant->get($participant->id)?->first();
            $amountDue = $payment && $payment->amount_due > 0
                ? (int) $payment->amount_due
                : ($payment && $payment->payment_method === MiniParticipantPayment::METHOD_EXEMPT ? 0 : $currentFeePerPerson);
            $amountPaid = $payment ? (int) ($payment->amount_paid > 0 ? $payment->amount_paid : ($payment->isConfirmed() ? $payment->amount : 0)) : 0;

            $entry = [
                'participant_id' => $participant->id,
                'user_id' => $participant->user_id,
                'name' => $this->participantDisplayName($participant),
                'is_guest' => (bool) $participant->is_guest,
                'payment_id' => $payment?->id,
                'status' => $payment?->status ?? MiniParticipantPayment::STATUS_PENDING,
                'payment_method' => $payment?->payment_method,
                'amount_due' => $amountDue,
                'amount_paid' => $amountPaid,
                'balance_diff' => $amountPaid - $amountDue, // > 0 dư, < 0 thiếu
                'paid_by_user_id' => $payment?->paid_by_user_id,
                'paid_by_name' => $payment?->paidBy?->full_name,
                'receipt_image' => $payment?->receipt_image,
                'reminded_at' => $payment?->reminded_at?->toIso8601String(),
            ];

            if ($payment && $payment->isConfirmed()) {
                $paid[] = $entry;
                if ($payment->payment_method === MiniParticipantPayment::METHOD_CASH) {
                    $cashTotal += $amountPaid;
                } elseif ($payment->payment_method !== MiniParticipantPayment::METHOD_EXEMPT) {
                    $transferTotal += $amountPaid;
                }
                if ($amountDue > $amountPaid && $payment->payment_method !== MiniParticipantPayment::METHOD_EXEMPT) {
                    $missingTotal += ($amountDue - $amountPaid);
                }
            } elseif ($payment && $payment->isPaid()) {
                $pendingReview[] = $entry;
                $missingTotal += $amountDue;
            } else {
                $unpaid[] = $entry;
                $missingTotal += $amountDue;
            }
        }

        $refunds = MiniTournamentRefund::with('resolver:id,full_name')
            ->where('mini_tournament_id', $tournament->id)
            ->orderByDesc('id')
            ->get();

        $pendingRefundTotal = (int) $refunds
            ->where('status', MiniTournamentRefund::STATUS_PENDING)
            ->sum('amount');

        $splitSuggestion = null;
        if ($tournament->has_fee && $tournament->auto_split_fee && $participants->count() > 0) {
            $suggested = $this->roundUpToThousand($tournament->fee_amount / $participants->count());
            if ($tournament->final_fee_per_person !== null && (int) $tournament->final_fee_per_person !== $suggested) {
                $splitSuggestion = [
                    'current_per_person' => (int) $tournament->final_fee_per_person,
                    'suggested_per_person' => $suggested,
                    'participant_count' => $participants->count(),
                ];
            }
        }

        return ResponseHelper::success([
            'summary' => [
                'has_fee' => (bool) $tournament->has_fee,
                'auto_split_fee' => (bool) $tournament->auto_split_fee,
                'fee_amount' => (int) ($tournament->fee_amount ?? 0),
                'fee_per_person' => $currentFeePerPerson,
                'cash_total' => $cashTotal,
                'transfer_total' => $transferTotal,
                'total_held' => $cashTotal + $transferTotal,
                'missing_total' => $missingTotal,
                'missing_count' => count($unpaid) + count($pendingReview),
                'pending_refund_total' => $pendingRefundTotal,
                'split_suggestion' => $splitSuggestion,
            ],
            'unpaid' => $unpaid,
            'pending_review' => $pendingReview,
            'paid' => $paid,
            'refunds' => $refunds,
        ], 'Lấy sổ tiền thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/record-payment
     * Ghi nhận đã trả cho 1 hoặc nhiều người (hỗ trợ cash / transfer / trả hộ).
     */
    public function recordPayment(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền ghi nhận tiền kèo này', 403);
        }

        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
            'payment_method' => 'required|string|in:cash,transfer',
            'paid_by_user_id' => 'sometimes|nullable|integer|exists:users,id',
            'amount_paid' => 'sometimes|nullable|integer|min:0',
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        $participants = MiniParticipant::where('mini_tournament_id', $tournament->id)
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy người chơi hợp lệ', 404);
        }

        $confirmedCount = max(1, $tournament->participants()->where('is_confirmed', true)->count());
        $defaultFee = $this->resolveCurrentFeePerPerson($tournament, $confirmedCount);
        $paidAmount = array_key_exists('amount_paid', $validated) && $validated['amount_paid'] !== null
            ? (int) $validated['amount_paid']
            : $defaultFee;

        $paymentIds = [];
        $snapshots = [];

        DB::transaction(function () use ($tournament, $participants, $validated, $actorId, $defaultFee, $paidAmount, &$paymentIds, &$snapshots) {
            foreach ($participants as $participant) {
                $existing = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                    ->where('participant_id', $participant->id)
                    ->first();

                if ($existing) {
                    $snapshots[] = [
                        'payment_id' => $existing->id,
                        'existed' => true,
                        'before' => $existing->only(['status', 'payment_method', 'amount_paid', 'paid_by_user_id', 'confirmed_at', 'confirmed_by']),
                    ];
                    $existing->update([
                        'amount' => $paidAmount,
                        'amount_due' => $existing->amount_due > 0 ? $existing->amount_due : $defaultFee,
                        'amount_paid' => $paidAmount,
                        'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                        'payment_method' => $validated['payment_method'],
                        'paid_by_user_id' => $validated['paid_by_user_id'] ?? null,
                        'recorded_by' => $actorId,
                        'confirmed_by' => $actorId,
                        'confirmed_at' => now(),
                        'paid_at' => $existing->paid_at ?? now(),
                        'admin_note' => $validated['note'] ?? $existing->admin_note,
                    ]);
                    $payment = $existing;
                } else {
                    $payment = MiniParticipantPayment::create([
                        'mini_tournament_id' => $tournament->id,
                        'participant_id' => $participant->id,
                        'user_id' => $participant->user_id,
                        'paid_by_user_id' => $validated['paid_by_user_id'] ?? null,
                        'amount' => $paidAmount,
                        'amount_due' => $defaultFee,
                        'amount_paid' => $paidAmount,
                        'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                        'payment_method' => $validated['payment_method'],
                        'recorded_by' => $actorId,
                        'confirmed_by' => $actorId,
                        'confirmed_at' => now(),
                        'paid_at' => now(),
                        'admin_note' => $validated['note'] ?? null,
                    ]);
                    $snapshots[] = [
                        'payment_id' => $payment->id,
                        'existed' => false,
                    ];
                }

                $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
                $paymentIds[] = $payment->id;

                $this->audit->record(
                    $tournament->id,
                    $actorId,
                    'payment_recorded',
                    'mini_participant_payment',
                    $payment->id,
                    null,
                    [
                        'participant_id' => $participant->id,
                        'amount_paid' => $paidAmount,
                        'payment_method' => $validated['payment_method'],
                        'paid_by_user_id' => $validated['paid_by_user_id'] ?? null,
                    ]
                );
            }
        });

        $undoToken = $this->undoService->createToken($tournament->id, $actorId, 'record_payment', [
            'snapshots' => $snapshots,
        ]);

        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        return ResponseHelper::success([
            'payment_ids' => $paymentIds,
            'count' => count($paymentIds),
            'undo_token' => $undoToken,
            'undo_ttl_seconds' => MiniTournamentUndoService::TTL_SECONDS,
        ], 'Ghi nhận thanh toán thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/exempt
     * Đánh dấu Miễn phí cho 1 hoặc nhiều người.
     */
    public function exempt(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền miễn phí cho người chơi', 403);
        }

        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        $participants = MiniParticipant::where('mini_tournament_id', $tournament->id)
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        $exemptIds = [];

        DB::transaction(function () use ($tournament, $participants, $actorId, $validated, &$exemptIds) {
            foreach ($participants as $participant) {
                $payment = MiniParticipantPayment::updateOrCreate(
                    [
                        'mini_tournament_id' => $tournament->id,
                        'participant_id' => $participant->id,
                    ],
                    [
                        'user_id' => $participant->user_id,
                        'amount' => 0,
                        'amount_due' => 0,
                        'amount_paid' => 0,
                        'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                        'payment_method' => MiniParticipantPayment::METHOD_EXEMPT,
                        'recorded_by' => $actorId,
                        'confirmed_by' => $actorId,
                        'confirmed_at' => now(),
                        'admin_note' => $validated['note'] ?? 'Miễn phí',
                    ]
                );

                $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
                $exemptIds[] = $payment->id;
            }
        });

        return ResponseHelper::success([
            'payment_ids' => $exemptIds,
        ], 'Đã đánh dấu miễn phí thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/revert-payment/{paymentId}
     * Bỏ ghi nhận đã trả.
     */
    public function revertPayment(Request $request, int $id, int $paymentId)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền bỏ ghi nhận tiền', 403);
        }

        $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)->find($paymentId);
        if (!$payment) {
            return ResponseHelper::error('Khoản thanh toán không tồn tại', 404);
        }

        DB::transaction(function () use ($tournament, $payment, $actorId) {
            $before = $payment->only(['status', 'amount_paid', 'payment_method']);

            $payment->update([
                'status' => MiniParticipantPayment::STATUS_PENDING,
                'amount_paid' => 0,
                'payment_method' => null,
                'paid_by_user_id' => null,
                'confirmed_at' => null,
                'confirmed_by' => null,
            ]);

            if ($payment->participant_id) {
                MiniParticipant::where('id', $payment->participant_id)
                    ->update(['payment_status' => PaymentStatusEnum::PENDING->value]);
            }

            $this->audit->record(
                $tournament->id,
                $actorId,
                'payment_reverted',
                'mini_participant_payment',
                $payment->id,
                $before,
                ['status' => MiniParticipantPayment::STATUS_PENDING, 'amount_paid' => 0]
            );
        });

        return ResponseHelper::success([
            'payment' => $payment->fresh(),
        ], 'Đã bỏ ghi nhận thanh toán');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/approve-transfer/{paymentId}
     * Duyệt ảnh chuyển khoản — IDEMPOTENT (duyệt lần 2 vẫn trả 200, không báo lỗi).
     */
    public function approveTransfer(Request $request, int $id, int $paymentId)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền duyệt chuyển khoản', 403);
        }

        $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)->find($paymentId);
        if (!$payment) {
            return ResponseHelper::error('Khoản thanh toán không tồn tại', 404);
        }

        if ($payment->isConfirmed()) {
            return ResponseHelper::success([
                'payment' => $payment,
                'already_confirmed' => true,
            ], 'Khoản chuyển khoản đã được duyệt trước đó');
        }

        DB::transaction(function () use ($tournament, $payment, $actorId) {
            $paid = (int) ($payment->amount_paid > 0 ? $payment->amount_paid : $payment->amount);
            $payment->update([
                'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                'payment_method' => MiniParticipantPayment::METHOD_TRANSFER,
                'amount_paid' => $paid,
                'confirmed_by' => $actorId,
                'confirmed_at' => now(),
                'recorded_by' => $actorId,
            ]);

            if ($payment->participant_id) {
                MiniParticipant::where('id', $payment->participant_id)
                    ->update(['payment_status' => PaymentStatusEnum::CONFIRMED->value]);
            }

            $this->audit->record(
                $tournament->id,
                $actorId,
                'payment_recorded',
                'mini_participant_payment',
                $payment->id,
                null,
                ['approved_transfer' => true, 'amount_paid' => $paid]
            );
        });

        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        return ResponseHelper::success([
            'payment' => $payment->fresh(),
            'already_confirmed' => false,
        ], 'Duyệt chuyển khoản thành công');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/reject-transfer/{paymentId}
     * Từ chối ảnh chuyển khoản (giữ nguyên nút Từ chối như đã chốt).
     */
    public function rejectTransfer(Request $request, int $id, int $paymentId)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền từ chối chuyển khoản', 403);
        }

        $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)->find($paymentId);
        if (!$payment) {
            return ResponseHelper::error('Khoản thanh toán không tồn tại', 404);
        }

        $validated = $request->validate([
            'admin_note' => 'sometimes|nullable|string|max:500',
        ]);

        DB::transaction(function () use ($tournament, $payment, $actorId, $validated) {
            $before = $payment->only(['status', 'amount_paid']);
            $payment->update([
                'status' => MiniParticipantPayment::STATUS_REJECTED,
                'amount_paid' => 0,
                'admin_note' => $validated['admin_note'] ?? $payment->admin_note,
                'confirmed_by' => $actorId,
                'confirmed_at' => now(),
            ]);

            if ($payment->participant_id) {
                MiniParticipant::where('id', $payment->participant_id)
                    ->update(['payment_status' => PaymentStatusEnum::PENDING->value]);
            }

            $this->audit->record(
                $tournament->id,
                $actorId,
                'payment_rejected',
                'mini_participant_payment',
                $payment->id,
                $before,
                ['status' => MiniParticipantPayment::STATUS_REJECTED, 'admin_note' => $payment->admin_note]
            );
        });

        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        return ResponseHelper::success([
            'payment' => $payment->fresh(),
        ], 'Đã từ chối ảnh chuyển khoản');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/approve-all-transfers
     * Duyệt toàn bộ ảnh chuyển khoản đang chờ (status = paid).
     */
    public function approveAllTransfers(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền duyệt chuyển khoản', 403);
        }

        $pendingTransfers = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
            ->where('status', MiniParticipantPayment::STATUS_PAID)
            ->get();

        $approvedIds = [];

        DB::transaction(function () use ($pendingTransfers, $actorId, &$approvedIds) {
            foreach ($pendingTransfers as $payment) {
                $paid = (int) ($payment->amount_paid > 0 ? $payment->amount_paid : $payment->amount);
                $payment->update([
                    'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                    'payment_method' => MiniParticipantPayment::METHOD_TRANSFER,
                    'amount_paid' => $paid,
                    'confirmed_by' => $actorId,
                    'confirmed_at' => now(),
                    'recorded_by' => $actorId,
                ]);
                if ($payment->participant_id) {
                    MiniParticipant::where('id', $payment->participant_id)
                        ->update(['payment_status' => PaymentStatusEnum::CONFIRMED->value]);
                }
                $approvedIds[] = $payment->id;
            }
        });

        return ResponseHelper::success([
            'approved_count' => count($approvedIds),
            'approved_ids' => $approvedIds,
        ], 'Đã duyệt toàn bộ chuyển khoản đang chờ');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/recalculate-split
     * Chia lại tiền sân tự động (làm tròn lên 1.000đ, tính cả chủ kèo nếu chủ kèo chơi),
     * giữ nguyên khoản đã trả và trả ra chênh dư/thiếu.
     */
    public function recalculateSplit(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền chia lại tiền kèo này', 403);
        }

        if (!$tournament->has_fee || !$tournament->auto_split_fee) {
            return ResponseHelper::error('Kèo không bật chế độ chia tiền tự động', 422);
        }

        $confirmedParticipants = $tournament->participants()
            ->where(function ($q) {
                $q->where('slot_status', MiniParticipant::SLOT_CONFIRMED)
                    ->orWhere('is_confirmed', true);
            })
            ->get();

        $count = $confirmedParticipants->count();
        if ($count <= 0) {
            return ResponseHelper::error('Chưa có người chơi chính thức để chia tiền', 422);
        }

        $perPerson = $this->roundUpToThousand($tournament->fee_amount / $count);
        $adjustments = [];

        DB::transaction(function () use ($tournament, $confirmedParticipants, $perPerson, $actorId, &$adjustments) {
            $oldPerPerson = $tournament->final_fee_per_person;
            $tournament->update(['final_fee_per_person' => $perPerson]);

            foreach ($confirmedParticipants as $participant) {
                $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                    ->where('participant_id', $participant->id)
                    ->first();

                if ($payment && $payment->payment_method === MiniParticipantPayment::METHOD_EXEMPT) {
                    continue;
                }

                if ($payment) {
                    $payment->update(['amount_due' => $perPerson]);
                    $paid = (int) ($payment->amount_paid > 0 ? $payment->amount_paid : ($payment->isConfirmed() ? $payment->amount : 0));
                    $adjustments[] = [
                        'participant_id' => $participant->id,
                        'amount_due' => $perPerson,
                        'amount_paid' => $paid,
                        'balance_diff' => $paid - $perPerson,
                    ];
                } else {
                    $adjustments[] = [
                        'participant_id' => $participant->id,
                        'amount_due' => $perPerson,
                        'amount_paid' => 0,
                        'balance_diff' => -$perPerson,
                    ];
                }
            }

            $this->audit->record(
                $tournament->id,
                $actorId,
                'fee_changed',
                'mini_tournament',
                $tournament->id,
                ['final_fee_per_person' => $oldPerPerson],
                ['final_fee_per_person' => $perPerson, 'participant_count' => $confirmedParticipants->count()]
            );
        });

        return ResponseHelper::success([
            'fee_per_person' => $perPerson,
            'participant_count' => $count,
            'adjustments' => $adjustments,
        ], 'Đã tính lại mức chia tiền');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/remind
     * Nhắc trả tiền — chặn nhắc lại trong 12 tiếng, trả rõ "Đã nhắc lúc HH:mm".
     */
    public function remind(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền nhắc tiền kèo này', 403);
        }

        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $participants = MiniParticipant::with('user')
            ->where('mini_tournament_id', $tournament->id)
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        $reminded = [];
        $cooldownSkipped = [];

        foreach ($participants as $participant) {
            $payment = MiniParticipantPayment::firstOrCreate(
                [
                    'mini_tournament_id' => $tournament->id,
                    'participant_id' => $participant->id,
                ],
                [
                    'user_id' => $participant->user_id,
                    'amount' => $this->resolveCurrentFeePerPerson($tournament, max(1, $tournament->participants()->where('is_confirmed', true)->count())),
                    'amount_due' => $this->resolveCurrentFeePerPerson($tournament, max(1, $tournament->participants()->where('is_confirmed', true)->count())),
                    'amount_paid' => 0,
                    'status' => MiniParticipantPayment::STATUS_PENDING,
                ]
            );

            if ($payment->reminded_at && $payment->reminded_at->gt(now()->subHours(12))) {
                $cooldownSkipped[] = [
                    'participant_id' => $participant->id,
                    'name' => $this->participantDisplayName($participant),
                    'message' => 'Đã nhắc lúc ' . $payment->reminded_at->timezone('Asia/Ho_Chi_Minh')->format('H:i'),
                ];

                continue;
            }

            $payment->update(['reminded_at' => now()]);

            if ($participant->user) {
                $this->notifyUsersExceptActor(
                    [$participant->user],
                    $actorId,
                    'mini_tournament_payment_reminder',
                    'Nhắc đóng tiền kèo đấu',
                    "Vui lòng hoàn tất khoản phí cho kèo {$tournament->name}.",
                    ['mini_tournament_id' => $tournament->id]
                );
            }

            $reminded[] = $participant->id;
        }

        return ResponseHelper::success([
            'reminded' => $reminded,
            'cooldown_skipped' => $cooldownSkipped,
        ], 'Đã xử lý nhắc thanh toán');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/share-to-chat
     * Gửi tóm tắt sổ tiền vào Chat kèo (chỉ gửi khi bấm).
     */
    public function shareToChat(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền gửi tóm tắt sổ tiền vào chat', 403);
        }

        $ledgerResponse = $this->ledger($request, $id)->getData(true);
        $data = $ledgerResponse['data'] ?? [];
        $summary = $data['summary'] ?? [];
        $unpaidNames = collect($data['unpaid'] ?? [])->pluck('name')->all();

        $totalHeldFormatted = number_format((int) ($summary['total_held'] ?? 0), 0, ',', '.') . 'đ';
        $content = "Tóm tắt sổ tiền: Đã nhận {$totalHeldFormatted}.";
        if (!empty($unpaidNames)) {
            $content .= "\nChưa trả (" . count($unpaidNames) . '): ' . implode(', ', $unpaidNames);
        } else {
            $content .= "\nTất cả người chơi đã hoàn tất.";
        }

        $message = MiniTournamentMessage::create([
            'mini_tournament_id' => $tournament->id,
            'user_id' => $actorId,
            'type' => 'text',
            'content' => $content,
            'meta' => [
                'event' => 'ledger_summary',
                'total_held' => (int) ($summary['total_held'] ?? 0),
                'missing_count' => (int) ($summary['missing_count'] ?? 0),
            ],
        ]);

        return ResponseHelper::success([
            'message' => $message,
        ], 'Đã gửi tóm tắt sổ tiền vào chat');
    }

    /**
     * POST /api/mini-tournaments/{id}/refunds
     * Tạo khoản "Cần hoàn lại" cho người đã trả tiền (Màn 4B).
     */
    public function createRefund(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền tạo khoản hoàn tiền', 403);
        }

        $validated = $request->validate([
            'participant_id' => 'required|integer',
            'amount' => 'sometimes|nullable|integer|min:1',
            'reason' => 'sometimes|nullable|string|in:removed_by_host,player_left,event_cancelled,overpayment',
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        $participant = MiniParticipant::withTrashed()
            ->with('user:id,full_name')
            ->where('mini_tournament_id', $tournament->id)
            ->find((int) $validated['participant_id']);

        if (!$participant) {
            return ResponseHelper::error('Không tìm thấy thành viên trong kèo đấu này', 404);
        }

        $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
            ->where('participant_id', $participant->id)
            ->orderByDesc('id')
            ->first();

        $paidAmount = $payment
            ? (int) ($payment->amount_paid > 0 ? $payment->amount_paid : ($payment->isConfirmed() ? $payment->amount : 0))
            : 0;
        $dueAmount = $payment ? (int) $payment->amount_due : 0;
        $surplus = max(0, $paidAmount - $dueAmount);

        $refundAmount = array_key_exists('amount', $validated) && $validated['amount'] !== null
            ? (int) $validated['amount']
            : ($surplus > 0 ? $surplus : $paidAmount);

        if ($refundAmount <= 0) {
            return ResponseHelper::error('Thành viên chưa có khoản đã thanh toán để hoàn lại', 422);
        }

        $reason = $validated['reason']
            ?? ($surplus > 0 ? MiniTournamentRefund::REASON_OVERPAYMENT : MiniTournamentRefund::REASON_PLAYER_LEFT);

        $refund = MiniTournamentRefund::create([
            'mini_tournament_id' => $tournament->id,
            'participant_id' => $participant->id,
            'user_id' => $participant->user_id,
            'payment_id' => $payment?->id,
            'participant_name' => $this->participantDisplayName($participant),
            'amount' => $refundAmount,
            'payment_method' => $payment?->payment_method,
            'reason' => $reason,
            'status' => MiniTournamentRefund::STATUS_PENDING,
            'note' => $validated['note'] ?? null,
        ]);

        $this->audit->record(
            $tournament->id,
            $actorId,
            'refund_created',
            'mini_tournament_refund',
            $refund->id,
            null,
            [
                'participant_id' => $participant->id,
                'amount' => $refundAmount,
                'reason' => $reason,
            ]
        );

        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        return ResponseHelper::success([
            'refund' => $refund->fresh(),
        ], 'Đã tạo khoản cần hoàn tiền', 201);
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/settle-balance/{paymentId}
     * Xử lý chênh lệch tiền sau khi chia lại sân / sửa phí (Màn 4B):
     * - action = return_surplus ("Đã trả lại phần dư" khi balance_diff > 0)
     * - action = collect_shortfall ("Đã thu thêm" khi balance_diff < 0)
     * Nếu không truyền action, BE tự xác định theo dấu của balance_diff.
     */
    public function settleBalance(Request $request, int $id, int $paymentId)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền xử lý chênh lệch tiền', 403);
        }

        $payment = MiniParticipantPayment::with('participant.user:id,full_name')
            ->where('mini_tournament_id', $tournament->id)
            ->find($paymentId);

        if (!$payment) {
            return ResponseHelper::error('Khoản thanh toán không tồn tại', 404);
        }

        $validated = $request->validate([
            'action' => 'sometimes|nullable|string|in:return_surplus,collect_shortfall',
            'amount' => 'sometimes|nullable|integer|min:1',
            'payment_method' => 'sometimes|nullable|string|in:cash,transfer',
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        $confirmedCount = max(1, $tournament->participants()->where('is_confirmed', true)->count());
        $amountDue = $payment->amount_due > 0
            ? (int) $payment->amount_due
            : ($payment->payment_method === MiniParticipantPayment::METHOD_EXEMPT ? 0 : $this->resolveCurrentFeePerPerson($tournament, $confirmedCount));
        $amountPaid = (int) ($payment->amount_paid > 0 ? $payment->amount_paid : ($payment->isConfirmed() ? $payment->amount : 0));
        $balanceDiff = $amountPaid - $amountDue;

        if ($balanceDiff === 0) {
            return ResponseHelper::error('Khoản thanh toán đã khớp, không có phần dư hoặc thiếu', 422);
        }

        $action = $validated['action'] ?? ($balanceDiff > 0 ? 'return_surplus' : 'collect_shortfall');

        if ($action === 'return_surplus' && $balanceDiff < 0) {
            return ResponseHelper::error('Thành viên đang đóng thiếu, không có phần dư để trả lại', 422);
        }
        if ($action === 'collect_shortfall' && $balanceDiff > 0) {
            return ResponseHelper::error('Thành viên đang đóng dư, không có phần thiếu để thu thêm', 422);
        }

        $maxSettle = abs($balanceDiff);
        $settledAmount = array_key_exists('amount', $validated) && $validated['amount'] !== null
            ? min((int) $validated['amount'], $maxSettle)
            : $maxSettle;

        $refund = null;

        DB::transaction(function () use ($tournament, $payment, $action, $settledAmount, $amountDue, $amountPaid, $actorId, $validated, &$refund) {
            $before = $payment->only(['amount', 'amount_due', 'amount_paid', 'payment_method']);

            if ($action === 'return_surplus') {
                $newPaid = max(0, $amountPaid - $settledAmount);
                $payment->update([
                    'amount' => $newPaid,
                    'amount_due' => $amountDue,
                    'amount_paid' => $newPaid,
                    'recorded_by' => $actorId,
                    'admin_note' => $validated['note'] ?? $payment->admin_note,
                ]);

                $participant = $payment->participant;
                $refund = MiniTournamentRefund::create([
                    'mini_tournament_id' => $tournament->id,
                    'participant_id' => $payment->participant_id,
                    'user_id' => $payment->user_id,
                    'payment_id' => $payment->id,
                    'participant_name' => $participant ? $this->participantDisplayName($participant) : 'Thành viên',
                    'amount' => $settledAmount,
                    'payment_method' => $validated['payment_method'] ?? $payment->payment_method,
                    'reason' => MiniTournamentRefund::REASON_OVERPAYMENT,
                    'status' => MiniTournamentRefund::STATUS_REFUNDED,
                    'resolved_by' => $actorId,
                    'resolved_at' => now(),
                    'note' => $validated['note'] ?? 'Đã trả lại phần dư',
                ]);

                $this->audit->record(
                    $tournament->id,
                    $actorId,
                    'balance_surplus_returned',
                    'mini_participant_payment',
                    $payment->id,
                    $before,
                    ['amount_paid' => $newPaid, 'settled_amount' => $settledAmount, 'refund_id' => $refund->id]
                );
            } else {
                $newPaid = $amountPaid + $settledAmount;
                $payment->update([
                    'amount' => $newPaid,
                    'amount_due' => $amountDue,
                    'amount_paid' => $newPaid,
                    'status' => MiniParticipantPayment::STATUS_CONFIRMED,
                    'payment_method' => $validated['payment_method'] ?? $payment->payment_method ?? MiniParticipantPayment::METHOD_CASH,
                    'recorded_by' => $actorId,
                    'confirmed_by' => $actorId,
                    'confirmed_at' => $payment->confirmed_at ?? now(),
                    'admin_note' => $validated['note'] ?? $payment->admin_note,
                ]);

                if ($payment->participant_id) {
                    MiniParticipant::where('id', $payment->participant_id)
                        ->update(['payment_status' => PaymentStatusEnum::CONFIRMED->value]);
                }

                $this->audit->record(
                    $tournament->id,
                    $actorId,
                    'balance_shortfall_collected',
                    'mini_participant_payment',
                    $payment->id,
                    $before,
                    ['amount_paid' => $newPaid, 'settled_amount' => $settledAmount]
                );
            }
        });

        $payment->refresh();
        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        $newDiff = (int) $payment->amount_paid - (int) $payment->amount_due;

        return ResponseHelper::success([
            'action' => $action,
            'settled_amount' => $settledAmount,
            'amount_due' => (int) $payment->amount_due,
            'amount_paid' => (int) $payment->amount_paid,
            'balance_diff' => $newDiff,
            'payment' => $payment,
            'refund' => $refund,
        ], $action === 'return_surplus' ? 'Đã trả lại phần dư thành công' : 'Đã ghi nhận thu thêm thành công');
    }

    /**
     * PATCH /api/mini-tournaments/{id}/refunds/{refundId}
     * Xử lý khoản hoàn: refunded (Đã hoàn) | kept (Giữ lại).
     */
    public function resolveRefund(Request $request, int $id, int $refundId)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền xử lý khoản hoàn tiền', 403);
        }

        $refund = MiniTournamentRefund::where('mini_tournament_id', $tournament->id)->find($refundId);
        if (!$refund) {
            return ResponseHelper::error('Khoản hoàn không tồn tại', 404);
        }

        $validated = $request->validate([
            'action' => 'required|string|in:refunded,kept',
            'note' => 'sometimes|nullable|string|max:500',
        ]);

        $before = $refund->only(['status', 'note']);
        $refund->update([
            'status' => $validated['action'],
            'resolved_by' => $actorId,
            'resolved_at' => now(),
            'note' => $validated['note'] ?? $refund->note,
        ]);

        $this->audit->record(
            $tournament->id,
            $actorId,
            'refund_resolved',
            'mini_tournament_refund',
            $refund->id,
            $before,
            ['status' => $validated['action'], 'note' => $refund->note]
        );

        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        return ResponseHelper::success([
            'refund' => $refund->fresh(),
        ], 'Đã cập nhật khoản hoàn tiền');
    }

    /**
     * POST /api/mini-tournaments/{id}/ledger/undo
     * Hoàn tác ghi nhận tiền trong cửa sổ 6s (TTL 15s) theo undo_token trả về từ record-payment.
     */
    public function undo(Request $request, int $id)
    {
        $tournament = MiniTournament::find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canManageMoney($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền hoàn tác thao tác tiền', 403);
        }

        $validated = $request->validate([
            'undo_token' => 'required|string',
        ]);

        $record = $this->undoService->consumeToken($tournament->id, $validated['undo_token']);
        if (!$record || ($record['action'] ?? '') !== 'record_payment') {
            return ResponseHelper::error('Mã hoàn tác đã hết hạn hoặc không hợp lệ', 410);
        }

        $revertedIds = [];

        DB::transaction(function () use ($tournament, $record, &$revertedIds) {
            foreach ($record['payload']['snapshots'] ?? [] as $snap) {
                $payment = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                    ->find($snap['payment_id'] ?? 0);
                if (!$payment) {
                    continue;
                }

                if (empty($snap['existed'])) {
                    $pid = $payment->participant_id;
                    $payment->delete();
                    if ($pid) {
                        MiniParticipant::where('id', $pid)
                            ->update(['payment_status' => PaymentStatusEnum::PENDING->value]);
                    }
                } else {
                    $before = $snap['before'] ?? [];
                    $payment->update($before);
                    if ($payment->participant_id) {
                        $statusVal = ($before['status'] ?? null) === MiniParticipantPayment::STATUS_CONFIRMED
                            ? PaymentStatusEnum::CONFIRMED->value
                            : PaymentStatusEnum::PENDING->value;
                        MiniParticipant::where('id', $payment->participant_id)
                            ->update(['payment_status' => $statusVal]);
                    }
                }
                $revertedIds[] = $snap['payment_id'];
            }
        });

        $this->broadcastTournamentUpdated($tournament->id, ['money']);

        return ResponseHelper::success([
            'reverted_payment_ids' => $revertedIds,
        ], 'Hoàn tác ghi nhận thanh toán thành công');
    }

    private function resolveCurrentFeePerPerson(MiniTournament $tournament, int $confirmedCount): int
    {
        if (!$tournament->has_fee) {
            return 0;
        }
        if ($tournament->final_fee_per_person !== null) {
            return (int) $tournament->final_fee_per_person;
        }
        if ($tournament->auto_split_fee) {
            return $confirmedCount > 0 ? $this->roundUpToThousand($tournament->fee_amount / $confirmedCount) : 0;
        }

        return (int) ($tournament->fee_amount ?? 0);
    }

    private function roundUpToThousand(float $amount): int
    {
        if ($amount <= 0) {
            return 0;
        }

        return (int) (ceil($amount / 1000) * 1000);
    }
}
