<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatusEnum;
use App\Events\SuperAdmin\PaymentConfirmed;
use App\Helpers\ResponseHelper;
use App\Http\Resources\TournamentParticipantPaymentResource;
use App\Http\Resources\UserListResource;
use App\Models\Participant;
use App\Models\Tournament;
use App\Models\TournamentFundCollection;
use App\Models\TournamentFundContribution;
use App\Models\TournamentParticipantPayment;
use App\Models\TournamentStaff;
use App\Models\User;
use App\Notifications\TournamentPaymentConfirmedNotification;
use App\Services\BadgeService;
use App\Services\ImageOptimizationService;
use App\Services\TournamentFundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class TournamentPaymentController extends Controller
{
    public function __construct(
        protected TournamentFundService $fundService,
        protected ImageOptimizationService $imageService
    ) {}

    protected function authorizeAdmin(Tournament $tournament): ?JsonResponse
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }
        if (!$tournament->hasOrganizerOrStaff($userId)) {
            return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này', 403);
        }

        return null;
    }

    /**
     * GET /api/tournaments/{id}/payments
     * Lấy danh sách thanh toán cho admin/BTC
     */
    public function index(int $tournamentId)
    {
        $currentUserId = Auth::id();
        if (!$currentUserId) {
            return ResponseHelper::error('Bạn cần đăng nhập để xem thông tin thanh toán', 401);
        }

        $tournament = Tournament::with([
            'staff',
        ])->find($tournamentId);

        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        $isOrganizer = $tournament->hasOrganizerOrStaff($currentUserId)
            || (int) $tournament->created_by === (int) $currentUserId
            || User::isAppAdmin((int) $currentUserId);

        if (!$isOrganizer) {
            $isParticipant = $tournament->participants()
                ->where('user_id', $currentUserId)
                ->exists();
            if (!$isParticipant) {
                return ResponseHelper::error('Bạn không có quyền xem danh sách thanh toán của giải đấu này', 403);
            }
        }

        $organizerIds = $tournament->staff
            ->filter(fn ($s) => $s->role === TournamentStaff::ROLE_ORGANIZER)
            ->pluck('user_id')
            ->toArray();

        $participantCount = $tournament->participants()->where('is_confirmed', true)->count();
        $qrUrl = $tournament->qr_code_url;

        // Preload payments: BTC thấy toàn bộ, người chơi chỉ thấy khoản của mình (và khách mình bảo lãnh)
        $paymentsQuery = TournamentParticipantPayment::with([
            'user',
            'confirmer',
            'participant',
            'participant.guarantor',
        ])
            ->where('tournament_id', $tournamentId)
            ->orderBy('created_at', 'desc');

        if (!$isOrganizer) {
            $paymentsQuery->where(function ($q) use ($currentUserId) {
                $q->where('user_id', $currentUserId)
                    ->orWhereHas('participant', fn ($pq) => $pq->where('guarantor_user_id', $currentUserId));
            });
        }

        $allPayments = $paymentsQuery->get();

        $feePerPerson = $this->calculateFeePerPerson($tournament);

        // Auto-confirm payments cho organizers và guests được sponsor bởi organizer (chỉ chạy khi BTC truy cập)
        if ($isOrganizer) {
            $pendingPayments = $allPayments->filter(fn ($p) => $p->status === TournamentParticipantPayment::STATUS_PENDING);

            $autoConfirmPayments = $pendingPayments->filter(function ($payment) use ($organizerIds) {
                if (in_array($payment->user_id, $organizerIds)) {
                    return true;
                }
                if ($payment->participant && $payment->participant->is_guest) {
                    $guarantorId = $payment->participant->guarantor_user_id;

                    return $guarantorId && in_array($guarantorId, $organizerIds);
                }

                return false;
            });

            if ($autoConfirmPayments->isNotEmpty()) {
                $autoConfirmIds = $autoConfirmPayments->pluck('id')->toArray();
                TournamentParticipantPayment::whereIn('id', $autoConfirmIds)
                    ->update([
                        'status' => TournamentParticipantPayment::STATUS_CONFIRMED,
                        'confirmed_at' => now(),
                        'confirmed_by' => Auth::id(),
                        'paid_at' => now(),
                    ]);
                // Refresh lại payments đã được update
                $autoConfirmPayments->each(fn ($p) => $p->refresh());
            }

            // Tạo payment record cho organizers chưa có
            if (!empty($organizerIds) && $tournament->has_fee) {
                $existingOrgPayments = $allPayments->whereIn('user_id', $organizerIds)->pluck('user_id')->toArray();
                $missingOrgIds = array_diff($organizerIds, $existingOrgPayments);

                if (!empty($missingOrgIds)) {
                    $orgParticipants = Participant::where('tournament_id', $tournamentId)
                        ->whereIn('user_id', $missingOrgIds)
                        ->where('is_confirmed', true)
                        ->get()
                        ->keyBy('user_id');

                    $newPayments = [];
                    foreach ($missingOrgIds as $orgId) {
                        if (isset($orgParticipants[$orgId])) {
                            $participant = $orgParticipants[$orgId];
                            $newPayments[] = [
                                'tournament_id' => $tournamentId,
                                'participant_id' => $participant->id,
                                'user_id' => $orgId,
                                'amount' => $feePerPerson,
                                'status' => TournamentParticipantPayment::STATUS_CONFIRMED,
                                'paid_at' => now(),
                                'confirmed_at' => now(),
                                'confirmed_by' => Auth::id(),
                                'admin_note' => 'Auto tạo: chủ kèo mặc định đã đóng tiền',
                            ];
                        }
                    }

                    if (!empty($newPayments)) {
                        TournamentParticipantPayment::insert($newPayments);
                        // Load lại payments để include trong response
                        $newPaymentIds = TournamentParticipantPayment::whereIn('user_id', $missingOrgIds)
                            ->where('tournament_id', $tournamentId)
                            ->pluck('id')
                            ->toArray();
                        $newPaymentsReloaded = TournamentParticipantPayment::with([
                            'user',
                            'confirmer',
                            'participant',
                            'participant.guarantor',
                        ])
                            ->whereIn('id', $newPaymentIds)
                            ->get();
                        $allPayments = $allPayments->merge($newPaymentsReloaded);
                    }
                }
            }
        }

        // Lọc payments theo status (đã bao gồm các payments vừa được auto-confirm)
        $pendingPayments = $allPayments->filter(fn ($p) => $p->status === TournamentParticipantPayment::STATUS_PENDING);
        $paidPayments = $allPayments->filter(fn ($p) => $p->status === TournamentParticipantPayment::STATUS_PAID);
        $confirmedPayments = $allPayments->filter(fn ($p) => $p->status === TournamentParticipantPayment::STATUS_CONFIRMED);
        $rejectedPayments = $allPayments->filter(fn ($p) => $p->status === TournamentParticipantPayment::STATUS_REJECTED);

        // Preload badges
        $paymentUserIds = $allPayments->pluck('user_id')
            ->merge($allPayments->pluck('confirmed_by'))
            ->filter()
            ->unique()
            ->toArray();
        $badgeService = app(BadgeService::class);
        $batchBadges = $badgeService->getBatchUserBadges($paymentUserIds);
        request()->attributes->set('batch_badges', $batchBadges);

        // Preload guest statuses
        $participantUserIds = $allPayments
            ->pluck('participant')
            ->filter()
            ->pluck('user_id')
            ->filter()
            ->unique()
            ->toArray();
        UserListResource::preloadTournamentGuestStatuses($tournamentId, $participantUserIds);

        $totalExpected = 0;
        if ($tournament->has_fee) {
            if ($tournament->auto_split_fee) {
                $totalExpected = $confirmedPayments->sum('amount');
            } else {
                $memberParticipantCount = max(0, $participantCount - count($organizerIds));
                $totalExpected = $tournament->fee_per_person * $memberParticipantCount;
            }
        }

        $data = [
            'tournament_id' => $tournament->id,
            'payment_config' => [
                'has_fee' => $tournament->has_fee,
                'auto_split_fee' => $tournament->auto_split_fee,
                'fee_amount' => $tournament->fee_amount ?? 0,
                'fee_per_person' => $tournament->fee_per_person,
                'final_fee_per_person' => $tournament->final_fee_per_person,
                'auto_approve' => $tournament->auto_approve,
                'fee_description' => $tournament->fee_description,
                'qr_code_url' => $qrUrl,
            ],
            'summary' => [
                'total_participants' => $participantCount,
                'total_expected' => $totalExpected,
                'total_collected' => $confirmedPayments->sum('amount'),
                'total_pending' => $pendingPayments->count(),
                'total_awaiting_confirmation' => $paidPayments->count(),
                'total_confirmed' => $confirmedPayments->count(),
                'total_rejected' => $rejectedPayments->count(),
            ],
            'payments' => TournamentParticipantPaymentResource::collection($allPayments),
            'pending_payments' => TournamentParticipantPaymentResource::collection($pendingPayments->values()),
            'awaiting_confirmation_payments' => TournamentParticipantPaymentResource::collection($paidPayments->values()),
            'confirmed_payments' => TournamentParticipantPaymentResource::collection($confirmedPayments->values()),
        ];

        UserListResource::clearBatchGuestStatuses();

        return ResponseHelper::success($data, 'Lấy danh sách thanh toán thành công');
    }

    /**
     * GET /api/tournaments/{id}/my-payment
     * Lấy thanh toán của người dùng hiện tại
     */
    public function myPayment(int $tournamentId)
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        $payment = TournamentParticipantPayment::where('tournament_id', $tournamentId)
            ->where('user_id', $userId)
            ->first();

        // Check if user is organizer
        $isOrganizer = $tournament->hasOrganizerOrStaff($userId);

        // Auto-confirm for organizers
        if ($payment && $payment->status === TournamentParticipantPayment::STATUS_PENDING && $isOrganizer) {
            $this->fundService->confirmPayment($payment, Auth::user());
            $payment->refresh();
        }

        $qrUrl = $tournament->qr_code_url; // uses model's getQrCodeUrlAttribute() accessor

        $data = [
            'payment' => $payment ? new TournamentParticipantPaymentResource($payment) : null,
            'payment_config' => [
                'has_fee' => $tournament->has_fee,
                'auto_split_fee' => $tournament->auto_split_fee,
                'fee_amount' => $tournament->fee_amount ?? 0,
                'fee_per_person' => $tournament->fee_per_person,
                'final_fee_per_person' => $tournament->final_fee_per_person,
                'auto_approve' => $tournament->auto_approve,
                'auto_payment_created' => $tournament->auto_payment_created,
                'fee_description' => $tournament->fee_description,
                'qr_code_url' => $qrUrl,
            ],
            'tournament' => [
                'id' => $tournament->id,
                'name' => $tournament->name,
                'has_financial_management' => $tournament->has_financial_management,
                'has_fee' => $tournament->has_fee,
                'fee_amount' => $tournament->fee_amount,
                'qr_code_url' => $qrUrl,
                'fee_description' => $tournament->fee_description,
                'included_in_club_fund' => $tournament->included_in_club_fund,
                'final_fee_per_person' => $tournament->final_fee_per_person,
                'auto_approve' => $tournament->auto_approve,
                'auto_payment_created' => $tournament->auto_payment_created,
            ],
        ];

        return ResponseHelper::success($data, 'Lấy thanh toán thành công');
    }

    /**
     * POST /api/tournaments/{id}/payments
     * Thành viên nộp receipt thanh toán
     *
     * Hỗ trợ:
     * - Đóng tiền cho bản thân
     * - Đóng tiền cho guests (khi có guest_ids)
     * - Auto-approve nếu tournament.auto_approve = true
     * - Ngăn thanh toán sớm khi auto_split_fee nhưng chưa lock fee
     */
    public function store(Request $request, int $tournamentId)
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if (!$tournament->has_financial_management) {
            return ResponseHelper::error('Giải đấu không bật quản lý tài chính', 422);
        }

        if (!$tournament->has_fee) {
            return ResponseHelper::error('Giải đấu miễn phí, không cần thanh toán', 422);
        }

        // Ngăn thanh toán sớm khi auto_split_fee nhưng chưa lock fee
        if ($tournament->auto_split_fee && !$tournament->auto_payment_created) {
            return ResponseHelper::error(
                'Giải đấu đang cài đặt chia tiền tự động, chỉ được thanh toán khi giải đấu đã bắt đầu',
                400
            );
        }

        $validated = $request->validate([
            'receipt_image' => 'nullable',
            'note' => 'nullable|string|max:500',
            'guest_ids' => 'nullable|array',
            'guest_ids.*' => 'integer|exists:participants,id',
        ]);

        // Tính feePerPerson
        $feePerPerson = $this->calculateFeePerPerson($tournament);

        // Handle receipt image
        $receiptImage = $validated['receipt_image'] ?? null;
        if ($request->hasFile('receipt_image')) {
            $receiptImage = $this->imageService->optimize(
                $request->file('receipt_image'),
                'tournament_payments/receipts'
            );
        }

        $guestIds = $validated['guest_ids'] ?? [];

        // Tìm participant của user hiện tại
        $participant = Participant::where('tournament_id', $tournamentId)
            ->where('user_id', $userId)
            ->first();

        // Validate guest_ids nếu có
        if (!empty($guestIds)) {
            $validGuests = Participant::whereIn('id', $guestIds)
                ->where('guarantor_user_id', $userId)
                ->where('is_guest', true)
                ->whereIn('payment_status', [
                    PaymentStatusEnum::PENDING->value,
                    TournamentParticipantPayment::STATUS_REJECTED,
                ])
                ->pluck('id')
                ->toArray();
            $guestIds = $validGuests;
        }

        DB::beginTransaction();
        try {
            $payments = [];

            if (!empty($guestIds)) {
                // Khi auto_split_fee = true: thanh toán cho cả user + guests trong 1 request
                // Khi auto_split_fee = false: chỉ thanh toán cho guests
                $paymentStatus = $tournament->auto_approve
                    ? TournamentParticipantPayment::STATUS_CONFIRMED
                    : TournamentParticipantPayment::STATUS_PAID;

                if ($tournament->auto_split_fee && $participant) {
                    // Cập nhật payment của chính user
                    $existingPayment = TournamentParticipantPayment::where('tournament_id', $tournamentId)
                        ->where('user_id', $userId)
                        ->first();

                    if ($existingPayment) {
                        if ($existingPayment->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                            DB::rollBack();

                            return ResponseHelper::error('Thanh toán của bạn đã được xác nhận, không thể cập nhật', 400);
                        }
                        $existingPayment->update([
                            'amount' => $feePerPerson,
                            'status' => $paymentStatus,
                            'receipt_image' => $receiptImage,
                            'note' => $validated['note'] ?? null,
                            'paid_at' => now(),
                            'admin_note' => null,
                            'confirmed_at' => $tournament->auto_approve ? now() : null,
                            'confirmed_by' => $tournament->auto_approve ? $userId : null,
                        ]);
                        $existingPayment->load(['user', 'confirmer']);
                        $payments[] = $existingPayment;
                    } else {
                        $myPayment = TournamentParticipantPayment::create([
                            'tournament_id' => $tournamentId,
                            'participant_id' => $participant->id,
                            'user_id' => $userId,
                            'amount' => $feePerPerson,
                            'status' => $paymentStatus,
                            'receipt_image' => $receiptImage,
                            'note' => $validated['note'] ?? null,
                            'paid_at' => now(),
                            'confirmed_at' => $tournament->auto_approve ? now() : null,
                            'confirmed_by' => $tournament->auto_approve ? $userId : null,
                        ]);
                        $myPayment->load(['user', 'confirmer']);
                        $payments[] = $myPayment;
                    }

                    if ($tournament->auto_approve) {
                        $participant->update([
                            'is_confirmed' => true,
                            'payment_status' => PaymentStatusEnum::CONFIRMED,
                        ]);
                    }
                }

                // Cập nhật payment của từng guest
                $guests = Participant::whereIn('id', $guestIds)->get();
                foreach ($guests as $guest) {
                    $existingGuestPayment = TournamentParticipantPayment::where('tournament_id', $tournamentId)
                        ->where('participant_id', $guest->id)
                        ->first();

                    if ($existingGuestPayment) {
                        if ($existingGuestPayment->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                            DB::rollBack();

                            return ResponseHelper::error("Thanh toán cho guest {$guest->guest_name} đã được xác nhận", 400);
                        }
                        $existingGuestPayment->update([
                            'amount' => $feePerPerson,
                            'status' => $paymentStatus,
                            'receipt_image' => $receiptImage,
                            'note' => "Guest {$guest->guest_name}" . ($guest->guest_phone ? " - {$guest->guest_phone}" : ''),
                            'paid_at' => now(),
                            'admin_note' => null,
                            'confirmed_at' => $tournament->auto_approve ? now() : null,
                            'confirmed_by' => $tournament->auto_approve ? $userId : null,
                        ]);
                        $existingGuestPayment->load(['user', 'confirmer']);
                        $payments[] = $existingGuestPayment;
                    } else {
                        $existingGuestPayment = TournamentParticipantPayment::create([
                            'tournament_id' => $tournamentId,
                            'participant_id' => $guest->id,
                            'user_id' => $guest->user_id,
                            'amount' => $feePerPerson,
                            'status' => $paymentStatus,
                            'receipt_image' => $receiptImage,
                            'note' => "Guest {$guest->guest_name}" . ($guest->guest_phone ? " - {$guest->guest_phone}" : ''),
                            'paid_at' => now(),
                            'confirmed_at' => $tournament->auto_approve ? now() : null,
                            'confirmed_by' => $tournament->auto_approve ? $userId : null,
                        ]);
                        $existingGuestPayment->load(['user', 'confirmer']);
                        $payments[] = $existingGuestPayment;
                    }
                }

                // Cập nhật payment_status cho guests
                $guestPaymentStatus = $tournament->auto_approve
                    ? PaymentStatusEnum::CONFIRMED->value
                    : PaymentStatusEnum::WAITING_CONFIRM->value;
                Participant::whereIn('id', $guestIds)
                    ->update(['payment_status' => $guestPaymentStatus]);

                DB::commit();

                // Sync TournamentFundContribution khi auto_approve = true
                if ($tournament->auto_approve && $tournament->tournament_fund_collection_id) {
                    foreach ($payments as $p) {
                        if ($p->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                            TournamentFundContribution::where('tournament_fund_collection_id', $tournament->tournament_fund_collection_id)
                                ->where('user_id', $p->user_id)
                                ->update(['status' => 'confirmed']);
                            PaymentConfirmed::dispatch($tournamentId, $p->id, $p->amount, $p->user_id);
                        }
                    }
                }

                $message = $tournament->auto_approve
                    ? ($tournament->auto_split_fee
                        ? 'Thanh toán cho bản thân và guest thành công, đã được xác nhận'
                        : 'Thanh toán cho guest thành công, đã được xác nhận')
                    : ($tournament->auto_split_fee
                        ? 'Thanh toán cho bản thân và guest thành công, chờ BTC xác nhận'
                        : 'Thanh toán cho guest thành công, chờ BTC xác nhận');

                return ResponseHelper::success(
                    TournamentParticipantPaymentResource::collection(collect($payments)),
                    $message
                );
            }

            // Không có guest_ids: xử lý thanh toán của user
            $existingPayment = TournamentParticipantPayment::where('tournament_id', $tournamentId)
                ->where('user_id', $userId)
                ->first();

            if ($existingPayment) {
                if ($existingPayment->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                    DB::rollBack();

                    return ResponseHelper::error('Thanh toán đã được xác nhận, không thể cập nhật', 400);
                }

                $newStatus = $tournament->auto_approve
                    ? TournamentParticipantPayment::STATUS_CONFIRMED
                    : TournamentParticipantPayment::STATUS_PAID;

                $existingPayment->update([
                    'amount' => $feePerPerson,
                    'status' => $newStatus,
                    'receipt_image' => $receiptImage,
                    'note' => $validated['note'] ?? null,
                    'paid_at' => now(),
                    'admin_note' => null,
                    'confirmed_at' => $tournament->auto_approve ? now() : null,
                    'confirmed_by' => $tournament->auto_approve ? $userId : null,
                ]);

                if ($participant) {
                    if ($tournament->auto_approve) {
                        $participant->update([
                            'is_confirmed' => true,
                            'payment_status' => PaymentStatusEnum::CONFIRMED,
                        ]);
                    } else {
                        $participant->update([
                            'payment_status' => PaymentStatusEnum::WAITING_CONFIRM,
                        ]);
                    }
                }

                $payment = $existingPayment;
            } else {
                $newStatus = $tournament->auto_approve
                    ? TournamentParticipantPayment::STATUS_CONFIRMED
                    : TournamentParticipantPayment::STATUS_PAID;

                $payment = TournamentParticipantPayment::create([
                    'tournament_id' => $tournamentId,
                    'participant_id' => $participant?->id,
                    'user_id' => $userId,
                    'amount' => $feePerPerson,
                    'status' => $newStatus,
                    'receipt_image' => $receiptImage,
                    'note' => $validated['note'] ?? null,
                    'paid_at' => now(),
                    'confirmed_at' => $tournament->auto_approve ? now() : null,
                    'confirmed_by' => $tournament->auto_approve ? $userId : null,
                ]);

                if ($participant) {
                    if ($tournament->auto_approve) {
                        $participant->update([
                            'is_confirmed' => true,
                            'payment_status' => PaymentStatusEnum::CONFIRMED,
                        ]);
                    } else {
                        $participant->update([
                            'payment_status' => PaymentStatusEnum::WAITING_CONFIRM,
                        ]);
                    }
                }
            }

            DB::commit();

            // Sync TournamentFundContribution khi auto_approve = true
            if ($tournament->auto_approve && $tournament->tournament_fund_collection_id && $payment->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                TournamentFundContribution::where('tournament_fund_collection_id', $tournament->tournament_fund_collection_id)
                    ->where('user_id', $payment->user_id)
                    ->update(['status' => 'confirmed']);
                PaymentConfirmed::dispatch($tournamentId, $payment->id, $payment->amount, $payment->user_id);
                $payment->user->notify(new TournamentPaymentConfirmedNotification($payment));
            }

            $message = $tournament->auto_approve
                ? 'Thanh toán thành công, đã được xác nhận'
                : 'Thanh toán thành công, chờ BTC xác nhận';

            return ResponseHelper::success(
                new TournamentParticipantPaymentResource($payment->load(['user', 'confirmer'])),
                $message
            );
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Throwable $e) {
            DB::rollBack();
            Log::error('TournamentPaymentController::store error', [
                'tournament_id' => $tournamentId,
                'user_id' => $userId,
            ]);

            return ResponseHelper::error('Có lỗi xảy ra khi xử lý thanh toán');
        }
    }

    /**
     * Tính phí mỗi người dựa trên cài đặt tournament
     */
    protected function calculateFeePerPerson(Tournament $tournament): int
    {
        if (!$tournament->has_fee) {
            return 0;
        }

        if ($tournament->auto_split_fee) {
            if ($tournament->final_fee_per_person !== null) {
                return (int) $tournament->final_fee_per_person;
            }
            $participantCount = $tournament->participants()->where('is_confirmed', true)->count();
            if ($participantCount > 0) {
                return (int) round($tournament->fee_amount / $participantCount);
            }

            return 0;
        }

        return (int) ($tournament->fee_amount ?? 0);
    }

    /**
     * POST /api/tournaments/{id}/payments/{pid}/confirm
     * Admin xác nhận thanh toán
     */
    public function confirm(int $tournamentId, int $paymentId)
    {
        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $payment = TournamentParticipantPayment::where('tournament_id', $tournamentId)
            ->where('id', $paymentId)
            ->first();

        if (!$payment) {
            return ResponseHelper::error('Thanh toán không tồn tại', 404);
        }

        if ($payment->isConfirmed()) {
            return ResponseHelper::error('Thanh toán đã được xác nhận trước đó', 422);
        }

        $this->fundService->confirmPayment($payment, auth()->user());

        $payment->load('user', 'confirmer');

        return ResponseHelper::success($payment, 'Xác nhận thanh toán thành công');
    }

    /**
     * POST /api/tournaments/{id}/payments/{pid}/reject
     * Admin từ chối thanh toán
     */
    public function reject(Request $request, int $tournamentId, int $paymentId)
    {
        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:500',
        ]);

        $payment = TournamentParticipantPayment::where('tournament_id', $tournamentId)
            ->where('id', $paymentId)
            ->first();

        if (!$payment) {
            return ResponseHelper::error('Thanh toán không tồn tại', 404);
        }

        $this->fundService->rejectPayment($payment, $validated['reason']);

        $payment->load('user');

        return ResponseHelper::success($payment, 'Từ chối thanh toán thành công');
    }

    /**
     * POST /api/tournaments/{id}/payments/{participantId}/mark-paid
     * Admin đánh dấu thành viên đã thanh toán (không cần receipt)
     */
    public function markPaid(int $tournamentId, int $participantId)
    {
        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $participant = Participant::where('id', $participantId)
            ->where('tournament_id', $tournamentId)
            ->first();
        if (!$participant) {
            return ResponseHelper::error('Thành viên không tồn tại', 404);
        }

        $existingPayment = TournamentParticipantPayment::where('participant_id', $participantId)
            ->where('tournament_id', $tournamentId)
            ->first();

        if ($existingPayment) {
            if ($existingPayment->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                return ResponseHelper::error('Thanh toán đã được xác nhận trước đó', 400);
            }
            $payment = $this->fundService->markPaidManually($tournament, $participant, auth()->user());
        } else {
            $feePerPerson = $this->calculateFeePerPerson($tournament);
            $payment = TournamentParticipantPayment::create([
                'tournament_id' => $tournamentId,
                'participant_id' => $participantId,
                'user_id' => $participant->user_id,
                'amount' => $feePerPerson,
                'status' => TournamentParticipantPayment::STATUS_CONFIRMED,
                'paid_at' => now(),
                'confirmed_at' => now(),
                'confirmed_by' => Auth::id(),
                'admin_note' => 'BTC đánh dấu đã thanh toán',
            ]);

            $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);

            PaymentConfirmed::dispatch($tournamentId, $payment->id, $payment->amount, $participant->user_id);
        }

        $payment->load('user', 'confirmer');

        return ResponseHelper::success($payment, 'Đánh dấu thanh toán thành công');
    }

    /**
     * POST /api/tournaments/{id}/payments/mark-paid-all
     * Admin đánh dấu nhiều thành viên đã thanh toán cùng lúc.
     * Body: { participant_ids: int[] }
     */
    public function markPaidAll(Request $request, int $tournamentId)
    {
        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $tournament = Tournament::findOrFail($tournamentId);
        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $participants = Participant::where('tournament_id', $tournamentId)
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy thành viên nào trong danh sách', 404);
        }

        $confirmed = [];
        $skipped = [];

        DB::transaction(function () use ($tournament, $participants, &$confirmed, &$skipped) {
            foreach ($participants as $participant) {
                $existing = TournamentParticipantPayment::where('participant_id', $participant->id)
                    ->where('tournament_id', $tournament->id)
                    ->first();

                if ($existing && $existing->status === TournamentParticipantPayment::STATUS_CONFIRMED) {
                    $skipped[] = ['participant_id' => $participant->id, 'reason' => 'already_confirmed'];

                    continue;
                }

                if ($existing) {
                    $payment = $this->fundService->markPaidManually($tournament, $participant, auth()->user());
                } else {
                    $feePerPerson = $this->calculateFeePerPerson($tournament);
                    $payment = TournamentParticipantPayment::create([
                        'tournament_id' => $tournament->id,
                        'participant_id' => $participant->id,
                        'user_id' => $participant->user_id,
                        'amount' => $feePerPerson,
                        'status' => TournamentParticipantPayment::STATUS_CONFIRMED,
                        'paid_at' => now(),
                        'confirmed_at' => now(),
                        'confirmed_by' => Auth::id(),
                        'admin_note' => 'BTC đánh dấu đã thanh toán',
                    ]);
                    $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
                    PaymentConfirmed::dispatch($tournament->id, $payment->id, $payment->amount, $participant->user_id);
                }

                $confirmed[] = $participant;
            }
        });

        return ResponseHelper::success([
            'confirmed_count' => count($confirmed),
            'skipped_count' => count($skipped),
            'skipped' => $skipped,
        ], 'Đã đánh dấu thanh toán cho ' . count($confirmed) . ' thành viên');
    }

    /**
     * POST /api/tournaments/{id}/payments/{participantId}/remind
     * Gửi nhắc nhở cho 1 thành viên
     */
    public function remind(int $tournamentId, int $participantId)
    {
        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $participant = Participant::where('id', $participantId)
            ->where('tournament_id', $tournamentId)
            ->first();
        if (!$participant) {
            return ResponseHelper::error('Thành viên không tồn tại', 404);
        }

        $this->fundService->remindUser($tournament, $participant);

        return ResponseHelper::success(null, 'Đã gửi nhắc nhở thành công');
    }

    /**
     * POST /api/tournaments/{id}/payments/remind-all
     * Gửi nhắc nhở cho tất cả thành viên chưa thanh toán
     */
    public function remindAll(int $tournamentId)
    {
        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $reminded = $this->fundService->remindAllPending($tournament);

        return ResponseHelper::success(['count' => count($reminded)], 'Đã gửi nhắc nhở cho ' . count($reminded) . ' thành viên');
    }

    /**
     * GET /api/tournaments/{id}/fund-collection
     * Lấy thông tin fund collection
     */
    public function fundCollection(int $tournamentId)
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        $collection = null;
        if ($tournament->tournament_fund_collection_id) {
            $collection = TournamentFundCollection::with('members', 'contributions')
                ->find($tournament->tournament_fund_collection_id);
        }

        return ResponseHelper::success([
            'tournament' => [
                'id' => $tournament->id,
                'name' => $tournament->name,
                'has_financial_management' => $tournament->has_financial_management,
                'use_club_fund' => $tournament->use_club_fund,
                'included_in_club_fund' => $tournament->included_in_club_fund,
                'club_fund_collection_id' => $tournament->club_fund_collection_id,
                'tournament_fund_collection_id' => $tournament->tournament_fund_collection_id,
            ],
            'collection' => $collection,
        ], 'Lấy thông tin quỹ thành công');
    }
}
