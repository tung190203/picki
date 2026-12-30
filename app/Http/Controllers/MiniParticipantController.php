<?php

namespace App\Http\Controllers;

use App\Enums\ClubMemberRole;
use App\Enums\PaymentStatusEnum;
use App\Events\SuperAdmin\MiniTournamentMemberAdded;
use App\Helpers\ResponseHelper;
use App\Http\Requests\ModifyParticipantGenderRequest;
use App\Http\Requests\ModifyParticipantScoreRequest;
use App\Http\Resources\MiniParticipantResource;
use App\Models\Club\Club;
use App\Models\Club\ClubGuestProfile;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use App\Models\User;
use App\Notifications\MiniTournamentCreatorInvitationNotification;
use App\Notifications\MiniTournamentInvitationNotification;
use App\Notifications\MiniTournamentInviteDeclinedNotification;
use App\Notifications\MiniTournamentJoinConfirmedNotification;
use App\Notifications\MiniTournamentJoinRequestNotification;
use App\Notifications\MiniTournamentMemberJoinedNotification;
use App\Notifications\MiniTournamentRemovedNotification;
use App\Services\MiniTournamentService;
use App\Services\ParticipantScoreService;
use App\Services\Permission\MiniTournamentPermission;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MiniParticipantController extends Controller
{
    private MiniTournamentService $tournamentService;

    public function __construct(MiniTournamentService $tournamentService)
    {
        $this->tournamentService = $tournamentService;
    }

    /**
     * - Filter theo is_confirmed (0/1)
     * - Hỗ trợ phân trang
     */
    public function index(Request $request, $tournamentId)
    {
        $validated = $request->validate([
            'is_confirmed' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);

        $query = MiniParticipant::where('mini_tournament_id', $tournamentId)
            ->withFullRelations()
            ->with('miniTournament');

        if ($request->filled('is_confirmed')) {
            $query->where('is_confirmed', $validated['is_confirmed']);
        }

        $participants = $query->paginate($validated['per_page'] ?? MiniParticipant::PER_PAGE);

        $this->tournamentService->loadPlayedMatchesForParticipants($participants, $tournamentId);

        $data = [
            'participants' => MiniParticipantResource::collection($participants),
        ];

        $meta = [
            'current_page' => $participants->currentPage(),
            'last_page' => $participants->lastPage(),
            'per_page' => $participants->perPage(),
            'total' => $participants->total(),
        ];

        return ResponseHelper::success($data, 'Danh sách người tham gia mini tournament.', 200, $meta);
    }

    /**
     * Người dùng (hoặc team) tự JOIN vào mini tournament.
     * - Check max_players
     * - Nếu auto_approve = true -> is_confirmed = true
     * - Nếu auto_approve = false hoặc is_private = true -> chờ duyệt
     */
    public function join($tournamentId)
    {
        if (!Auth::id()) {
            return ResponseHelper::error('Phiên đăng nhập không hợp lệ. Vui lòng đăng nhập lại.', 401);
        }

        /** @var User $currentUser */
        $currentUser = Auth::user();
        if (!$currentUser) {
            return ResponseHelper::error('Phiên đăng nhập không hợp lệ. Vui lòng đăng nhập lại.', 401);
        }

        $miniTournament = MiniTournament::with('staff')->findOrFail($tournamentId);

        $this->checkMaxPlayers($miniTournament);

        $exists = MiniParticipant::where('mini_tournament_id', $tournamentId)
            ->where('user_id', $currentUser->id)
            ->exists();

        if ($exists) {
            return ResponseHelper::error('Bạn đã tham gia kèo đấu này.', 400);
        }

        // Set payment_status: miễn phí nếu use_club_fund=true, ngược lại dựa vào fee settings
        if ($miniTournament->use_club_fund) {
            $paymentStatus = PaymentStatusEnum::CONFIRMED;
        } elseif ($miniTournament->has_fee && !$miniTournament->auto_split_fee) {
            $paymentStatus = PaymentStatusEnum::PENDING;
        } else {
            $paymentStatus = PaymentStatusEnum::CONFIRMED;
        }

        // #26: Kèo riêng tư bật duyệt tự động (auto_approve = true) vẫn vào luôn khi còn chỗ
        $isAutoJoin = (bool) $miniTournament->auto_approve;
        $isFull = $this->isFull($miniTournament);
        $isConfirmed = $isAutoJoin && !$isFull;
        $slotStatus = $isConfirmed
            ? MiniParticipant::SLOT_CONFIRMED
            : ($isAutoJoin && $isFull ? MiniParticipant::SLOT_WAITLIST : MiniParticipant::SLOT_PENDING);
        $waitlistPos = $slotStatus === MiniParticipant::SLOT_WAITLIST
            ? $this->nextWaitlistPosition($miniTournament)
            : null;

        $participant = DB::transaction(function () use ($tournamentId, $miniTournament, $isConfirmed, $slotStatus, $waitlistPos, $paymentStatus, $currentUser) {
            $participant = MiniParticipant::create([
                'mini_tournament_id' => $tournamentId,
                'user_id' => $currentUser->id,
                'is_confirmed' => $isConfirmed,
                'slot_status' => $slotStatus,
                'waitlist_position' => $waitlistPos,
                'is_invited' => false,
                'payment_status' => $paymentStatus,
            ]);

            if ($miniTournament->has_fee && !$miniTournament->auto_split_fee && !$miniTournament->use_club_fund) {
                MiniParticipantPayment::firstOrCreate(
                    [
                        'mini_tournament_id' => $miniTournament->id,
                        'participant_id' => $participant->id,
                    ],
                    [
                        'user_id' => $currentUser->id,
                        'amount' => $miniTournament->fee_amount,
                        'status' => MiniParticipantPayment::STATUS_PENDING,
                    ]
                );
            }

            if ($isConfirmed) {
                $this->tournamentService->attachUserToMiniTournamentClubFund($miniTournament, $currentUser->id);
            }

            $this->tournamentService->syncClubStaffRoleForParticipant($miniTournament, $currentUser->id);

            return $participant;
        });

        if (!$participant->is_confirmed) {
            $this->notifyOrganizersJoinRequest($miniTournament, $participant);
        }

        if ($participant->is_confirmed) {
            $currentUser?->notify(
                new MiniTournamentJoinConfirmedNotification($participant, $currentUser->id)
            );

            foreach ($miniTournament->staff as $organizer) {
                $organizer->notify(
                    new MiniTournamentMemberJoinedNotification($participant)
                );
            }
        }

        MiniTournamentMemberAdded::dispatch(
            $miniTournament->id,
            $miniTournament->name,
            [
                'id' => $participant->id,
                'user' => [
                    'id' => $currentUser->id,
                    'full_name' => $currentUser->full_name,
                    'avatar_url' => $currentUser->avatar_url,
                ],
            ],
            'participant'
        );

        return ResponseHelper::success(
            new MiniParticipantResource($participant->loadFullRelations()),
            'Tham gia kèo thành công',
            201
        );
    }

    /**
     * Organizer mời user
     */
    public function invite(Request $request, $tournamentId)
    {
        $miniTournament = MiniTournament::with('staff', 'participants')->findOrFail($tournamentId);

        if (!MiniTournamentPermission::canManageParticipants($miniTournament, Auth::id())) {
            return ResponseHelper::error('Bạn không có quyền mời người tham gia.', 403);
        }

        $isInviteAround = $request->boolean('is_invite_around', false);

        $validated = $request->validate([
            'user_ids' => 'sometimes|nullable|array',
            'user_ids.*' => 'nullable|integer',
            'club_guest_profile_ids' => 'sometimes|nullable|array',
            'club_guest_profile_ids.*' => 'nullable|integer|exists:club_guest_profiles,id',
            'club_id' => 'sometimes|nullable|integer|exists:clubs,id',
            'is_invite_around' => 'sometimes|nullable|boolean',
        ]);

        // Lọc ra các user_id thực (không null, không rỗng) và check exists
        $rawUserIds = array_values(array_filter($validated['user_ids'] ?? [], fn ($id) => $id !== null && $id !== ''));
        if (!empty($rawUserIds)) {
            $existing = User::whereIn('id', $rawUserIds)->pluck('id')->all();
            $invalid = array_diff($rawUserIds, $existing);
            if (!empty($invalid)) {
                return ResponseHelper::error('Không tìm thấy một số người chơi trong danh sách mời', 422);
            }
        }

        if ($isInviteAround && !Auth::user()->hasAdvancedMiniTournament()) {
            return ResponseHelper::error(
                'Bạn chưa đủ điều kiện mời người xung quanh. Cần tổ chức thành công ít nhất 3 mini-tournament.',
                422
            );
        }

        // Lọc club_guest_profile_ids (bỏ null/rỗng)
        $clubGuestProfileIds = array_values(array_filter($validated['club_guest_profile_ids'] ?? [], fn ($id) => $id !== null && $id !== ''));

        if (empty($rawUserIds) && empty($clubGuestProfileIds)) {
            return ResponseHelper::error('Cần chọn ít nhất 1 người chơi hoặc CLB guest để mời.', 422);
        }

        $userIds = $rawUserIds;

        // Resolve club_guest_profile_ids → user_ids + snapshot estimated_level
        $profileUserMap = []; // [user_id => ClubGuestProfile]
        if (!empty($clubGuestProfileIds)) {
            $profiles = ClubGuestProfile::whereIn('id', $clubGuestProfileIds)->get();
            $profileUserIds = $profiles->pluck('user_id')->all();
            foreach ($profiles as $p) {
                $profileUserMap[$p->user_id] = $p;
            }
            $userIds = array_values(array_unique(array_merge($userIds, $profileUserIds)));
        }

        $this->checkMaxPlayers($miniTournament);

        $existingUserIds = $miniTournament->participants()->pluck('user_id')->toArray();
        $declinedUserIds = $miniTournament->participants()
            ->whereNotNull('declined_at')
            ->pluck('user_id')
            ->toArray();
        $allExcluded = array_unique(array_merge($existingUserIds, $declinedUserIds));

        $invited = [];
        $failed = [];
        $joinedUserIds = [];
        $waitlistedUserIds = [];
        $invitedUserIds = [];

        foreach ($userIds as $userId) {
            if (in_array($userId, $allExcluded)) {
                $reason = in_array($userId, $declinedUserIds)
                    ? 'Người chơi đã từ chối lời mời trong kèo đấu này trước đó.'
                    : 'Người chơi đã được mời hoặc đã tham gia.';
                $failed[] = ['user_id' => $userId, 'reason' => $reason];

                continue;
            }

            try {
                $paymentStatus = PaymentStatusEnum::CONFIRMED;
                if ($miniTournament->has_fee && !$miniTournament->use_club_fund && !$miniTournament->auto_split_fee) {
                    $paymentStatus = PaymentStatusEnum::PENDING;
                }

                $isSuperAdmin = Auth::user()?->is_super_admin ?? false;
                $inviteAutoJoin = (bool) ($miniTournament->invite_auto_join ?? false);
                $canAutoJoin = !$isInviteAround && ($isSuperAdmin || ($inviteAutoJoin && $this->isAcquaintance($miniTournament, (int) Auth::id(), (int) $userId)));

                $isConfirmed = false;
                $slotStatus = MiniParticipant::SLOT_INVITED;
                $waitlistPos = null;

                if ($canAutoJoin) {
                    if ($this->isFull($miniTournament)) {
                        $slotStatus = MiniParticipant::SLOT_WAITLIST;
                        $waitlistPos = $this->nextWaitlistPosition($miniTournament);
                        $waitlistedUserIds[] = (int) $userId;
                    } else {
                        $isConfirmed = true;
                        $slotStatus = MiniParticipant::SLOT_CONFIRMED;
                        $joinedUserIds[] = (int) $userId;
                    }
                } else {
                    $invitedUserIds[] = (int) $userId;
                }

                // Nếu user này là is_guest=true (từ club_guest_profile) → set is_guest + snapshot name/avatar
                $isGuestUser = User::where('id', $userId)->where('is_guest', true)->exists();

                $participantData = [
                    'user_id' => $userId,
                    'is_confirmed' => $isConfirmed,
                    'slot_status' => $slotStatus,
                    'waitlist_position' => $waitlistPos,
                    'is_invited' => true,
                    'invited_by' => Auth::id(),
                    'self_confirmed' => !$canAutoJoin,
                    'payment_status' => $paymentStatus,
                ];
                if ($isGuestUser) {
                    $guestUser = User::find($userId);
                    $participantData['is_guest'] = true;
                    $participantData['guest_name'] = $guestUser->full_name;
                    $participantData['guest_avatar'] = $guestUser->avatar_url;
                    $participantData['guest_phone'] = $guestUser->phone;
                    $participantData['guarantor_user_id'] = Auth::id();
                    // Snapshot estimated_level từ ClubGuestProfile nếu user đến từ CLB guest
                    if (isset($profileUserMap[$userId]) && $profileUserMap[$userId]->estimated_level !== null) {
                        $participantData['estimated_level'] = (float) $profileUserMap[$userId]->estimated_level;
                    }
                }
                $participant = $miniTournament->participants()->create($participantData);

                $this->tournamentService->attachUserToMiniTournamentClubFund($miniTournament, $userId);
                $this->tournamentService->syncClubStaffRoleForParticipant($miniTournament, (int) $userId);

                $user = User::find($userId);

                if ($isSuperAdmin && !$isInviteAround) {
                    // Super admin tạo participant không cần notify
                } else {
                    $user->notify(new MiniTournamentCreatorInvitationNotification($participant, Auth::id()));
                }

                if ($miniTournament->has_fee && !$miniTournament->auto_split_fee && !$miniTournament->use_club_fund) {
                    MiniParticipantPayment::firstOrCreate(
                        [
                            'mini_tournament_id' => $miniTournament->id,
                            'participant_id' => $participant->id,
                        ],
                        [
                            'user_id' => $participant->user_id,
                            'amount' => $miniTournament->fee_amount,
                            'status' => MiniParticipantPayment::STATUS_PENDING,
                        ]
                    );
                }

                $invited[] = new MiniParticipantResource($participant->loadFullRelations());
            } catch (Exception $e) {
                $failed[] = ['user_id' => $userId, 'reason' => 'Lỗi khi tạo lời mời.'];
            }
        }

        // (Đã bỏ block xử lý virtualIds cũ — club_guest_profile_ids đã được resolve
        //  sang user_ids ở phần trên, các user này sẽ được xử lý trong vòng lặp $userIds)

        $message = empty($failed)
            ? 'Đã gửi lời mời tham gia kèo đấu cho ' . count($invited) . ' người chơi.'
            : 'Đã mời ' . count($invited) . ' người, thất bại ' . count($failed) . ' người.';

        if ($isInviteAround) {
            $miniTournament->update(['is_invited_around' => true]);
        }

        return ResponseHelper::success([
            'invited' => $invited,
            'failed' => $failed,
            'invited_count' => count($invited),
            'failed_count' => count($failed),
            'joined_user_ids' => $joinedUserIds,
            'waitlisted_user_ids' => $waitlistedUserIds,
            'invited_user_ids' => $invitedUserIds,
        ], $message, empty($failed) ? 201 : 207);
    }

    /**
     * Organizer duyệt user
     */
    public function confirm($participantId)
    {
        $participant = MiniParticipant::with('miniTournament')->findOrFail($participantId);

        if (!MiniTournamentPermission::canManageParticipants($participant->miniTournament, Auth::id())) {
            return ResponseHelper::error('Không có quyền duyệt', 403);
        }

        if ($participant->is_confirmed) {
            return ResponseHelper::success(
                new MiniParticipantResource($participant),
                'Người chơi đã được duyệt trước đó'
            );
        }

        // Hết chỗ -> tự đẩy vào danh sách dự bị (waitlist)
        if ($this->isFull($participant->miniTournament)) {
            $pos = $this->nextWaitlistPosition($participant->miniTournament);
            $participant->update([
                'is_confirmed' => false,
                'slot_status' => MiniParticipant::SLOT_WAITLIST,
                'waitlist_position' => $pos,
                'declined_at' => null,
            ]);

            return ResponseHelper::success(
                new MiniParticipantResource($participant->fresh()->loadFullRelations()),
                'Kèo đã đủ chỗ, người chơi đã được đưa vào danh sách dự bị #' . $pos
            );
        }

        // use_club_fund = true: CLB chi tiền → CONFIRMED, không tạo payment
        // Giữ nguyên CONFIRMED nếu đã xác nhận thanh toán trước khi duyệt tham gia / chấp nhận lời mời
        $paymentStatus = $this->resolveConfirmedParticipantPaymentStatus($participant, $participant->miniTournament);

        $participant->update([
            'is_confirmed' => true,
            'slot_status' => MiniParticipant::SLOT_CONFIRMED,
            'waitlist_position' => null,
            'declined_at' => null,
            'payment_status' => $paymentStatus,
        ]);

        // Gắn user vào ClubFundCollection nếu kèo tính vào quỹ chung CLB
        $this->tournamentService->attachUserToMiniTournamentClubFund($participant->miniTournament, $participant->user_id);
        $this->tournamentService->syncClubStaffRoleForParticipant($participant->miniTournament, (int) $participant->user_id);

        $participant->user->notify(
            new MiniTournamentJoinConfirmedNotification($participant, Auth::id())
        );

        // Tạo khoản thu PENDING nếu kèo thu phí VÀ KHÔNG phải use_club_fund VÀ KHÔNG phải auto_split_fee
        // use_club_fund = true: CLB chi tiền → KHÔNG tạo payment
        // auto_split_fee = true: chỉ tạo payment khi kèo kết thúc → KHÔNG tạo payment ở đây
        if ($participant->miniTournament->has_fee && !$participant->miniTournament->auto_split_fee && !$participant->miniTournament->use_club_fund) {
            $feePerPerson = $participant->miniTournament->fee_amount;

            MiniParticipantPayment::firstOrCreate(
                [
                    'mini_tournament_id' => $participant->mini_tournament_id,
                    'participant_id' => $participant->id,
                ],
                [
                    'user_id' => $participant->user_id,
                    'amount' => $feePerPerson,
                    'status' => MiniParticipantPayment::STATUS_PENDING,
                ]
            );
        }

        return ResponseHelper::success(
            new MiniParticipantResource($participant->loadFullRelations()),
            'Đã duyệt người tham gia thành công'
        );
    }

    /**
     * Organizer duyệt nhiều participants cùng lúc.
     * Body: { participant_ids: int[] }
     * (Mini participant IDs không cần kèo id trong URL vì 1 participant chỉ thuộc 1 kèo)
     */
    public function confirmAll(Request $request)
    {
        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $participants = MiniParticipant::with(['miniTournament.staff'])
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy participant nào', 404);
        }

        // Tất cả phải thuộc cùng 1 kèo
        $miniTournamentId = $participants->first()->mini_tournament_id;
        if ($participants->contains(fn ($p) => $p->mini_tournament_id !== $miniTournamentId)) {
            return ResponseHelper::error('Tất cả participants phải thuộc cùng 1 kèo đấu', 400);
        }

        $miniTournament = $participants->first()->miniTournament;

        if (!MiniTournamentPermission::canManageParticipants($miniTournament, Auth::id())) {
            return ResponseHelper::error('Không có quyền duyệt', 403);
        }

        $confirmed = [];
        $waitlisted = [];
        $skipped = [];

        DB::transaction(function () use ($participants, $miniTournament, &$confirmed, &$waitlisted, &$skipped) {
            foreach ($participants as $participant) {
                if ($participant->is_confirmed) {
                    $skipped[] = ['participant_id' => $participant->id, 'reason' => 'already_confirmed'];

                    continue;
                }

                if ($this->isFull($miniTournament)) {
                    $pos = $this->nextWaitlistPosition($miniTournament);
                    $participant->update([
                        'is_confirmed' => false,
                        'slot_status' => MiniParticipant::SLOT_WAITLIST,
                        'waitlist_position' => $pos,
                    ]);
                    $waitlisted[] = $participant;

                    continue;
                }

                $paymentStatus = $this->resolveConfirmedParticipantPaymentStatus($participant, $miniTournament);

                $participant->update([
                    'is_confirmed' => true,
                    'slot_status' => MiniParticipant::SLOT_CONFIRMED,
                    'waitlist_position' => null,
                    'payment_status' => $paymentStatus,
                ]);

                $this->tournamentService->attachUserToMiniTournamentClubFund($miniTournament, $participant->user_id);
                $this->tournamentService->syncClubStaffRoleForParticipant($miniTournament, (int) $participant->user_id);

                if ($miniTournament->has_fee && !$miniTournament->auto_split_fee && !$miniTournament->use_club_fund) {
                    MiniParticipantPayment::firstOrCreate(
                        [
                            'mini_tournament_id' => $miniTournament->id,
                            'participant_id' => $participant->id,
                        ],
                        [
                            'user_id' => $participant->user_id,
                            'amount' => $miniTournament->fee_amount,
                            'status' => MiniParticipantPayment::STATUS_PENDING,
                        ]
                    );
                }

                $confirmed[] = $participant;
            }
        });

        foreach ($confirmed as $participant) {
            $participant->user?->notify(
                new MiniTournamentJoinConfirmedNotification($participant, Auth::id())
            );
        }

        return ResponseHelper::success([
            'confirmed_count' => count($confirmed),
            'waitlisted_count' => count($waitlisted),
            'skipped_count' => count($skipped),
            'skipped' => $skipped,
        ], 'Đã duyệt ' . count($confirmed) . ' người tham gia');
    }

    /**
     * SuperAdmin xác nhận thay user
     */
    public function adminConfirm($tournamentId, $participantId)
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $participant = MiniParticipant::with('miniTournament')->findOrFail($participantId);

        if ($participant->mini_tournament_id != $tournamentId) {
            return ResponseHelper::error('Participant không thuộc kèo đấu này.', 400);
        }

        if ($participant->is_confirmed) {
            return ResponseHelper::success(
                new MiniParticipantResource($participant),
                'Người chơi đã được xác nhận trước đó'
            );
        }

        $miniTournament = $participant->miniTournament;

        // === Kèo thuộc CLB: club staff hoặc organizer ===
        if ($miniTournament->club_id) {
            $club = Club::find($miniTournament->club_id);
            if (!$club) {
                return ResponseHelper::error('CLB không tồn tại', 404);
            }

            $clubMember = $club->activeMembers()->where('user_id', $userId)->first();
            $isClubStaff = $clubMember && in_array(
                $clubMember->role,
                [ClubMemberRole::Admin, ClubMemberRole::Manager, ClubMemberRole::Secretary],
                true
            );
            $canManageTournament = MiniTournamentPermission::canManageParticipants($miniTournament, $userId);

            if (!$isClubStaff && !$canManageTournament) {
                return ResponseHelper::error('Bạn không có quyền xác nhận VĐV cho kèo này', 403);
            }
        } else {
            // === Kèo thường: organizer hoặc BTC ===
            if (!MiniTournamentPermission::canManageParticipants($miniTournament, $userId)) {
                return ResponseHelper::error('Chỉ organizer hoặc BTC kèo đấu mới có quyền xác nhận VĐV', 403);
            }
        }

        $this->checkMaxPlayers($miniTournament);

        $paymentStatus = $this->resolveConfirmedParticipantPaymentStatus($participant, $participant->miniTournament);

        $participant->update([
            'is_confirmed' => true,
            'self_confirmed' => false,
            'payment_status' => $paymentStatus,
        ]);

        $this->tournamentService->attachUserToMiniTournamentClubFund($participant->miniTournament, $participant->user_id);

        $participant->user->notify(
            new MiniTournamentJoinConfirmedNotification($participant, Auth::id())
        );

        if ($participant->miniTournament->has_fee && !$participant->miniTournament->auto_split_fee && !$participant->miniTournament->use_club_fund) {
            $feePerPerson = $participant->miniTournament->fee_amount;

            MiniParticipantPayment::firstOrCreate(
                [
                    'mini_tournament_id' => $participant->mini_tournament_id,
                    'participant_id' => $participant->id,
                ],
                [
                    'user_id' => $participant->user_id,
                    'amount' => $feePerPerson,
                    'status' => MiniParticipantPayment::STATUS_PENDING,
                ]
            );
        }

        return ResponseHelper::success(
            new MiniParticipantResource($participant->loadFullRelations()),
            'Đã xác nhận người tham gia thay user thành công'
        );
    }

    /**
     * User accept lời mời
     */
    public function acceptInvite($participantId)
    {
        $participant = MiniParticipant::with('miniTournament')->findOrFail($participantId);

        if ($participant->user_id !== Auth::id()) {
            return ResponseHelper::error('Không có quyền', 403);
        }

        if ($participant->is_confirmed) {
            return ResponseHelper::success(
                new MiniParticipantResource($participant),
                'Bạn đã chấp nhận trước đó'
            );
        }

        // Hết chỗ -> tự đẩy vào danh sách dự bị (waitlist)
        if ($this->isFull($participant->miniTournament)) {
            $pos = $this->nextWaitlistPosition($participant->miniTournament);
            $participant->update([
                'is_confirmed' => false,
                'slot_status' => MiniParticipant::SLOT_WAITLIST,
                'waitlist_position' => $pos,
                'declined_at' => null,
            ]);

            return ResponseHelper::success(
                new MiniParticipantResource($participant->fresh()->loadFullRelations()),
                'Kèo đã đủ chỗ, người chơi đã được đưa vào danh sách dự bị #' . $pos
            );
        }

        // use_club_fund = true: CLB chi tiền → CONFIRMED, không tạo payment
        // Giữ nguyên CONFIRMED nếu đã xác nhận thanh toán trước khi duyệt tham gia / chấp nhận lời mời
        $paymentStatus = $this->resolveConfirmedParticipantPaymentStatus($participant, $participant->miniTournament);

        $participant->update([
            'is_confirmed' => true,
            'slot_status' => MiniParticipant::SLOT_CONFIRMED,
            'waitlist_position' => null,
            'declined_at' => null,
            'payment_status' => $paymentStatus,
        ]);

        // Gắn user vào ClubFundCollection nếu kèo tính vào quỹ chung CLB
        $this->tournamentService->attachUserToMiniTournamentClubFund($participant->miniTournament, Auth::id());
        $this->tournamentService->syncClubStaffRoleForParticipant($participant->miniTournament, (int) Auth::id());

        foreach ($participant->miniTournament->staff as $organizer) {
            $organizer->notify(new MiniTournamentMemberJoinedNotification($participant));
        }

        // Tạo khoản thu PENDING nếu kèo thu phí VÀ KHÔNG phải use_club_fund VÀ KHÔNG phải auto_split_fee
        // use_club_fund = true: CLB chi tiền → KHÔNG tạo payment
        // auto_split_fee = true: chỉ tạo payment khi kèo kết thúc → KHÔNG tạo payment ở đây
        if ($participant->miniTournament->has_fee && !$participant->miniTournament->auto_split_fee && !$participant->miniTournament->use_club_fund) {
            $feePerPerson = $participant->miniTournament->fee_amount;

            MiniParticipantPayment::firstOrCreate(
                [
                    'mini_tournament_id' => $participant->mini_tournament_id,
                    'participant_id' => $participant->id,
                ],
                [
                    'user_id' => $participant->user_id,
                    'amount' => $feePerPerson,
                    'status' => MiniParticipantPayment::STATUS_PENDING,
                ]
            );
        }

        return ResponseHelper::success(
            new MiniParticipantResource($participant->loadFullRelations()),
            'Chấp nhận lời mời thành công'
        );
    }

    /**
     * User từ chối lời mời
     */
    public function declineInvite($participantId)
    {
        $participant = MiniParticipant::with('miniTournament')->findOrFail($participantId);

        if ($participant->user_id !== Auth::id()) {
            return ResponseHelper::error('Không có quyền', 403);
        }

        $participant->update([
            'declined_at' => now(),
            'is_invited' => false,
        ]);

        foreach ($participant->miniTournament->staff as $organizer) {
            if ($organizer->id !== Auth::id()) {
                $organizer->notify(new MiniTournamentInviteDeclinedNotification($participant));
            }
        }

        return ResponseHelper::success(null, 'Bạn đã từ chối lời mời tham gia kèo đấu');
    }

    /**
     * Organizer xóa participant
     */
    public function delete($participantId)
    {
        $participant = MiniParticipant::with('miniTournament')->findOrFail($participantId);

        if (!MiniTournamentPermission::canManageParticipants($participant->miniTournament, Auth::id())) {
            return ResponseHelper::error('Không có quyền', 403);
        }

        $userId = $participant->user_id;
        $miniTournamentId = $participant->mini_tournament_id;

        // Không cho xóa nếu team đã được xếp vào trận đấu (dù trận đang pending, đang đấu hay đã kết thúc)
        $userMiniTeamIds = DB::table('mini_team_members')
            ->join('mini_teams', 'mini_teams.id', '=', 'mini_team_members.mini_team_id')
            ->where('mini_teams.mini_tournament_id', $miniTournamentId)
            ->where('mini_team_members.user_id', $userId)
            ->pluck('mini_team_members.mini_team_id');

        if ($userMiniTeamIds->isNotEmpty()) {
            $hasScheduledMatch = DB::table('mini_matches')
                ->where(function ($q) use ($userMiniTeamIds) {
                    $q->whereIn('team1_id', $userMiniTeamIds)
                        ->orWhereIn('team2_id', $userMiniTeamIds);
                })
                ->exists();
            if ($hasScheduledMatch) {
                return ResponseHelper::error(
                    'Không thể xóa người tham gia. Đội đã được xếp vào trận đấu.',
                    400
                );
            }
        }

        // Lưu thông tin để gửi notification
        $participantData = [
            'id' => $participant->id,
            'mini_tournament_id' => $participant->mini_tournament_id,
            'tournament_name' => $participant->miniTournament->name,
            'user_id' => $participant->user_id,
        ];

        DB::transaction(function () use ($participant) {
            // Xóa payment record của chính participant này
            MiniParticipantPayment::where('mini_tournament_id', $participant->mini_tournament_id)
                ->where('participant_id', $participant->id)
                ->delete();

            // Nếu là guest — xóa luôn payment mà guest tạo ra cho người bảo lãnh
            if ($participant->is_guest && $participant->guarantor_user_id) {
                MiniParticipantPayment::where('mini_tournament_id', $participant->mini_tournament_id)
                    ->where('user_id', $participant->guarantor_user_id)
                    ->where('participant_id', $participant->id)
                    ->delete();
            }

            // Xóa hẳn bản ghi participant (hard delete)
            $participant->delete();
        });

        $participant->user?->notify(
            new MiniTournamentRemovedNotification($participantData, Auth::id())
        );

        return ResponseHelper::success(null, 'Đã xóa người tham gia khỏi kèo đấu');
    }

    /**
     * Organizer xóa nhiều participants cùng lúc
     */
    public function deleteAll(Request $request)
    {
        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $participantIds = $validated['participant_ids'];

        if (empty($participantIds)) {
            return ResponseHelper::error('Vui lòng chọn ít nhất một thành viên', 400);
        }

        $participants = MiniParticipant::with(['miniTournament', 'user'])
            ->whereIn('id', $participantIds)
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy participant nào', 404);
        }

        $first = $participants->first();
        $miniTournament = MiniTournament::with('staff')->findOrFail($first->mini_tournament_id);

        if (!MiniTournamentPermission::canManageParticipants($miniTournament, Auth::id())) {
            return ResponseHelper::error('Không có quyền', 403);
        }

        // Không cho xóa nếu bất kỳ participant trong danh sách đã được xếp vào trận đấu
        $userTeamIdsInBatch = DB::table('mini_team_members')
            ->join('mini_teams', 'mini_teams.id', '=', 'mini_team_members.mini_team_id')
            ->where('mini_teams.mini_tournament_id', $miniTournament->id)
            ->whereIn('mini_team_members.user_id', $participants->pluck('user_id'))
            ->pluck('mini_team_members.mini_team_id')
            ->unique();

        if ($userTeamIdsInBatch->isNotEmpty()) {
            $hasScheduledMatch = DB::table('mini_matches')
                ->where(function ($q) use ($userTeamIdsInBatch) {
                    $q->whereIn('team1_id', $userTeamIdsInBatch)
                        ->orWhereIn('team2_id', $userTeamIdsInBatch);
                })
                ->exists();
            if ($hasScheduledMatch) {
                return ResponseHelper::error(
                    'Không thể xóa người tham gia. Một hoặc nhiều người đã được xếp vào trận đấu.',
                    400
                );
            }
        }

        $hasStarted = in_array($miniTournament->status, [
            MiniTournament::STATUS_OPEN,
            MiniTournament::STATUS_CLOSED,
        ], true);

        $toDelete = $hasStarted
            ? $participants->where('is_confirmed', false)
            : $participants;

        $skipped = $hasStarted
            ? $participants->where('is_confirmed', true)
            : collect();

        DB::transaction(function () use ($toDelete, $miniTournament) {
            foreach ($toDelete as $participant) {
                MiniParticipantPayment::where('mini_tournament_id', $miniTournament->id)
                    ->where('participant_id', $participant->id)
                    ->delete();

                if ($participant->is_guest && $participant->guarantor_user_id) {
                    MiniParticipantPayment::where('mini_tournament_id', $miniTournament->id)
                        ->where('user_id', $participant->guarantor_user_id)
                        ->where('participant_id', $participant->id)
                        ->delete();
                }

                $participant->delete();
            }
        });

        foreach ($toDelete as $participant) {
            $participantData = [
                'id' => $participant->id,
                'mini_tournament_id' => $miniTournament->id,
                'tournament_name' => $miniTournament->name,
                'user_id' => $participant->user_id,
            ];

            $participant->user?->notify(
                new MiniTournamentRemovedNotification($participantData, Auth::id())
            );
        }

        return ResponseHelper::success([
            'deleted_count' => $toDelete->count(),
            'skipped_count' => $skipped->count(),
            'skipped_ids' => $hasStarted ? $skipped->pluck('id')->toArray() : [],
        ], 'Đã xóa người tham gia khỏi kèo đấu');
    }

    public function deleteStaff(Request $request, $staffId)
    {
        $tournamentStaff = DB::table('mini_tournament_staff')->where('id', $staffId)->first();
        if (!$tournamentStaff) {
            return ResponseHelper::error('Nhân viên không tồn tại', 404);
        }
        $tournament = MiniTournament::with('staff')->findOrFail($tournamentStaff->mini_tournament_id);
        $isOrganizer = $tournament->hasOrganizer(Auth::id());
        if (!$isOrganizer) {
            return ResponseHelper::error('Bạn không có quyền xoá nhân viên này', 403);
        }
        if ($tournamentStaff->role === MiniTournamentStaff::ROLE_ORGANIZER) {
            return ResponseHelper::error('Không thể xoá nhân viên với vai trò tổ chức', 400);
        }
        if ($tournamentStaff->user_id === Auth::id()) {
            return ResponseHelper::error('Bạn không thể tự xoá chính mình', 400);
        }

        // Bước 1: Lấy action từ request
        $action = $request->input('action');

        // Kiểm tra xem staff này có guest bảo lãnh không
        $guaranteedGuests = MiniParticipant::where('mini_tournament_id', $tournament->id)
            ->where('is_guest', true)
            ->where('guarantor_user_id', $tournamentStaff->user_id)
            ->with(['user', 'guarantor'])
            ->get();

        $hasGuaranteedGuests = $guaranteedGuests->isNotEmpty();

        // Nếu có guest bảo lãnh và chưa có action → trả về thông tin để FE hiển thị modal
        if ($hasGuaranteedGuests && !$action) {
            // Lấy candidate người bảo lãnh thay thế
            $organizers = collect($tournament->staff)
                ->where('role', MiniTournamentStaff::ROLE_ORGANIZER)
                ->map(fn ($user) => [
                    'user_id' => $user->id,
                    'full_name' => $user->full_name,
                    'avatar_url' => $user->avatar_url,
                    'is_organizer' => true,
                ]);

            $paidParticipants = MiniParticipant::with('user')
                ->where('mini_tournament_id', $tournament->id)
                ->where('is_confirmed', true)
                ->where('is_guest', false)
                ->where('payment_status', PaymentStatusEnum::CONFIRMED)
                ->where('user_id', '!=', $tournamentStaff->user_id)
                ->get()
                ->map(fn ($p) => [
                    'user_id' => $p->user_id,
                    'full_name' => $p->user?->full_name,
                    'avatar_url' => $p->user?->avatar_url,
                    'is_organizer' => false,
                ]);

            $guarantorCandidates = $organizers->concat($paidParticipants)
                ->unique('user_id')
                ->values();

            return ResponseHelper::success([
                'has_guaranteed_guests' => true,
                'guarantor_user_id' => $tournamentStaff->user_id,
                'guarantor_name' => DB::table('users')->where('id', $tournamentStaff->user_id)->value('full_name'),
                'guaranteed_guests' => MiniParticipantResource::collection($guaranteedGuests),
                'guarantor_candidates' => $guarantorCandidates,
            ], 'Staff có guest bảo lãnh, cần xác nhận hành động', 200);
        }

        // Bước 2: Xử lý theo action
        if ($action === 'delete_guests') {
            // Xóa toàn bộ guest do staff này bảo lãnh
            $guestIds = $guaranteedGuests->pluck('id')->toArray();
            if (!empty($guestIds)) {
                // Xóa payment của guest
                MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                    ->whereIn('participant_id', $guestIds)
                    ->delete();
                // Xóa payment mà guest tạo cho người bảo lãnh
                MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                    ->where('user_id', $tournamentStaff->user_id)
                    ->whereIn('participant_id', $guestIds)
                    ->delete();
                // Xóa guest
                MiniParticipant::whereIn('id', $guestIds)->delete();
            }
        } elseif ($action === 'transfer_guarantor') {
            // Chuyển guarantor sang user khác
            $newGuarantorId = $request->input('new_guarantor_user_id');
            if (!$newGuarantorId) {
                return ResponseHelper::error('Vui lòng chọn người bảo lãnh mới', 400);
            }

            // Validate new guarantor
            $isValidNewGuarantor = $tournament->staff()
                ->where('mini_tournament_staff.role', MiniTournamentStaff::ROLE_ORGANIZER)
                ->where('user_id', $newGuarantorId)
                ->exists()
                || MiniParticipant::where('mini_tournament_id', $tournament->id)
                    ->where('is_confirmed', true)
                    ->where('is_guest', false)
                    ->where('payment_status', PaymentStatusEnum::CONFIRMED)
                    ->where('user_id', $newGuarantorId)
                    ->exists();

            if (!$isValidNewGuarantor) {
                return ResponseHelper::error('Người bảo lãnh mới không hợp lệ', 400);
            }

            // Cập nhật guarantor cho các guest
            MiniParticipant::whereIn('id', $guaranteedGuests->pluck('id')->toArray())
                ->update(['guarantor_user_id' => $newGuarantorId]);

            // Cập nhật payment: chuyển user_id từ old guarantor → new guarantor
            MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
                ->where('user_id', $tournamentStaff->user_id)
                ->whereIn('participant_id', $guaranteedGuests->pluck('id')->toArray())
                ->update([
                    'user_id' => $newGuarantorId,
                    'confirmed_by' => $newGuarantorId,
                ]);
        }

        // Bước 3: Xóa staff
        DB::table('mini_tournament_staff')->where('id', $staffId)->delete();

        return ResponseHelper::success(null, 'Xoá nhân viên thành công', 200);
    }

    /**
     * Participant mời bạn bè tham gia mini tournament
     */
    public function inviteFriends(Request $request, $tournamentId)
    {
        $miniTournament = MiniTournament::with('staff')->findOrFail($tournamentId);

        // Check if allow_participant_add_friends is enabled
        if (!$miniTournament->allow_participant_add_friends) {
            return ResponseHelper::error('Tính năng mời bạn bè không được bật cho kèo đấu này', 403);
        }

        // Check if current user is a confirmed participant
        $participant = $miniTournament->participants()
            ->where('user_id', Auth::id())
            ->where('is_confirmed', true)
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Bạn phải là thành viên được duyệt của kèo đấu để mời bạn bè', 403);
        }

        // Nếu kèo có thu phí (không phải CLB chi, không phải auto split) thì member phải đã nộp tiền mới được mời
        if ($miniTournament->has_fee && !$miniTournament->auto_split_fee && !$miniTournament->use_club_fund) {
            if ($participant->payment_status !== PaymentStatusEnum::CONFIRMED) {
                return ResponseHelper::error('Bạn cần thanh toán phí tham gia trước khi mời bạn bè', 403);
            }
        }

        $validated = $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $invitedCount = 0;
        $errors = [];

        foreach ($validated['user_ids'] as $userId) {
            try {
                // Check: user đã từ chối lời mời trong kèo này chưa?
                $declined = $miniTournament->participants()
                    ->where('user_id', $userId)
                    ->whereNotNull('declined_at')
                    ->exists();

                if ($declined) {
                    $errors[] = "User ID {$userId} đã từ chối lời mời trước đó";

                    continue;
                }

                // Check if user already exists (pending or confirmed participant)
                $exists = $miniTournament->participants()
                    ->where('user_id', $userId)
                    ->exists();

                if ($exists) {
                    $errors[] = "User ID {$userId} đã tham gia hoặc được mời";

                    continue;
                }

                // Check max players
                $this->checkMaxPlayers($miniTournament);

                // Determine payment_status: PENDING mặc định, CONFIRMED khi CLB chi tiền
                $paymentStatus = PaymentStatusEnum::PENDING;
                if ($miniTournament->use_club_fund) {
                    $paymentStatus = PaymentStatusEnum::CONFIRMED;
                }

                // Create new participant
                $miniTournament->participants()->create([
                    'user_id' => $userId,
                    'is_confirmed' => $miniTournament->auto_approve && !$miniTournament->is_private,
                    'is_invited' => true,
                    'invited_by' => Auth::id(),
                    'payment_status' => $paymentStatus,
                ]);

                // Gắn user vào ClubFundCollection nếu kèo tính vào quỹ chung CLB
                $this->tournamentService->attachUserToMiniTournamentClubFund($miniTournament, $userId);
                $this->tournamentService->syncClubStaffRoleForParticipant($miniTournament, (int) $userId);

                // Send notification
                $user = User::find($userId);
                if ($user) {
                    $user->notify(new MiniTournamentInvitationNotification($miniTournament));
                }

                $invitedCount++;
            } catch (Exception $e) {
                $errors[] = "Lỗi khi mời user ID {$userId}";
            }
        }

        $message = "Đã mời {$invitedCount} bạn bè tham gia kèo đấu";
        if (!empty($errors)) {
            return ResponseHelper::success(
                ['invited_count' => $invitedCount, 'errors' => $errors],
                $message . ' (có lỗi)',
                200
            );
        }

        return ResponseHelper::success(
            ['invited_count' => $invitedCount],
            $message,
            200
        );
    }

    /**
     * Thành viên tự check-in vào kèo đấu (self-service)
     */
    public function selfCheckIn($tournamentId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $participant = MiniParticipant::where('mini_tournament_id', $tournamentId)
            ->where('user_id', $userId)
            ->with('miniTournament')
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Bạn chưa tham gia kèo đấu này', 422);
        }

        if ($participant->is_confirmed && $participant->checked_in_at) {
            return ResponseHelper::error('Bạn đã check-in rồi', 422);
        }

        // Nếu kèo có phí, cần payment_status = CONFIRMED mới check-in được
        $tournament = $participant->miniTournament;
        if ($tournament->has_fee && $tournament->auto_split_fee && $participant->payment_status !== PaymentStatusEnum::CONFIRMED) {
            return ResponseHelper::error('Bạn chưa thanh toán hoặc chưa được xác nhận thanh toán', 422);
        }

        $participant->update([
            'is_confirmed' => true,
            'checked_in_at' => now(),
            'is_absent' => false,
        ]);

        return ResponseHelper::success(
            new MiniParticipantResource($participant->loadFullRelations()),
            'Check-in thành công'
        );
    }

    /**
     * Thành viên tự báo vắng khỏi kèo đấu (self-service)
     */
    public function selfMarkAbsent($tournamentId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $participant = MiniParticipant::where('mini_tournament_id', $tournamentId)
            ->where('user_id', $userId)
            ->with('miniTournament')
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Bạn chưa tham gia kèo đấu này', 422);
        }

        if ($participant->is_absent) {
            return ResponseHelper::error('Bạn đã báo vắng rồi', 422);
        }

        $participant->update([
            'is_absent' => true,
            'checked_in_at' => null,
        ]);

        return ResponseHelper::success(
            new MiniParticipantResource($participant->loadFullRelations()),
            'Đã báo vắng thành công'
        );
    }

    /**
     * =====================
     * Auto invite by area
     * =====================
     */
    /**
     * =====================
     * Helpers
     * =====================
     */
    private function isFull(MiniTournament $miniTournament): bool
    {
        if (!$miniTournament->max_players) {
            return false;
        }

        $confirmed = $miniTournament->participants()
            ->where('is_confirmed', true)
            ->count();

        return $confirmed >= (int) $miniTournament->max_players;
    }

    private function nextWaitlistPosition(MiniTournament $miniTournament): int
    {
        return ((int) ($miniTournament->participants()->max('waitlist_position') ?? 0)) + 1;
    }

    /**
     * Người quen cho "Mời là vào kèo luôn": cùng CLB, bạn bè (mutual follow), hoặc đã từng chơi cùng kèo.
     */
    private function isAcquaintance(MiniTournament $tournament, int $inviterId, int $targetUserId): bool
    {
        if ($tournament->club_id) {
            $inClub = DB::table('club_members')
                ->where('club_id', $tournament->club_id)
                ->where('user_id', $targetUserId)
                ->where('membership_status', 'joined')
                ->exists();
            if ($inClub) {
                return true;
            }
        }

        $isFriend = DB::table('follows as f1')
            ->join('follows as f2', function ($join) use ($inviterId, $targetUserId) {
                $join->on('f1.user_id', '=', 'f2.followable_id')
                    ->on('f1.followable_id', '=', 'f2.user_id')
                    ->where('f1.followable_type', User::class)
                    ->where('f2.followable_type', User::class)
                    ->where('f1.user_id', $inviterId)
                    ->where('f1.followable_id', $targetUserId);
            })
            ->exists();
        if ($isFriend) {
            return true;
        }

        return DB::table('mini_participants as mp1')
            ->join('mini_participants as mp2', 'mp1.mini_tournament_id', '=', 'mp2.mini_tournament_id')
            ->where('mp1.user_id', $inviterId)
            ->where('mp2.user_id', $targetUserId)
            ->where('mp2.is_confirmed', true)
            ->where('mp1.mini_tournament_id', '!=', $tournament->id)
            ->exists();
    }

    private function checkMaxPlayers(MiniTournament $miniTournament)
    {
        if (!$miniTournament->max_players) {
            return;
        }

        $confirmed = $miniTournament->participants()
            ->where('is_confirmed', true)
            ->count();

        if ($confirmed >= $miniTournament->max_players) {
            return ResponseHelper::error('Kèo đã đủ số lượng người chơi.', 400);
        }
    }

    /**
     * Gửi thông báo "Có người xin vào" — gộp trong cửa sổ 10 phút thành "N người xin vào kèo...".
     */
    private function notifyOrganizersJoinRequest(MiniTournament $tournament, MiniParticipant $participant)
    {
        $organizers = $tournament->staff()
            ->wherePivot('role', MiniTournamentStaff::ROLE_ORGANIZER)
            ->get();

        $windowStart = now()->subMinutes(10);

        foreach ($organizers as $organizer) {
            if ((int) $organizer->id === (int) Auth::id()) {
                continue;
            }

            $recent = DB::table('notifications')
                ->where('notifiable_type', User::class)
                ->where('notifiable_id', $organizer->id)
                ->where('type', MiniTournamentJoinRequestNotification::class)
                ->whereNull('read_at')
                ->where('created_at', '>=', $windowStart)
                ->orderByDesc('created_at')
                ->get()
                ->first(function ($row) use ($tournament) {
                    $data = json_decode((string) $row->data, true);

                    return isset($data['mini_tournament_id']) && (int) $data['mini_tournament_id'] === (int) $tournament->id;
                });

            if ($recent) {
                $data = json_decode((string) $recent->data, true) ?: [];
                $count = ((int) ($data['coalesced_count'] ?? 1)) + 1;
                $data['coalesced_count'] = $count;
                $data['message'] = "{$count} người xin vào kèo {$tournament->name}";
                $data['target_tab'] = 'pending_requests';

                DB::table('notifications')
                    ->where('id', $recent->id)
                    ->update([
                        'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
                        'updated_at' => now(),
                    ]);

                continue;
            }

            $organizer->notify(
                new MiniTournamentJoinRequestNotification($participant)
            );
        }
    }

    public function modifyScore(ModifyParticipantScoreRequest $request, int $miniTournamentId, int $participantId)
    {
        $userId = Auth::id();
        $miniTournament = MiniTournament::with('staff')->findOrFail($miniTournamentId);

        if ($error = $this->authorizeMiniTournamentAdmin($miniTournament, $userId)) {
            return $error;
        }

        $participant = MiniParticipant::where('id', $participantId)
            ->where('mini_tournament_id', $miniTournamentId)
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Không tìm thấy thành viên trong kèo đấu này', 404);
        }

        $scoreService = new ParticipantScoreService;
        $score = isset($request->validated()['score']) ? (float) $request->validated()['score'] : null;
        $participant = $scoreService->modifyScore($participant, $score);

        return ResponseHelper::success([
            'participant_id' => $participant->id,
            'modified_score' => $participant->modified_score,
        ], 'Score đã được cập nhật', 200);
    }

    /**
     * Modify gender cho participant (organizer/admin)
     *
     * @return JsonResponse
     */
    public function modifyGender(ModifyParticipantGenderRequest $request, int $miniTournamentId, int $participantId)
    {
        $userId = Auth::id();
        $miniTournament = MiniTournament::with('staff')->findOrFail($miniTournamentId);

        if ($error = $this->authorizeMiniTournamentAdmin($miniTournament, $userId)) {
            return $error;
        }

        $participant = MiniParticipant::where('id', $participantId)
            ->where('mini_tournament_id', $miniTournamentId)
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Không tìm thấy thành viên trong kèo đấu này', 404);
        }

        $gender = $request->validated()['gender'];
        $participant->update(['modify_gender' => $gender]);

        return ResponseHelper::success([
            'participant_id' => $participant->id,
            'modify_gender' => $participant->modify_gender,
        ], 'Giới tính đã được cập nhật', 200);
    }

    public function modifyAvatar(Request $request, int $miniTournamentId, int $participantId)
    {
        $userId = Auth::id();
        $miniTournament = MiniTournament::with('staff')->find($miniTournamentId);

        if (!$miniTournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        if (!$miniTournament->hasOrganizer($userId) && !(Auth::user()->is_super_admin ?? false)) {
            return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này', 403);
        }

        $participant = MiniParticipant::where('id', $participantId)
            ->where('mini_tournament_id', $miniTournamentId)
            ->first();

        if (!$participant) {
            return ResponseHelper::error('Không tìm thấy thành viên trong kèo đấu này', 404);
        }

        $request->validate([
            'avatar' => 'required|image|mimes:jpeg,png,jpg,gif|max:2048',
        ]);

        $image = $request->file('avatar');
        $avatarName = 'modified_avatars/' . uniqid() . '_' . time() . '.' . $image->getClientOriginalExtension();

        if ($participant->modified_avatar) {
            $oldPath = str_replace(asset('storage/') . '/', '', $participant->modified_avatar);
            if (Storage::disk('public')->exists($oldPath)) {
                Storage::disk('public')->delete($oldPath);
            }
        }

        Storage::disk('public')->put($avatarName, file_get_contents($image->getRealPath()));

        $participant->update([
            'modified_avatar' => asset('storage/' . $avatarName),
        ]);

        return ResponseHelper::success([
            'participant_id' => $participant->id,
            'modified_avatar' => $participant->modified_avatar,
        ], 'Avatar đã được cập nhật', 200);
    }

    private function authorizeMiniTournamentAdmin(MiniTournament $miniTournament, int $userId): ?JsonResponse
    {
        if ($miniTournament->club_id) {
            $club = Club::find($miniTournament->club_id);
            if (!$club) {
                return ResponseHelper::error('CLB không tồn tại', 404);
            }

            $clubMember = $club->activeMembers()->where('user_id', $userId)->first();
            $isClubStaff = $clubMember && in_array(
                $clubMember->role,
                [ClubMemberRole::Admin, ClubMemberRole::Manager, ClubMemberRole::Secretary],
                true
            );

            if (!$isClubStaff && !$miniTournament->hasOrganizerOrStaff($userId)) {
                return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này với giải đấu', 403);
            }
        } else {
            if (!$miniTournament->hasOrganizerOrStaff($userId)) {
                return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này với giải đấu', 403);
            }
        }

        return null;
    }

    /**
     * Tính payment_status khi xác nhận tham gia / chấp nhận lời mời.
     * Tuyệt đối KHÔNG ghi đè ngược về PENDING nếu thành viên đã xác nhận thanh toán trước đó.
     */
    private function resolveConfirmedParticipantPaymentStatus(MiniParticipant $participant, MiniTournament $miniTournament): PaymentStatusEnum
    {
        if ($participant->payment_status === PaymentStatusEnum::CONFIRMED) {
            return PaymentStatusEnum::CONFIRMED;
        }

        $hasConfirmedPayment = MiniParticipantPayment::where('mini_tournament_id', $miniTournament->id)
            ->where('participant_id', $participant->id)
            ->where('status', MiniParticipantPayment::STATUS_CONFIRMED)
            ->exists();

        if ($hasConfirmedPayment) {
            return PaymentStatusEnum::CONFIRMED;
        }

        if (!$miniTournament->use_club_fund && $miniTournament->has_fee && !$miniTournament->auto_split_fee) {
            return PaymentStatusEnum::PENDING;
        }

        return PaymentStatusEnum::CONFIRMED;
    }
}
