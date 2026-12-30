<?php

namespace App\Http\Controllers;

use App\Enums\ClubMemberRole;
use App\Enums\ClubMembershipStatus;
use App\Enums\ClubMemberStatus;
use App\Enums\PaymentStatusEnum;
use App\Events\SuperAdmin\DashboardStatUpdated;
use App\Events\SuperAdmin\TournamentCreated;
use App\Events\SuperAdmin\TournamentDeleted;
use App\Events\SuperAdmin\TournamentUpdated;
use App\Helpers\ResponseHelper;
use App\Http\Controllers\Club\ClubActivityController;
use App\Http\Requests\StoreTournamentRequest;
use App\Http\Requests\UpdateTournamentRequest;
use App\Http\Resources\ParticipantResource;
use App\Http\Resources\TournamentResource;
use App\Http\Resources\TournamentStaffResource;
use App\Http\Resources\UserListResource;
use App\Jobs\SendPushJob;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\CompetitionLocation;
use App\Models\Follow;
use App\Models\Matches;
use App\Models\Participant;
use App\Models\Tournament;
use App\Models\TournamentParticipantPayment;
use App\Models\TournamentStaff;
use App\Models\TournamentType;
use App\Models\User;
use App\Notifications\ClubTournamentCreatedNotification;
use App\Notifications\TournamentRemovedNotification;
use App\Services\Admin\AuditLogService;
use App\Services\BadgeService;
use App\Services\EventEditGuardService;
use App\Services\ImageOptimizationService;
use App\Services\TournamentFundService;
use App\Services\TournamentScoringTypeInferrer;
use App\Services\TournamentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class TournamentController extends Controller
{
    protected $imageService;

    protected $tournamentTypeController;

    protected $tournamentService;

    /**
     * Quyền đánh dấu check-in / vắng: host và staff BTC
     */
    protected function authorizeMarkParticipantAttendance(Request $request, Tournament $tournament, int $userId): ?JsonResponse
    {
        if ($tournament->club_id) {
            $clubId = $tournament->club_id;

            $club = Club::find($clubId);
            if (!$club) {
                return ResponseHelper::error('CLB không tồn tại', 404);
            }

            $clubMember = $club->activeMembers()->where('user_id', $userId)->first();
            $isClubStaff = $clubMember && in_array(
                $clubMember->role,
                [ClubMemberRole::Admin, ClubMemberRole::Manager, ClubMemberRole::Secretary],
                true
            );

            if (!$isClubStaff && !$tournament->hasAttendancePermission($userId)) {
                return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này với giải đấu', 403);
            }
        } else {
            if ($request->filled('club_id')) {
                return ResponseHelper::error('Giải đấu không thuộc CLB. Không cần truyền club_id.', 422);
            }

            if (!$tournament->hasAttendancePermission($userId)) {
                return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này với giải đấu', 403);
            }
        }

        return null;
    }

    /**
     * Khi người dùng đồng thời là VĐV (participants) và BTC (tournament_staff),
     * sau khi cập nhật bản ghi participants thì gọi method này để đồng thời
     * cập nhật bản ghi tournament_staff cùng user_id — nếu chưa có trạng thái.
     */
    protected function syncStaffAttendanceFromParticipant(Participant $participant): void
    {
        $staff = TournamentStaff::where('tournament_id', $participant->tournament_id)
            ->where('user_id', $participant->user_id)
            ->first();

        if (!$staff || $staff->checked_in_at || $staff->is_absent) {
            return;
        }

        $staff->update([
            'checked_in_at' => $participant->checked_in_at,
            'is_absent' => false,
        ]);
    }

    /**
     * Khi người dùng đồng thời là VĐV (participants) và BTC (tournament_staff),
     * sau khi cập nhật bản ghi tournament_staff thì gọi method này để đồng thời
     * cập nhật bản ghi participants cùng user_id — nếu chưa có trạng thái.
     */
    protected function syncParticipantAttendanceFromStaff(TournamentStaff $staff): void
    {
        $participant = Participant::where('tournament_id', $staff->tournament_id)
            ->where('user_id', $staff->user_id)
            ->first();

        if (!$participant || $participant->checked_in_at || $participant->is_absent) {
            return;
        }

        $participant->update([
            'is_confirmed' => true,
            'checked_in_at' => $staff->checked_in_at,
            'is_absent' => false,
        ]);
    }

    /**
     * Khi người dùng đồng thời là VĐV và BTC, sau khi báo vắng ở bảng participants
     * thì đồng thời báo vắng ở bảng tournament_staff cùng user_id — nếu chưa có trạng thái.
     */
    protected function syncStaffAbsentFromParticipant(Participant $participant): void
    {
        $staff = TournamentStaff::where('tournament_id', $participant->tournament_id)
            ->where('user_id', $participant->user_id)
            ->first();

        if (!$staff || $staff->checked_in_at || $staff->is_absent) {
            return;
        }

        $staff->update(['is_absent' => true]);
    }

    /**
     * Khi người dùng đồng thời là VĐV và BTC, sau khi báo vắng ở bảng tournament_staff
     * thì đồng thời báo vắng ở bảng participants cùng user_id — nếu chưa có trạng thái.
     */
    protected function syncParticipantAbsentFromStaff(TournamentStaff $staff): void
    {
        $participant = Participant::where('tournament_id', $staff->tournament_id)
            ->where('user_id', $staff->user_id)
            ->first();

        if (!$participant || $participant->checked_in_at || $participant->is_absent) {
            return;
        }

        $participant->update(['is_absent' => true]);
    }

    public function __construct(
        ImageOptimizationService $imageService,
        TournamentTypeController $tournamentTypeController,
        TournamentService $tournamentService,
        TournamentFundService $fundService
    ) {
        $this->imageService = $imageService;
        $this->tournamentTypeController = $tournamentTypeController;
        $this->tournamentService = $tournamentService;
        $this->fundService = $fundService;
    }

    protected function authorizeAdmin(Tournament $tournament): ?JsonResponse
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }
        $isSuperAdmin = (bool) (Auth::user()?->is_super_admin ?? false);
        if ($isSuperAdmin) {
            return null;
        }
        if (!$tournament->hasOrganizerOrStaff($userId)) {
            return ResponseHelper::error('Bạn không có quyền thực hiện thao tác này', 403);
        }

        return null;
    }

    public function store(StoreTournamentRequest $request)
    {
        $validated = $request->validated();

        // === Chặn submit nếu sân thi đấu đã bị admin khoá (is_banned = true) ===
        if (!empty($validated['competition_location_id'])) {
            $location = CompetitionLocation::find($validated['competition_location_id']);
            if ($location && $location->is_banned) {
                return ResponseHelper::error('Địa điểm tạm thời bị cấm truy cập', 422);
            }
        }

        $tournament = null;

        DB::transaction(function () use ($validated, &$tournament, $request) {
            if ($request->hasFile('poster')) {
                $savedPath = $this->imageService->processAndSaveImage(
                    $request->file('poster'),
                    'tournaments/posters',
                    'poster_',
                    720,
                    65
                );
                $validated['poster'] = $savedPath;
            }

            $validated = $this->normalizePlayFormatInput($validated);

            $tournament = Tournament::create([
                ...$validated,
                'created_by' => auth()->id(),
            ]);

            TournamentStaff::create([
                'tournament_id' => $tournament->id,
                'user_id' => auth()->id(),
                'role' => TournamentStaff::ROLE_ORGANIZER,
            ]);

            if (array_key_exists('start_date', $validated) || array_key_exists('duration', $validated)) {
                $this->tournamentService->calculateEndDate($tournament);
            }

            if (isset($validated['creator_join']) && $validated['creator_join'] != 0) {
                $participantData = [
                    'tournament_id' => $tournament->id,
                    'user_id' => auth()->id(),
                    'is_confirmed' => true,
                    'self_registered' => false,
                ];

                if (!empty($validated['has_fee'])) {
                    $participantData['payment_status'] = PaymentStatusEnum::CONFIRMED;
                }

                Participant::create($participantData);
            }

            if (!empty($validated['has_fee'])) {
                $this->fundService->createTournamentFundCollection($tournament, $validated);
            }
        });

        $qrUrl = null;
        if ($request->boolean('use_cached_qr') && auth()->user()->latest_used_qr) {
            $qrUrl = auth()->user()->latest_used_qr;
        } elseif ($request->hasFile('qr_code_url')) {
            $qrUrl = $this->imageService->processAndSaveImage(
                $request->file('qr_code_url'),
                'tournaments/qr',
                'qr_',
                500,
                60
            );
        }

        if ($qrUrl) {
            $tournament->update(['qr_code_url' => $qrUrl]);
            auth()->user()->update(['latest_used_qr' => $qrUrl]);
        }

        if ($tournament) {
            $tournament = Tournament::with([
                'createdBy',
                'sport',
                'competitionLocation',
                'club' => fn ($q) => $q->withCount('members'),
            ])->find($tournament->id);
            TournamentCreated::dispatch($tournament);
            DashboardStatUpdated::dispatch('tournaments_this_month', 1, 'incremented');

            // Thông báo tới thành viên + follower (không phải thành viên) của CLB khi tạo giải
            if ($tournament->club_id) {
                $this->notifyClubFollowers(
                    (int) $tournament->club_id,
                    $tournament->name,
                    ClubTournamentCreatedNotification::TYPE_TOURNAMENT,
                    (int) $tournament->id
                );
            }

            // Invalidate club content cache if this tournament belongs to a club
            if ($tournament->club_id) {
                ClubActivityController::forgetClubContentCache($tournament->club_id);
            }
        } else {
            return ResponseHelper::error('Tạo giải đấu thất bại', 500);
        }

        return ResponseHelper::success(new TournamentResource($tournament), 'Tạo giải đấu thành công');
    }

    public function index(Request $request)
    {
        $query = Tournament::withFullRelations();

        if ($request->has('keyword')) {
            $query->search($request->keyword);
        }

        if ($request->has('start_date') || $request->has('end_date')) {
            $query->filterByDate($request->start_date, $request->end_date);
        }

        $userId = auth()->id();
        if (!User::isAppAdmin($userId)) {
            $query->where(function ($q) use ($userId) {
                $q->where('is_private', '!=', 1);
                if ($userId) {
                    $q->orWhere('created_by', $userId)
                        ->orWhereHas('tournamentStaffs', fn ($sq) => $sq->where('user_id', $userId))
                        ->orWhereHas('participants', fn ($pq) => $pq->where('user_id', $userId))
                        ->orWhereHas('club', fn ($cq) => $cq->where('created_by', $userId)
                            ->orWhereHas('activeMembers', fn ($mq) => $mq->where('user_id', $userId)));
                }
            });
        }

        $tournaments = $query->paginate(Tournament::PER_PAGE);

        $data = [
            'tournaments' => TournamentResource::collection($tournaments),
        ];

        $allStaffUsers = $tournaments->getCollection()->flatMap->tournamentStaffs->pluck('user')->filter();
        if ($allStaffUsers->isNotEmpty()) {
            User::loadSportStatsOnUsers($allStaffUsers, 1);
        }

        $meta = [
            'current_page' => $tournaments->currentPage(),
            'last_page' => $tournaments->lastPage(),
            'per_page' => $tournaments->perPage(),
            'total' => $tournaments->total(),
        ];

        return ResponseHelper::success($data, 'Lấy danh sách giải đấu thành công', 200, $meta);
    }

    public function show($id)
    {
        $tournament = Tournament::withFullRelations()->find($id);

        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ((bool) $tournament->is_private && !$this->canViewPrivateTournament($tournament, auth()->id())) {
            return ResponseHelper::error('Bạn không có quyền xem giải đấu riêng tư này', 403);
        }

        // Preload badges for all users (staff + participants + creator) to avoid N+1
        $userIds = collect([
            $tournament->created_by,
            ...$tournament->tournamentStaffs->pluck('user_id'),
            ...$tournament->participants->pluck('user_id'),
        ])->filter()->unique()->values()->toArray();

        $badgeService = app(BadgeService::class);
        $batchBadges = $badgeService->getBatchUserBadges($userIds);

        $participantUserIds = $tournament->participants->pluck('user_id')->filter()->toArray();
        UserListResource::preloadTournamentGuestStatuses($id, $participantUserIds);

        request()->attributes->set('batch_badges', $batchBadges);

        try {
            $response = ResponseHelper::success(new TournamentResource($tournament), 'Lấy chi tiết giải đấu thành công');
        } finally {
            UserListResource::clearBatchGuestStatuses();
        }

        return $response;
    }

    public function update(UpdateTournamentRequest $request, $id)
    {
        $validated = $request->validated();
        $tournament = Tournament::with('staff')->findOrFail($id);

        // === Chặn submit nếu sân thi đấu đã bị admin khoá (is_banned = true) ===
        if (!empty($validated['competition_location_id'])) {
            $location = CompetitionLocation::find($validated['competition_location_id']);
            if ($location && $location->is_banned) {
                return ResponseHelper::error('Địa điểm tạm thời bị cấm truy cập', 422);
            }
        }

        $isSuperAdmin = (bool) (Auth::user()?->is_super_admin ?? false);
        $isOrganizer = $isSuperAdmin || $tournament->hasOrganizer(Auth::id());
        if (!$isOrganizer) {
            return ResponseHelper::error('Bạn không có quyền thay đổi giải đấu', 400);
        }

        // Giải đã hoàn thành → không cho sửa (kể cả thông tin chung).
        $guard = app(EventEditGuardService::class);
        if ($guard->isUpdateLocked($tournament)) {
            return ResponseHelper::error('Giải đấu đã hoàn thành nên không thể cập nhật.', 403);
        }

        $oldCreatorJoin = $tournament->creator_join;
        $oldStatus = $tournament->status;

        $oldClubId = $tournament->club_id;

        DB::transaction(function () use ($validated, $tournament, $request, $oldCreatorJoin) {
            $newPosterPath = null;
            if ($request->hasFile('poster')) {
                $newPosterPath = $this->imageService->processAndSaveImage(
                    $request->file('poster'),
                    'tournaments/posters',
                    'poster_',
                    720,
                    65
                );
                $this->imageService->deleteOldImage($tournament->poster);
                $validated['poster'] = $newPosterPath;
            } elseif ($request->has('remove_poster') && $request->input('remove_poster')) {
                $this->imageService->deleteOldImage($tournament->poster);
                $validated['poster'] = null;
            } else {
                unset($validated['poster']);
            }

            if ($request->hasFile('qr_code_url')) {
                $qrUrl = $this->imageService->processAndSaveImage(
                    $request->file('qr_code_url'),
                    'tournaments/qr',
                    'qr_',
                    500,
                    60
                );
                $validated['qr_code_url'] = $qrUrl;
                $this->imageService->deleteOldImage($tournament->qr_code_url);
            } elseif ($request->boolean('use_cached_qr') && auth()->user()->latest_used_qr) {
                $validated['qr_code_url'] = auth()->user()->latest_used_qr;
            } elseif ($request->filled('qr_code_url')) {
                // Keep existing or string value
            } else {
                unset($validated['qr_code_url']);
            }

            unset($validated['remove_poster']);
            $oldPlayFormat = $tournament->resolvePlayFormat();
            $validated = $this->normalizePlayFormatInput($validated, $tournament);
            $newStatus = $validated['status'] ?? $tournament->status;
            $tournament->fill($validated);
            $tournament->save();

            // Đổi hình thức thi đấu (ví dụ Rally <-> MLP): nạp lại luật mặc định của hình thức mới (SPEC MLP Mục 3)
            $newPlayFormat = $tournament->resolvePlayFormat();
            if ($oldPlayFormat !== $newPlayFormat) {
                $this->resetTournamentTypeRulesForPlayFormat($tournament, $newPlayFormat);
            }

            // Sync payment status khi has_fee thay đổi (free→paid hoặc paid→free)
            $wasPaid = (bool) ($tournament->getOriginal('has_fee') ?? false);
            $isNowPaid = isset($validated['has_fee']) ? (bool) $validated['has_fee'] : $wasPaid;

            if (!$wasPaid && $isNowPaid) {
                // Chuyển từ miễn phí sang thu phí → tạo fund collection
                if ($tournament->has_fee && !$tournament->tournament_fund_collection_id) {
                    $this->fundService->createTournamentFundCollection($tournament, $validated);
                }
                // Đồng thời sync payment status
                $this->syncParticipantsPaymentStatus($tournament, $isNowPaid);
            } elseif ($wasPaid && !$isNowPaid) {
                // Chuyển từ thu phí sang miễn phí
                $this->syncParticipantsPaymentStatus($tournament, $isNowPaid);
            }

            if (array_key_exists('start_date', $validated) || array_key_exists('duration', $validated)) {
                $this->tournamentService->calculateEndDate($tournament);
            }

            if ($newStatus == Tournament::CLOSED && $tournament->getOriginal('status') != Tournament::CLOSED) {
                $this->updateParticipantsRatingStats($tournament);
            }

            if (array_key_exists('creator_join', $validated)) {
                $newCreatorJoin = (bool) $validated['creator_join'];
                $wasCreatorJoin = (bool) $oldCreatorJoin;

                if ($newCreatorJoin && !$wasCreatorJoin) {
                    Participant::firstOrCreate([
                        'tournament_id' => $tournament->id,
                        'user_id' => $tournament->created_by,
                    ], [
                        'is_confirmed' => true,
                        'payment_status' => PaymentStatusEnum::CONFIRMED,
                    ]);
                }

                if (!$newCreatorJoin && $wasCreatorJoin) {
                    $userId = $tournament->created_by;
                    Participant::where('tournament_id', $tournament->id)
                        ->where('user_id', $userId)
                        ->whereNull('checked_in_at')
                        ->delete();

                    TournamentParticipantPayment::where('tournament_id', $tournament->id)
                        ->where('user_id', $userId)
                        ->delete();
                }
            }

        });

        $tournament = Tournament::withBasicRelations()->find($tournament->id);
        $tournament->load([
            'participants.user.sports.sport',
            'participants.user.sports.scores',
            'participants.guarantor',
        ]);
        TournamentUpdated::dispatch($tournament, $oldStatus !== $tournament->status ? ['status' => $oldStatus] : []);

        if ($isSuperAdmin && $oldStatus !== (int) $tournament->status) {
            app(AuditLogService::class)->log(
                Auth::user(),
                'superadmin_update_tournament',
                Tournament::class,
                $tournament->id,
                ['old_status' => $oldStatus, 'new_status' => $tournament->status],
                ['actor_role' => 'superadmin']
            );
        }

        // Invalidate club content cache for both old and new club (in case club was changed)
        $newClubId = $tournament->club_id;

        // Đổi CLB → chuyển toàn bộ dấu vết tài chính sang CLB mới.
        if ($newClubId && (int) $newClubId !== (int) $oldClubId) {
            $guard->moveFinanceToClub($tournament, (int) $newClubId);
        }

        if ($oldClubId) {
            ClubActivityController::forgetClubContentCache($oldClubId);
        }
        if ($newClubId && $newClubId !== $oldClubId) {
            ClubActivityController::forgetClubContentCache($newClubId);
        }

        return ResponseHelper::success(new TournamentResource($tournament), 'Cập nhật giải đấu thành công');
    }

    public function destroy(Request $request)
    {
        $tournament = Tournament::with('staff')->find($request->id);

        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ((bool) $tournament->is_private && !$this->canViewPrivateTournament($tournament, auth()->id())) {
            return ResponseHelper::error('Bạn không có quyền xem giải đấu riêng tư này', 403);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        $isSuperAdmin = (bool) (Auth::user()?->is_super_admin ?? false);

        if ($tournament->status === Tournament::CANCELLED) {
            return ResponseHelper::error('Giải đấu đã bị hủy trước đó rồi', 422);
        }

        // Đã thu tiền hoặc đã nhập trận → không cho xoá (kể cả super admin).
        $blockReason = app(EventEditGuardService::class)->deletionBlockReason($tournament);
        if ($blockReason) {
            return ResponseHelper::error($blockReason, 403);
        }

        $tournamentName = $tournament->name;
        $tournamentId = $tournament->id;

        DB::transaction(function () use ($tournament) {
            // tournament_types cascade xóa participants, groups → matches
            // tournament_fund_collections cascade xóa contributions, collection_members
            // tournament_participant_payments đã có cascade qua participants
            $tournament->delete();
        });

        if ($isSuperAdmin) {
            app(AuditLogService::class)->log(
                Auth::user(),
                'superadmin_delete_tournament',
                Tournament::class,
                $tournamentId,
                ['status' => $tournament->status, 'name' => $tournamentName],
                ['actor_role' => 'superadmin']
            );
        }

        TournamentDeleted::dispatch($tournamentId, $tournamentName);
        DashboardStatUpdated::dispatch('active_tournaments', 1, 'decremented');

        return ResponseHelper::success(null, 'Xóa giải đấu thành công');
    }

    /**
     * POST /api/tournaments/{id}/lock-fee
     * Lock phí mỗi người sau khi giải đấu bắt đầu
     *
     * Chỉ áp dụng khi auto_split_fee = true.
     * Tính feePerPerson dựa trên số participant đã confirmed và cập nhật final_fee_per_person.
     */
    public function lockFee(int $tournamentId)
    {
        $tournament = Tournament::with('staff')->find($tournamentId);
        if (!$tournament) {
            return ResponseHelper::error('Giải đấu không tồn tại', 404);
        }

        if ((bool) $tournament->is_private && !$this->canViewPrivateTournament($tournament, auth()->id())) {
            return ResponseHelper::error('Bạn không có quyền xem giải đấu riêng tư này', 403);
        }

        if ($err = $this->authorizeAdmin($tournament)) {
            return $err;
        }

        if (!$tournament->auto_split_fee) {
            return ResponseHelper::error('Chỉ áp dụng cho giải có chia tiền tự động', 422);
        }

        if ($tournament->auto_payment_created) {
            return ResponseHelper::error('Phí đã được lock trước đó, không thể cập nhật lại', 422);
        }

        $participantCount = $tournament->participants()->where('is_confirmed', true)->count();
        $feePerPerson = $participantCount > 0
            ? (int) round($tournament->fee_amount / $participantCount)
            : 0;

        $tournament->update([
            'final_fee_per_person' => $feePerPerson,
            'auto_payment_created' => true,
        ]);

        return ResponseHelper::success([
            'final_fee_per_person' => $feePerPerson,
            'auto_payment_created' => true,
            'participant_count' => $participantCount,
        ], 'Đã lock phí mỗi người');
    }

    /**
     * Lấy bracket cho tournament với cấu trúc mới
     * Trả về: poolStage, leftSide, rightSide, finalMatch, thirdPlaceMatch
     *
     * Route: GET /api/tournaments/{id}/bracket
     * Alias: GET /api/tournament-detail/{id}/bracket (backward compatible)
     *
     * @param  int  $id  Tournament ID
     * @return JsonResponse
     */
    public function getBracket($id)
    {
        try {
            $tournament = Tournament::with('tournamentTypes')->find($id);

            if (!$tournament) {
                return ResponseHelper::error('Giải đấu không tồn tại', 404);
            }

            if ((bool) $tournament->is_private && !$this->canViewPrivateTournament($tournament, auth()->id())) {
                return ResponseHelper::error('Bạn không có quyền xem nhánh đấu của giải riêng tư này', 403);
            }

            $tournamentType = $tournament->tournamentTypes->first();

            if (!$tournamentType) {
                return ResponseHelper::error('Giải đấu chưa có tournament type', 404);
            }

            // Sử dụng getBracketNew cho format Mixed, getBracket cho các format khác
            if ($tournamentType->format === TournamentType::FORMAT_MIXED) {
                return $this->tournamentTypeController->getBracketNew($tournamentType);
            } else {
                return $this->tournamentTypeController->getBracket($tournamentType);
            }
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Throwable $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi lấy bracket giải đấu', 500);
        }
    }

    private function canViewPrivateTournament(Tournament $tournament, ?int $userId): bool
    {
        if (!$userId) {
            return false;
        }
        if (User::isAppAdmin($userId) || (int) $tournament->created_by === $userId) {
            return true;
        }
        if ($tournament->tournamentStaffs()->where('user_id', $userId)->exists()) {
            return true;
        }
        if ($tournament->participants()->where('user_id', $userId)->exists()) {
            return true;
        }
        if ($tournament->club_id && $tournament->club?->isMember($userId)) {
            return true;
        }

        return false;
    }

    /**
     * BTC / staff / trọng tài / staff CLB đánh dấu check-in.
     * - `participantId` trong URL: ưu tiên là participants.id (VĐV); nếu không có thì coi là tournament_staff.id (BTC).
     * - Kèo CLB: body cần club_id khi giải thuộc CLB.
     */
    public function markParticipantCheckIn(Request $request, int $tournamentId, int $participantId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::with('staff')->findOrFail($tournamentId);

        if ($err = $this->authorizeMarkParticipantAttendance($request, $tournament, $userId)) {
            return $err;
        }

        $participant = $tournament->participants()->where('id', $participantId)->first();
        if ($participant) {
            if ($participant->checked_in_at) {
                return ResponseHelper::error('Thành viên đã check-in rồi. Không thể check-in lại.', 422);
            }

            if ($participant->is_absent) {
                $participant->update([
                    'is_confirmed' => true,
                    'checked_in_at' => now(),
                    'is_absent' => false,
                ]);
            } else {
                $participant->update([
                    'is_confirmed' => true,
                    'checked_in_at' => now(),
                ]);
            }

            $participant->load('user');

            $this->syncStaffAttendanceFromParticipant($participant);

            return ResponseHelper::success(
                new ParticipantResource($participant),
                'Đã đánh dấu check-in thành công'
            );
        }

        $tournamentStaff = TournamentStaff::where('tournament_id', $tournamentId)
            ->where('id', $participantId)
            ->first();

        if (!$tournamentStaff) {
            return ResponseHelper::error('Thành viên hoặc thành viên ban tổ chức không tồn tại trong giải đấu này', 404);
        }

        if ($tournamentStaff->checked_in_at) {
            return ResponseHelper::error('Thành viên ban tổ chức đã check-in rồi. Không thể check-in lại.', 422);
        }

        if ($tournamentStaff->is_absent) {
            $tournamentStaff->update([
                'checked_in_at' => now(),
                'is_absent' => false,
            ]);
        } else {
            $tournamentStaff->update([
                'checked_in_at' => now(),
            ]);
        }

        $tournamentStaff->load('user');

        $this->syncParticipantAttendanceFromStaff($tournamentStaff);

        return ResponseHelper::success(
            new TournamentStaffResource($tournamentStaff),
            'Đã đánh dấu check-in thành công'
        );
    }

    /**
     * Đánh dấu check-in nhiều participants cùng lúc.
     * Body: { participant_ids: int[] }
     */
    public function markCheckInAll(Request $request, int $tournamentId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $participantIds = $validated['participant_ids'];

        $tournament = Tournament::with('staff')->findOrFail($tournamentId);

        if ($err = $this->authorizeMarkParticipantAttendance($request, $tournament, $userId)) {
            return $err;
        }

        $participants = $tournament->participants()
            ->whereIn('id', $participantIds)
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy thành viên nào trong danh sách', 404);
        }

        $updatedCount = 0;
        $skippedIds = [];

        foreach ($participants as $participant) {
            if ($participant->checked_in_at) {
                $skippedIds[] = $participant->id;

                continue;
            }

            if ($participant->is_absent) {
                $participant->update([
                    'is_confirmed' => true,
                    'checked_in_at' => now(),
                    'is_absent' => false,
                ]);
            } else {
                $participant->update([
                    'is_confirmed' => true,
                    'checked_in_at' => now(),
                ]);
            }

            $this->syncStaffAttendanceFromParticipant($participant);
            $updatedCount++;
        }

        return ResponseHelper::success([
            'updated_count' => $updatedCount,
            'skipped_count' => count($skippedIds),
            'skipped_ids' => $skippedIds,
        ], "Đã đánh dấu check-in cho {$updatedCount} thành viên");
    }

    /**
     * Xóa nhiều participants cùng lúc.
     * Body: { participant_ids: int[] }
     * Validation: nếu giải đấu đã start, bỏ qua những người is_confirmed = true.
     */
    public function deleteAll(Request $request, int $tournamentId)
    {
        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $participantIds = $validated['participant_ids'];

        $tournament = Tournament::with('staff')->findOrFail($tournamentId);

        if (!$tournament->hasOrganizer(Auth::id())) {
            return ResponseHelper::error('Không có quyền', 403);
        }

        $participants = Participant::with('user')
            ->where('tournament_id', $tournamentId)
            ->whereIn('id', $participantIds)
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy participant nào', 404);
        }

        $hasStarted = in_array($tournament->status, [
            Tournament::OPEN,
            Tournament::CLOSED,
        ], true);

        $toDelete = $hasStarted
            ? $participants->where('is_confirmed', false)
            : $participants;

        $skipped = $hasStarted
            ? $participants->where('is_confirmed', true)
            : collect();

        $teamIdsInTournament = DB::table('teams')
            ->where('tournament_id', $tournamentId)
            ->pluck('id');

        $userIds = $toDelete->pluck('user_id')->filter()->toArray();

        DB::transaction(function () use ($userIds, $teamIdsInTournament, $toDelete, $tournamentId) {
            DB::table('team_members')
                ->whereIn('user_id', $userIds)
                ->whereIn('team_id', $teamIdsInTournament)
                ->delete();

            TournamentParticipantPayment::where('tournament_id', $tournamentId)
                ->whereIn('user_id', $userIds)
                ->delete();

            $toDelete->each(fn ($p) => $p->delete());
        });

        foreach ($toDelete as $participant) {
            $participant->user?->notify(new TournamentRemovedNotification($participant));
        }

        return ResponseHelper::success([
            'deleted_count' => $toDelete->count(),
            'skipped_count' => $skipped->count(),
            'skipped_ids' => $hasStarted ? $skipped->pluck('id')->toArray() : [],
        ], 'Đã xóa người tham gia khỏi giải đấu');
    }

    /**
     * BTC / staff / trọng tài / staff CLB đánh dấu vắng.
     * - `participantId`: participants.id trước, không có thì tournament_staff.id.
     */
    public function markParticipantAbsent(Request $request, int $tournamentId, int $participantId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::with('staff')->findOrFail($tournamentId);

        if ($err = $this->authorizeMarkParticipantAttendance($request, $tournament, $userId)) {
            return $err;
        }

        $participant = $tournament->participants()->where('id', $participantId)->first();
        if ($participant) {
            if ($participant->is_absent) {
                return ResponseHelper::error('Thành viên đã được đánh dấu vắng mặt rồi', 422);
            }

            if ($participant->checked_in_at) {
                return ResponseHelper::error('Thành viên đã check-in. Không thể đánh dấu vắng mặt.', 422);
            }

            $participant->update([
                'is_absent' => true,
            ]);

            $participant->load('user');

            $this->syncStaffAttendanceFromParticipant($participant);

            return ResponseHelper::success(
                new ParticipantResource($participant),
                'Đã đánh dấu vắng mặt thành công'
            );
        }

        $tournamentStaff = TournamentStaff::where('tournament_id', $tournamentId)
            ->where('id', $participantId)
            ->first();

        if (!$tournamentStaff) {
            return ResponseHelper::error('Thành viên hoặc thành viên ban tổ chức không tồn tại trong giải đấu này', 404);
        }

        if ($tournamentStaff->is_absent) {
            return ResponseHelper::error('Thành viên ban tổ chức đã được đánh dấu vắng mặt rồi', 422);
        }

        if ($tournamentStaff->checked_in_at) {
            return ResponseHelper::error('Thành viên ban tổ chức đã check-in. Không thể đánh dấu vắng mặt.', 422);
        }

        $tournamentStaff->update([
            'is_absent' => true,
        ]);

        $tournamentStaff->load('user');

        $this->syncParticipantAttendanceFromStaff($tournamentStaff);

        return ResponseHelper::success(
            new TournamentStaffResource($tournamentStaff),
            'Đã đánh dấu vắng mặt thành công'
        );
    }

    /**
     * BTC / staff đánh dấu vắng mặt nhiều participants cùng lúc.
     * Body: { participant_ids: int[] }
     */
    public function markAbsentAll(Request $request, int $tournamentId)
    {
        $userId = Auth::id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $validated = $request->validate([
            'participant_ids' => 'required|array|min:1',
            'participant_ids.*' => 'integer',
        ]);

        $tournament = Tournament::with('staff')->findOrFail($tournamentId);

        if ($err = $this->authorizeMarkParticipantAttendance($request, $tournament, $userId)) {
            return $err;
        }

        $participants = $tournament->participants()
            ->whereIn('id', $validated['participant_ids'])
            ->get();

        if ($participants->isEmpty()) {
            return ResponseHelper::error('Không tìm thấy thành viên nào trong danh sách', 404);
        }

        $marked = [];
        $skipped = [];

        foreach ($participants as $participant) {
            if ($participant->is_absent) {
                $skipped[] = ['participant_id' => $participant->id, 'reason' => 'already_absent'];

                continue;
            }
            if ($participant->checked_in_at) {
                $skipped[] = ['participant_id' => $participant->id, 'reason' => 'already_checked_in'];

                continue;
            }

            $participant->update(['is_absent' => true]);
            $participant->load('user');
            $this->syncStaffAttendanceFromParticipant($participant);
            $marked[] = $participant;
        }

        return ResponseHelper::success([
            'marked_count' => count($marked),
            'skipped_count' => count($skipped),
            'skipped' => $skipped,
        ], 'Đã đánh dấu vắng mặt cho ' . count($marked) . ' thành viên');
    }

    /**
     * Thành viên tự check-in vào giải đấu (self-service).
     * - Đã check-in: không thể check-in lại.
     * - Đã vắng: cho phép check-in lại (đổi is_absent = false).
     */
    public function selfCheckIn(int $tournamentId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::withFullRelations()->findOrFail($tournamentId);

        // Kiểm tra giải đấu có đang mở không
        if ($tournament->status === 'completed' || $tournament->status === 'cancelled') {
            return ResponseHelper::error('Giải đấu đã kết thúc hoặc bị hủy. Không thể check-in.', 400);
        }

        $participant = $tournament->participants()
            ->where('user_id', $userId)
            ->first();

        if ($participant) {
            if ($participant->checked_in_at) {
                return ResponseHelper::error('Bạn đã check-in rồi. Không thể check-in lại.', 422);
            }

            if ($participant->is_absent) {
                $participant->update([
                    'is_confirmed' => true,
                    'checked_in_at' => now(),
                    'is_absent' => false,
                ]);
            } else {
                $participant->update([
                    'is_confirmed' => true,
                    'checked_in_at' => now(),
                ]);
            }

            $participant->load('user');

            $this->syncStaffAttendanceFromParticipant($participant);

            return ResponseHelper::success(
                new ParticipantResource($participant),
                'Check-in thành công'
            );
        }

        $tournamentStaff = TournamentStaff::where('tournament_id', $tournamentId)
            ->where('user_id', $userId)
            ->first();

        if (!$tournamentStaff) {
            return ResponseHelper::error('Bạn chưa tham gia giải đấu này', 422);
        }

        if ($tournamentStaff->checked_in_at) {
            return ResponseHelper::error('Bạn đã check-in rồi. Không thể check-in lại.', 422);
        }

        if ($tournamentStaff->is_absent) {
            $tournamentStaff->update([
                'checked_in_at' => now(),
                'is_absent' => false,
            ]);
        } else {
            $tournamentStaff->update([
                'checked_in_at' => now(),
            ]);
        }

        $tournamentStaff->load('user');

        $this->syncParticipantAttendanceFromStaff($tournamentStaff);

        return ResponseHelper::success(
            new TournamentStaffResource($tournamentStaff),
            'Check-in thành công'
        );
    }

    /**
     * Thành viên tự báo vắng khỏi giải đấu (self-service).
     * - Đã check-in: không thể báo vắng.
     * - Đã vắng: không thể báo vắng lại.
     */
    public function selfMarkAbsent(int $tournamentId)
    {
        $userId = Auth::id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $tournament = Tournament::withFullRelations()->findOrFail($tournamentId);

        // Kiểm tra giải đấu có đang mở không
        if ($tournament->status === 'completed' || $tournament->status === 'cancelled') {
            return ResponseHelper::error('Giải đấu đã kết thúc hoặc bị hủy. Không thể báo vắng.', 400);
        }

        $participant = $tournament->participants()
            ->where('user_id', $userId)
            ->first();

        if ($participant) {
            if ($participant->is_absent) {
                return ResponseHelper::error('Bạn đã báo vắng rồi. Không thể báo vắng lại.', 422);
            }

            if ($participant->checked_in_at) {
                return ResponseHelper::error('Bạn đã check-in rồi. Không thể báo vắng.', 422);
            }

            $participant->update([
                'is_absent' => true,
            ]);

            $participant->load('user');

            $this->syncStaffAbsentFromParticipant($participant);

            return ResponseHelper::success(
                new ParticipantResource($participant),
                'Đã báo vắng thành công'
            );
        }

        $tournamentStaff = TournamentStaff::where('tournament_id', $tournamentId)
            ->where('user_id', $userId)
            ->first();

        if (!$tournamentStaff) {
            return ResponseHelper::error('Bạn chưa tham gia giải đấu này', 422);
        }

        if ($tournamentStaff->is_absent) {
            return ResponseHelper::error('Bạn đã báo vắng rồi. Không thể báo vắng lại.', 422);
        }

        if ($tournamentStaff->checked_in_at) {
            return ResponseHelper::error('Bạn đã check-in rồi. Không thể báo vắng.', 422);
        }

        $tournamentStaff->update([
            'is_absent' => true,
        ]);

        $tournamentStaff->load('user');

        $this->syncParticipantAbsentFromStaff($tournamentStaff);

        return ResponseHelper::success(
            new TournamentStaffResource($tournamentStaff),
            'Đã báo vắng thành công'
        );
    }

    /**
     * Cập nhật rating và rank cho tất cả participants khi giải đấu kết thúc
     */
    /**
     * Đồng bộ `play_format` với `participant` và `player_per_team` (tương thích ngược app cũ).
     */
    private function normalizePlayFormatInput(array $validated, ?Tournament $existing = null): array
    {
        $hasPlayFormat = array_key_exists('play_format', $validated) && !empty($validated['play_format']);
        if ($hasPlayFormat) {
            $pf = $validated['play_format'];
            if ($pf === Tournament::PLAY_FORMAT_SINGLE) {
                $validated['participant'] = 'user';
                $validated['player_per_team'] = 1;
                if (!empty($validated['max_player']) && empty($validated['max_team'])) {
                    $validated['max_team'] = $validated['max_player'];
                }
            } elseif ($pf === Tournament::PLAY_FORMAT_DOUBLE) {
                $validated['participant'] = 'team';
                $validated['player_per_team'] = 2;
            } elseif (in_array($pf, [Tournament::PLAY_FORMAT_TEAM_RALLY, Tournament::PLAY_FORMAT_TEAM_MLP], true)) {
                $validated['participant'] = 'team';
                $ppt = (int) ($validated['player_per_team'] ?? $existing?->player_per_team ?? 4);
                $validated['player_per_team'] = $ppt >= 3 ? $ppt : 4;
            }

            return $validated;
        }

        // Legacy client không gửi play_format -> suy từ participant & player_per_team
        if (array_key_exists('participant', $validated) || array_key_exists('player_per_team', $validated) || !$existing) {
            $participant = $validated['participant'] ?? $existing?->participant ?? 'team';
            $ppt = (int) ($validated['player_per_team'] ?? $existing?->player_per_team ?? 2);
            if ($participant === 'user') {
                $validated['play_format'] = Tournament::PLAY_FORMAT_SINGLE;
            } elseif ($ppt >= 3) {
                $validated['play_format'] = $existing?->isMlp()
                    ? Tournament::PLAY_FORMAT_TEAM_MLP
                    : Tournament::PLAY_FORMAT_TEAM_RALLY;
            } else {
                $validated['play_format'] = Tournament::PLAY_FORMAT_DOUBLE;
            }
        }

        return $validated;
    }

    /**
     * Khi BTC đổi hình thức thi đấu, nạp lại luật mặc định ở Thể thức giải cho các TournamentType hiện có.
     */
    private function resetTournamentTypeRulesForPlayFormat(Tournament $tournament, string $newPlayFormat): void
    {
        $inferrer = app(TournamentScoringTypeInferrer::class);
        $types = TournamentType::where('tournament_id', $tournament->id)->get();

        foreach ($types as $type) {
            if ($newPlayFormat === Tournament::PLAY_FORMAT_TEAM_MLP) {
                $cfg = $type->format_specific_config ?? [];
                $cfg['ranking'] = [
                    TournamentType::RANKING_WIN_DRAW_LOSE_POINTS,
                    TournamentType::RANKING_SETS_WON,
                    TournamentType::RANKING_POINTS_WON,
                    TournamentType::RANKING_HEAD_TO_HEAD,
                ];
                $type->update([
                    'match_rules' => [[
                        'mlp' => $inferrer->defaultMlpConfig(),
                    ]],
                    'format_specific_config' => $cfg,
                ]);
            } elseif ($newPlayFormat === Tournament::PLAY_FORMAT_TEAM_RALLY) {
                $type->update([
                    'match_rules' => [[
                        'stage_points' => $inferrer->defaultStagePoints(),
                        'winning_rule' => TournamentType::WIN_RULE_ONE_POINT_AWAY,
                    ]],
                ]);
            } else {
                $type->update([
                    'match_rules' => [[
                        'points_to_win_set' => 11,
                        'winning_rule' => TournamentType::WIN_RULE_TWO_POINT_AWAY,
                        'sets_per_match' => 1,
                    ]],
                ]);
            }
        }
    }

    private function updateParticipantsRatingStats(Tournament $tournament): void
    {
        $this->tournamentService->updateParticipantsRatingStats($tournament);
    }

    private function syncParticipantsPaymentStatus(Tournament $tournament, bool $isNowPaid): void
    {
        $organizerIds = $tournament->staff()
            ->where('role', TournamentStaff::ROLE_ORGANIZER)
            ->pluck('user_id')
            ->toArray();

        $sponsoredByOrganizerGuestIds = [];
        if (!empty($organizerIds)) {
            $sponsoredByOrganizerGuestIds = Participant::where('tournament_id', $tournament->id)
                ->where('is_guest', true)
                ->whereNotNull('guarantor_user_id')
                ->whereIn('guarantor_user_id', $organizerIds)
                ->pluck('user_id')
                ->toArray();
        }

        $confirmedParticipants = $tournament->participants()
            ->where('is_confirmed', true)
            ->get();

        if ($confirmedParticipants->isEmpty()) {
            return;
        }

        $feePerPerson = 0;
        if ($isNowPaid) {
            $feePerPerson = $tournament->fee_amount ?? 0;
        }

        foreach ($confirmedParticipants as $participant) {
            $isOrganizer = in_array($participant->user_id, $organizerIds);
            $isSponsoredByOrganizer = in_array($participant->user_id, $sponsoredByOrganizerGuestIds);

            if (!$isNowPaid) {
                if ($participant->payment_status !== PaymentStatusEnum::CANCELLED) {
                    $participant->update(['payment_status' => PaymentStatusEnum::CANCELLED]);
                }
                TournamentParticipantPayment::where('tournament_id', $tournament->id)
                    ->where('participant_id', $participant->id)
                    ->update(['status' => TournamentParticipantPayment::STATUS_REJECTED]);
            } elseif ($isOrganizer || $isSponsoredByOrganizer) {
                if ($participant->payment_status !== PaymentStatusEnum::CONFIRMED) {
                    $participant->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
                }
                $this->upsertTournamentPaymentRecord($tournament, $participant, 0, TournamentParticipantPayment::STATUS_CONFIRMED);
            } else {
                if ($participant->payment_status !== PaymentStatusEnum::PENDING) {
                    $participant->update(['payment_status' => PaymentStatusEnum::PENDING]);
                }
                $this->upsertTournamentPaymentRecord($tournament, $participant, $feePerPerson, TournamentParticipantPayment::STATUS_PENDING);
            }
        }
    }

    private function upsertTournamentPaymentRecord(Tournament $tournament, Participant $participant, float $amount, string $status): void
    {
        $existing = TournamentParticipantPayment::where('tournament_id', $tournament->id)
            ->where('participant_id', $participant->id)
            ->first();

        if ($existing) {
            $existing->update(['amount' => $amount, 'status' => $status]);
        } else {
            TournamentParticipantPayment::create([
                'tournament_id' => $tournament->id,
                'participant_id' => $participant->id,
                'user_id' => $participant->user_id,
                'amount' => $amount,
                'status' => $status,
            ]);
        }
    }

    /**
     * Cập nhật ảnh background cho modal sơ đồ thi đấu (BracketMixedPreview).
     *
     * - Method: POST
     * - Body: multipart/form-data với field `bracket_background` (file ảnh)
     *         hoặc `remove_background` = 1 để xoá ảnh (về mặc định)
     * - Quyền: chỉ organizer/staff/club-staff của giải
     */
    public function updateBracketBackground(Request $request, int $tournamentId)
    {
        try {
            $tournament = Tournament::find($tournamentId);
            if (!$tournament) {
                return ResponseHelper::error('Giải đấu không tồn tại', 404);
            }

            if ((bool) $tournament->is_private && !$this->canViewPrivateTournament($tournament, auth()->id())) {
                return ResponseHelper::error('Bạn không có quyền xem nhánh đấu của giải riêng tư này', 403);
            }

            // Phân quyền: organizer/staff/club-staff
            $authError = $this->authorizeAdmin($tournament);
            if ($authError !== null) {
                return $authError;
            }

            $validated = $request->validate([
                'bracket_background' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
                'remove_background' => 'nullable|boolean',
            ], [
                'bracket_background.mimes' => 'Ảnh background chỉ chấp nhận định dạng: jpg, jpeg, png, webp',
                'bracket_background.max' => 'Ảnh background không được vượt quá 5MB',
            ]);

            // Trường hợp 1: User muốn xoá ảnh background (về mặc định)
            if ($request->boolean('remove_background') && !$request->hasFile('bracket_background')) {
                $this->imageService->deleteOldImage($tournament->bracket_background);
                $tournament->bracket_background = null;
                $tournament->save();

                return ResponseHelper::success([
                    'tournament_id' => $tournament->id,
                    'bracket_background_url' => null,
                    'message' => 'Đã xoá ảnh background. Hệ thống sẽ dùng ảnh mặc định.',
                ]);
            }

            // Trường hợp 2: Upload ảnh mới
            if (!$request->hasFile('bracket_background')) {
                return ResponseHelper::error('Vui lòng chọn ảnh background hoặc gửi remove_background=1 để xoá', 422);
            }

            $savedPath = $this->imageService->processAndSaveImage(
                $request->file('bracket_background'),
                'tournaments/bracket-backgrounds',
                'bracket_bg_',
                1920, // width tối đa cho background
                80    // quality
            );

            // Xoá ảnh cũ (nếu có) trước khi lưu cái mới
            $this->imageService->deleteOldImage($tournament->bracket_background);

            $tournament->bracket_background = $savedPath;
            $tournament->save();

            return ResponseHelper::success([
                'tournament_id' => $tournament->id,
                'bracket_background_url' => $tournament->fresh()->bracket_background_url,
                'message' => 'Cập nhật ảnh background thành công',
            ]);
        } catch (ValidationException $e) {
            return ResponseHelper::error($e->getMessage(), 422, $e->errors());
        } catch (Throwable $e) {
            return ResponseHelper::error(
                'Có lỗi xảy ra khi cập nhật ảnh background: ' . $e->getMessage(),
                500
            );
        }
    }

    /**
     * Lấy ảnh background hiện tại của giải đấu.
     * API public (không cần auth) để mọi người xem đều có thể load được background.
     */
    public function getBracketBackground(int $tournamentId)
    {
        try {
            $tournament = Tournament::find($tournamentId);
            if (!$tournament) {
                return ResponseHelper::error('Giải đấu không tồn tại', 404);
            }

            if ((bool) $tournament->is_private && !$this->canViewPrivateTournament($tournament, auth()->id())) {
                return ResponseHelper::error('Bạn không có quyền xem nhánh đấu của giải riêng tư này', 403);
            }

            return ResponseHelper::success([
                'tournament_id' => $tournament->id,
                'bracket_background_url' => $tournament->bracket_background_url,
            ]);
        } catch (Throwable $e) {
            return ResponseHelper::error(
                'Có lỗi xảy ra khi lấy ảnh background: ' . $e->getMessage(),
                500
            );
        }
    }

    /**
     * Gửi notification + push tới thành viên CLB + follower (không trùng thành viên)
     * khi CLB tạo Tournament.
     */
    private function notifyClubFollowers(int $clubId, string $tournamentName, string $tournamentType, int $tournamentId): void
    {
        $memberIds = ClubMember::where('club_id', $clubId)
            ->where('membership_status', ClubMembershipStatus::Joined->value)
            ->where('status', ClubMemberStatus::Active->value)
            ->pluck('user_id');

        $followerIds = Follow::where('followable_id', $clubId)
            ->where('followable_type', Club::class)
            ->whereNotIn('user_id', $memberIds)
            ->pluck('user_id');

        $recipientIds = $memberIds->merge($followerIds)->unique()->values();

        if ($recipientIds->isEmpty()) {
            return;
        }

        $club = Club::find($clubId);
        if (!$club) {
            return;
        }

        $isMini = $tournamentType === ClubTournamentCreatedNotification::TYPE_MINI_TOURNAMENT;
        $label = $isMini ? 'kèo' : 'giải đấu';
        $type = $isMini ? 'CLUB_MINI_TOURNAMENT_CREATED' : 'CLUB_TOURNAMENT_CREATED';
        $title = "CLB {$club->name} vừa tạo {$label} mới";
        $body = $tournamentName;
        $data = [
            'type' => $type,
            'club_id' => (string) $clubId,
            'tournament_id' => (string) $tournamentId,
            'tournament_type' => $tournamentType,
        ];

        foreach ($recipientIds as $userId) {
            $user = User::find($userId);
            if (!$user) {
                continue;
            }
            $user->notify(new ClubTournamentCreatedNotification($club, $tournamentName, $tournamentType, $tournamentId));
            SendPushJob::dispatch((int) $userId, $title, $body, $data);
        }
    }
}
