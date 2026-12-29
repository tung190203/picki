<?php

namespace App\Http\Controllers;

use App\Enums\ClubMemberRole;
use App\Enums\ClubMembershipStatus;
use App\Enums\ClubMemberStatus;
use App\Enums\ClubStatus;
use App\Exceptions\BusinessException;
use App\Helpers\ResponseHelper;
use App\Http\Requests\Club\GetClubsRequest;
use App\Http\Requests\Club\GetLeaderboardRequest;
use App\Http\Requests\Club\LeaveClubRequest;
use App\Http\Requests\Club\StoreClubRequest;
use App\Http\Requests\Club\UpdateClubFundRequest;
use App\Http\Requests\Club\UpdateClubRequest;
use App\Http\Requests\Club\VerifyClubRequest;
use App\Http\Resources\Club\ClubDetailResource;
use App\Http\Resources\Club\ClubLeaderboardResource;
use App\Http\Resources\Club\ClubListResource;
use App\Http\Resources\ClubResource;
use App\Http\Resources\Map\MapClubResource;
use App\Models\Club\Club;
use App\Models\Club\ClubChatConversation;
use App\Models\User;
use App\Services\BadgeService;
use App\Services\Club\ClubAchievementLeaderboardService;
use App\Services\Club\ClubDetailAssembler;
use App\Services\Club\ClubLeaderboardService;
use App\Services\Club\ClubService;
use App\Services\GeocodingService;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ClubController extends Controller
{
    public function __construct(
        protected ClubService $clubService,
        protected ClubLeaderboardService $leaderboardService,
        protected ClubDetailAssembler $clubDetailAssembler,
        protected GeocodingService $geocodingService
    ) {}

    public function index(GetClubsRequest $request)
    {
        $userId = auth()->id();
        $isMap = filter_var(
            $request->boolean('map_mode') || $request->boolean('is_map'),
            FILTER_VALIDATE_BOOLEAN
        );

        if ($isMap) {
            $clubs = $this->clubService->searchClubsForMap($request->validated(), $userId);

            return ResponseHelper::success([
                'data' => MapClubResource::collection($clubs),
                'meta' => [
                    'total' => $clubs->count(),
                    'map_mode' => true,
                ],
            ], 'Lấy danh sách câu lạc bộ cho bản đồ thành công');
        }

        $clubs = $this->clubService->searchClubs($request->validated(), $userId);

        if ($userId && $clubs->isNotEmpty()) {
            $this->clubService->attachUnreadNotificationCount($clubs->items(), $userId);
        }

        $data = [
            'clubs' => ClubListResource::collection($clubs),
        ];

        $meta = [
            'current_page' => $clubs->currentPage(),
            'last_page' => $clubs->lastPage(),
            'per_page' => $clubs->perPage(),
            'total' => $clubs->total(),
        ];

        return ResponseHelper::success($data, 'Lấy danh sách câu lạc bộ thành công', 200, $meta);
    }

    public function store(StoreClubRequest $request)
    {
        $userId = auth()->id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập để tạo CLB', 401);
        }

        try {
            $club = $this->clubService->createClub($request->validated(), $userId);
            ClubChatConversation::forClub($club->id, $club->name);

            $message = $club->status === ClubStatus::Draft
                ? 'Lưu bản nháp CLB thành công'
                : 'Tạo câu lạc bộ thành công';

            return ResponseHelper::success(new ClubResource($club), $message);
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi tạo câu lạc bộ', 400);
        }
    }

    public function show(Request $request, $clubId)
    {
        $club = Club::with([
            'creator:id,full_name,avatar_url',
            'profile',
            'mainWallet:id,club_id,currency,qr_code_url,qr_note',
            'homeCourts:id,name,address,latitude,longitude,image',
        ])
            ->withCount('activeMembers')
            ->withCount('guestProfiles')
            ->find($clubId);
        if (!$club) {
            return ResponseHelper::error('Câu lạc bộ không còn tồn tại trong hệ thống', 404);
        }

        $userId = auth()->id();

        if ($club->is_banned && !User::isSuperAdmin($userId)) {
            return ResponseHelper::error('CLB này tạm thời bị cấm truy cập', 403);
        }

        try {
            // Access control + membership flags via ClubService
            $club = $this->clubService->getClubDetail($club, $userId);

            // Assemble full detail: rank, unread count, members, skill level
            // GET /clubs/{id} keeps detail behavior throughout rollout — no breaking change
            $includeMembers = $request->boolean('include_members', true);
            $club = $this->clubDetailAssembler->assemble($club, $userId, [
                'include_members' => $includeMembers,
            ]);

            return ResponseHelper::success(new ClubDetailResource($club), 'Lấy thông tin câu lạc bộ thành công');
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            Log::error('ClubController::show error', [
                'club_id' => $clubId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return ResponseHelper::error('Có lỗi xảy ra khi lấy thông tin câu lạc bộ: ' . $e->getMessage(), 500);
        }
    }

    public function update(UpdateClubRequest $request, $clubId)
    {
        $club = Club::findOrFail($clubId);
        $userId = auth()->id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $updatableFields = [
            'name', 'address', 'latitude', 'longitude', 'logo_url', 'status', 'is_public',
            'cover_image_url', 'description', 'phone', 'email', 'website', 'city', 'province', 'country', 'footer',
            'zalo_link', 'zalo_link_enabled', 'qr_zalo', 'qr_zalo_enabled', 'remove_qr_zalo', 'qr_code_enabled',
            'rules', 'recurring_schedule_text',
        ];

        $hasAnyField = $request->hasAny($updatableFields) ||
                       $request->hasFile('logo_url') ||
                       $request->hasFile('cover_image_url') ||
                       $request->hasFile('qr_code_image_url') ||
                       $request->hasFile('qr_zalo');

        if (!$hasAnyField) {
            return ResponseHelper::error('Không có trường nào được gửi lên để cập nhật', 400);
        }

        try {
            $club = $this->clubService->updateClub($club, $request->validated(), $userId);

            return ResponseHelper::success(new ClubResource($club), 'Cập nhật câu lạc bộ thành công');
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi cập nhật câu lạc bộ', 400);
        }
    }

    public function destroy($clubId)
    {
        $club = Club::with('profile')->findOrFail($clubId);
        $userId = auth()->id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        try {
            $this->clubService->deleteClub($club, $userId);

            return ResponseHelper::success([], 'Xóa câu lạc bộ thành công');
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi xóa câu lạc bộ', 403);
        }
    }

    public function restore($clubId)
    {
        $club = Club::onlyTrashed()->findOrFail($clubId);
        $userId = auth()->id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        try {
            $club = $this->clubService->restoreClub($club, $userId);

            return ResponseHelper::success(
                new ClubResource($club),
                'Khôi phục câu lạc bộ thành công. Lưu ý: Tên CLB đã được thay đổi để tránh trùng lặp. Bạn có thể cập nhật lại tên nếu cần.'
            );
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi khôi phục câu lạc bộ', 403);
        }
    }

    public function leave(LeaveClubRequest $request, $clubId)
    {
        $club = Club::findOrFail($clubId);
        $userId = auth()->id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        try {
            $result = $this->clubService->leaveClub(
                $club,
                $userId,
                $request->input('transfer_to_user_id')
            );

            if (!empty($result)) {
                return ResponseHelper::success($result, 'Bạn đã nhượng quyền quản lý và rời CLB thành công');
            }

            return ResponseHelper::success([], 'Bạn đã rời CLB');
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi rời câu lạc bộ', 400);
        }
    }

    public function myClubs(Request $request)
    {
        $userId = auth()->id();

        $staffRoles = [
            ClubMemberRole::Admin,
            ClubMemberRole::Manager,
            ClubMemberRole::Treasurer,
            ClubMemberRole::Secretary,
        ];

        $query = Club::select([
            'id', 'name', 'address', 'latitude', 'longitude', 'logo_url',
            'status', 'is_public', 'is_verified', 'is_banned', 'created_by', 'created_at',
        ])->whereHas('members', function ($q) use ($userId, $staffRoles) {
            $q->where('user_id', $userId)
                ->where('membership_status', ClubMembershipStatus::Joined)
                ->where('status', ClubMemberStatus::Active)
                ->whereIn('role', $staffRoles);
        });

        $clubs = $query
            ->with(['profile:id,club_id,cover_image_url,description', 'creator:id,full_name,avatar_url', 'mainWallet:id,club_id,qr_code_url,qr_note'])
            ->withCount('activeMembers')
            ->withCount('guestProfiles')
            ->get();

        if ($userId) {
            $this->clubService->attachUnreadNotificationCount($clubs, $userId);
            $this->clubService->attachMembershipStatus($clubs, $userId);
        }

        return ResponseHelper::success(ClubResource::collection($clubs), 'Lấy danh sách câu lạc bộ của tôi thành công');
    }

    public function myJoinedClubs(Request $request)
    {
        $userId = auth()->id();

        $clubs = Club::whereHas('members', function ($q) use ($userId) {
            $q->where('user_id', $userId)
                ->where('membership_status', ClubMembershipStatus::Joined);
        })
            ->select('id', 'name', 'logo_url', 'is_verified')
            ->orderBy('name')
            ->get();

        return ResponseHelper::success($clubs, 'Lấy danh sách câu lạc bộ đã tham gia thành công');
    }

    public function getProfile($clubId)
    {
        $club = Club::select(['id', 'name', 'address', 'latitude', 'longitude', 'logo_url', 'status'])
            ->with(['profile', 'creator:id,full_name,avatar_url'])
            ->findOrFail($clubId);

        return ResponseHelper::success([
            'club_id' => $club->id,
            'name' => $club->name,
            'address' => $club->address,
            'latitude' => $club->latitude,
            'longitude' => $club->longitude,
            'logo_url' => $club->logo_url,
            'status' => $club->status,
            'profile' => ClubResource::formatProfile($club->profile),
        ], 'Lấy thông tin profile CLB thành công');
    }

    public function getFund($clubId)
    {
        $userId = auth()->id();
        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        $club = Club::select(['id', 'created_by'])
            ->with(['mainWallet:id,club_id,currency,qr_code_url,qr_note'])
            ->findOrFail($clubId);

        if (!$club->isMember($userId) && (int) $club->created_by !== (int) $userId && !User::isAppAdmin($userId)) {
            return ResponseHelper::error('Chỉ thành viên CLB mới có quyền xem thông tin quỹ CLB', 403);
        }

        $mainWallet = $club->mainWallet;

        $fund = [
            'club_id' => $club->id,
            'main_wallet_id' => $mainWallet?->id,
            'balance' => $mainWallet?->balance ?? 0,
            'currency' => $mainWallet?->currency ?? 'VND',
            'qr_code_url' => $mainWallet?->qr_code_url,
            'total_wallets' => $club->mainWallet ? 1 : 0,
        ];

        return ResponseHelper::success($fund, 'Lấy thông tin quỹ CLB thành công');
    }

    public function updateFund(UpdateClubFundRequest $request, $clubId)
    {
        $club = Club::findOrFail($clubId);
        $userId = auth()->id();

        if (!$userId) {
            return ResponseHelper::error('Bạn cần đăng nhập', 401);
        }

        try {
            $result = $this->clubService->updateFund($club, $request->input('qr_code_url'), $userId);

            return ResponseHelper::success($result, 'Cập nhật thông tin quỹ CLB thành công');
        } catch (BusinessException $e) {
            return ResponseHelper::error($e->getMessage(), $e->getHttpCode());
        } catch (Exception $e) {
            return ResponseHelper::error('Có lỗi xảy ra khi cập nhật quỹ câu lạc bộ', 404);
        }
    }

    public function verify(VerifyClubRequest $request, $clubId)
    {
        $club = Club::findOrFail($clubId);
        $user = auth()->user();

        if (!$user || $user->role !== User::ADMIN) {
            return ResponseHelper::error('Chỉ admin hệ thống mới có quyền verify CLB', 403);
        }

        $club = $this->clubService->verifyClub($club, $request->input('is_verified'));

        $message = $request->input('is_verified')
            ? 'Xác minh CLB thành công'
            : 'Hủy xác minh CLB thành công';

        return ResponseHelper::success(
            new ClubResource($club),
            $message
        );
    }

    public function searchLocation(Request $request)
    {
        $validated = $request->validate([
            'query' => 'required|string|max:255',
        ]);

        $results = $this->geocodingService->search($validated['query']);

        return ResponseHelper::success($results, 'Tìm kiếm địa điểm thành công');
    }

    public function detailGooglePlace(Request $request)
    {
        $validated = $request->validate([
            'place_id' => 'required|string|max:255',
        ]);

        $result = $this->geocodingService->getGooglePlaceDetail($validated['place_id']);

        return ResponseHelper::success($result, 'Lấy chi tiết địa điểm thành công');
    }

    public function getLeaderboard(GetLeaderboardRequest $request, $clubId)
    {
        $club = Club::findOrFail($clubId);

        $type = $request->input('type', 'rating');
        $subType = $request->input('sub_type', 'star');
        $timeFrame = $request->input('time_frame', 'month');
        $perPage = (int) $request->input('per_page', 50);

        if ($type === 'achievement') {
            $achievementService = app(ClubAchievementLeaderboardService::class);
            $rankedLeaderboard = $achievementService->getLeaderboard($club, $subType, $timeFrame);

            $total = $rankedLeaderboard->count();
            $currentPage = max(1, (int) $request->query('page', 1));
            $lastPage = (int) ceil($total / $perPage) ?: 1;
            $offset = ($currentPage - 1) * $perPage;
            $paginatedData = $rankedLeaderboard->slice($offset, $perPage)->values();

            $response = [
                'club_info' => [
                    'id' => $club->id,
                    'name' => $club->name,
                    'member_count' => $total,
                ],
                'updated_at' => now()->toISOString(),
                'leaderboard' => $paginatedData,
            ];

            $meta = [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ];

            return ResponseHelper::success($response, 'Lấy bảng xếp hạng thành tích thành công', 200, $meta);
        }

        $rankedLeaderboard = $this->leaderboardService->getLeaderboard($club);

        if ($rankedLeaderboard->isEmpty()) {
            return ResponseHelper::success([
                'club_info' => [
                    'id' => $club->id,
                    'name' => $club->name,
                    'member_count' => 0,
                ],
                'updated_at' => now()->toISOString(),
                'leaderboard' => [],
            ], 'Bảng xếp hạng câu lạc bộ');
        }

        $total = $rankedLeaderboard->count();
        $currentPage = max(1, (int) $request->query('page', 1));
        $lastPage = (int) ceil($total / $perPage) ?: 1;
        $offset = ($currentPage - 1) * $perPage;
        $paginatedData = $rankedLeaderboard->slice($offset, $perPage)->values();

        // ponytail: batch primary_badge cho user hiển thị ở trang hiện tại (1 query).
        // Trước đó ClubLeaderboardResource::$user->primary_badge query per row.
        $pageUsers = $paginatedData->map(fn ($row) => $row['user'] ?? null)->filter();
        if ($pageUsers->isNotEmpty()) {
            request()->attributes->set(
                'batch_badges',
                app(BadgeService::class)->getBatchUserBadges($pageUsers->pluck('id')->all())
            );
        }

        $response = [
            'club_info' => [
                'id' => $club->id,
                'name' => $club->name,
                'member_count' => $total,
            ],
            'updated_at' => now()->toISOString(),
            'leaderboard' => ClubLeaderboardResource::collection($paginatedData),
        ];

        $meta = [
            'current_page' => $currentPage,
            'last_page' => $lastPage,
            'per_page' => $perPage,
            'total' => $total,
        ];

        return ResponseHelper::success($response, 'Lấy bảng xếp hạng thành công', 200, $meta);
    }
}
