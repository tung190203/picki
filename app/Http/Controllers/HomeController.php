<?php

namespace App\Http\Controllers;

use App\Helpers\ResponseHelper;
use App\Http\Resources\BannerResource;
use App\Http\Resources\ListClubResource;
use App\Http\Resources\ListMiniTournamentResource;
use App\Http\Resources\ListTournamentResource;
use App\Http\Resources\SponsorResource;
use App\Http\Resources\UserSportResource;
use App\Models\Banner;
use App\Models\Club\Club;
use App\Models\MiniTournament;
use App\Models\Sponsor;
use App\Models\Sport;
use App\Models\Tournament;
use App\Models\User;
use App\Models\UserSport;
use App\Models\UserSportScore;
use App\Services\BadgeService;
use App\Services\Club\ClubService;
use App\Services\LeaderboardQualifierService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    public function __construct(protected ClubService $clubService) {}

    public function index(Request $request)
    {
        $validated = $request->validate([
            'mini_tournament_per_page' => 'sometimes|integer|min:1|max:200',
            'tournament_per_page' => 'sometimes|integer|min:1|max:200',
            'banner_per_page' => 'sometimes|integer|min:1|max:200',
            'club_per_page' => 'sometimes|integer|min:1|max:200',
            'leaderboard_club_per_page' => 'sometimes|integer|min:1|max:200',
            'leaderboard_per_page' => 'sometimes|integer|min:1|max:200',
        ]);

        $user = auth()->user();
        $userId = $user->id;

        $sport = Sport::where('slug', 'pickleball')->first();
        if (!$sport) {
            return ResponseHelper::error('Sport không tồn tại.', 404);
        }

        $userSports = UserSport::where('user_id', $userId)
            ->with('sport', 'scores', 'user')
            ->get();

        // Load sport stats on the auth user for UserSportResource
        $user->setRelation('sports', $userSports);
        User::loadSportStatsOnUsers(collect([$user]), 1);

        $primarySportStats = $user->preloaded_sport_stats ?? [
            'win_rate' => 0.0,
            'performance' => 0,
        ];

        $badgeService = app(BadgeService::class);

        $userSettings = $user->settings;
        if (empty($userSettings) || (is_array($userSettings) && empty($userSettings))) {
            $userSettings = (object) [];
        }

        $userInfo = [
            'win_rate' => $primarySportStats['win_rate'] ?? 0.0,
            'performance' => $primarySportStats['performance'] ?? 0,
            'sports' => UserSportResource::collection($userSports),
            'badges' => $badgeService->getUserBadges($userId)['badges'],
            'primary_badge' => $badgeService->getPrimaryBadge($userId),
            'theme_mode' => $user->theme_mode ?? 'system',
            'settings' => $userSettings,
        ];
        $nowVN = Carbon::now('Asia/Ho_Chi_Minh')->toDateString();

        // Lấy upcoming mini tournaments (loại cả kèo đã huỷ và kèo đã đóng, hỗ trợ collapse_series=1 gom 1 chuỗi 1 thẻ)
        $upcomingMiniQuery = MiniTournament::withFullRelations()
            ->whereDate('start_time', '>=', $nowVN)
            ->whereNotIn('status', [MiniTournament::STATUS_CANCELLED, MiniTournament::STATUS_CLOSED])
            ->where(function ($q) {
                $q->whereNull('lifecycle_status')
                    ->orWhereNotIn('lifecycle_status', [MiniTournament::LIFECYCLE_CANCELLED, MiniTournament::LIFECYCLE_CLOSED]);
            })
            ->where(function ($query) use ($userId) {
                $query->whereHas('participants', fn ($p) => $p->where('user_id', $userId)->whereNull('declined_at'))
                    ->orWhereHas('staff', fn ($s) => $s->where('user_id', $userId));
            });

        if ($request->boolean('collapse_series')) {
            $keepIds = (clone $upcomingMiniQuery)
                ->setEagerLoads([])
                ->reorder()
                ->select([DB::raw('MIN(mini_tournaments.id) as keep_id'), 'recurrence_series_id'])
                ->whereNotNull('recurrence_series_id')
                ->groupBy('recurrence_series_id')
                ->pluck('keep_id')
                ->all();

            $upcomingMiniQuery->where(function ($q) use ($keepIds) {
                $q->whereNull('recurrence_series_id');
                if (!empty($keepIds)) {
                    $q->orWhereIn('mini_tournaments.id', $keepIds);
                }
            });
        }

        $upcomingMiniTournaments = $upcomingMiniQuery
            ->orderBy('start_time', 'asc')
            ->take($validated['mini_tournament_per_page'] ?? MiniTournament::PER_PAGE)
            ->get();

        // Lấy upcoming tournaments
        // Logic: VĐV/staff/referee đã được add vào giải thì nhìn thấy giải đó (kể cả DRAFT)
        // Dùng chung scope với Livescore (`accessibleByUser` + `startingFromToday`).
        $upcomingTournaments = Tournament::withFullRelations()
            ->accessibleByUser($userId)
            ->startingFromToday()
            ->orderBy('start_date', 'asc')
            ->take($validated['tournament_per_page'] ?? Tournament::PER_PAGE)
            ->get();

        // Banners
        $todayStr = Carbon::today()->toDateString();
        $userObj = Auth::user();
        $rawBanners = Banner::where(function ($q) {
            $q->where('is_enabled', true)
                ->orWhere(function ($q2) {
                    $q2->whereNull('is_enabled')->where('is_active', true);
                });
        })
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('start_date')
                    ->orWhere('start_date', '<=', $todayStr);
            })
            ->where(function ($q) use ($todayStr) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', $todayStr);
            })
            ->orderByRaw('COALESCE(display_order, `order`, 0) ASC')
            ->get();

        $banners = $rawBanners->filter(function ($b) use ($userObj) {
            $segments = $b->audience_segment_ids;
            if (empty($segments) || in_array('ALL', $segments)) {
                return true;
            }
            if (!$userObj) {
                return false;
            }
            if (in_array('NEW_USERS', $segments) && $userObj->created_at && $userObj->created_at->gte(Carbon::now()->subDays(30))) {
                return true;
            }
            if (in_array('TOURNAMENT_USERS', $segments) && $userObj->participants()->exists()) {
                return true;
            }
            if (in_array('INACTIVE_USERS', $segments) && ($userObj->last_login && $userObj->last_login->lte(Carbon::now()->subDays(14)))) {
                return true;
            }

            return false;
        })
            ->take($validated['banner_per_page'] ?? Banner::PER_PAGE)
            ->values();

        // My club
        // withCount('virtualMembers') để quantity_members trong ListClubResource
        // cộng cả thành viên ảo (club_virtual_members) mà không N+1.
        $myClub = Club::with(['members.user.vnduprScores'])
            ->withCount('guestProfiles')
            ->whereHas('members', fn ($q) => $q->where('user_id', $userId))
            ->take($validated['club_per_page'] ?? Club::PER_PAGE)
            ->get();

        if ($myClub->isNotEmpty()) {
            $this->clubService->attachUnreadNotificationCount($myClub, $userId);
        }

        // Leaderboard club - CACHED (1 giờ)
        $leaderboardClubPerPage = $validated['leaderboard_club_per_page'] ?? Club::PER_PAGE;
        $leaderboardClubCacheKey = 'leaderboard_club:top:' . $leaderboardClubPerPage;

        $leaderboardClub = Cache::remember($leaderboardClubCacheKey, 3600, function () use ($leaderboardClubPerPage) {
            return Club::allClubs()
                ->with(['members.user'])
                ->withCount('guestProfiles')
                ->get()
                ->map(function ($club) {
                    $maxScore = $club->members
                        ->map(fn ($member) => $member->user?->vnduprScores?->max('score_value') ?? 0)
                        ->max() ?? 0;
                    $club->cached_max_vndupr_score = $maxScore;

                    return $club;
                })
                ->sortByDesc('cached_max_vndupr_score')
                ->take($leaderboardClubPerPage);
        });

        // Leaderboard
        $sportId = $sport->id;
        $perPage = $validated['leaderboard_per_page'] ?? User::PER_PAGE;

        $scoreSubQuery = UserSportScore::query()
            ->select(
                'user_sport.user_id',
                DB::raw('MAX(user_sport_scores.score_value) as vndupr_score')
            )
            ->join('user_sport', 'user_sport.id', '=', 'user_sport_scores.user_sport_id')
            ->where('user_sport.sport_id', $sportId)
            ->where('user_sport_scores.score_type', 'vndupr_score')
            ->groupBy('user_sport.user_id');

        $leaderboard = User::query()
            ->where('users.email', '!=', 'vrplus2018@gmail.com')
            ->whereIn('users.id', app(LeaderboardQualifierService::class)->qualifiedUserIds($sportId))
            ->joinSub($scoreSubQuery, 'scores', function ($join) {
                $join->on('scores.user_id', '=', 'users.id');
            })
            ->with([
                'sports' => function ($query) use ($sportId) {
                    $query->where('sport_id', $sportId)
                        ->with('scores', 'sport', 'user.scoreVerificationRequests');
                },
                'clubs:id,name',
            ])
            ->select(
                'users.*',
                'scores.vndupr_score',
                DB::raw('ROW_NUMBER() OVER (ORDER BY scores.vndupr_score DESC) as rank')
            )
            ->orderByDesc('scores.vndupr_score')
            ->limit($perPage)
            ->get();

        User::loadSportStatsOnUsers($leaderboard, $sportId);

        $userIds = $leaderboard->pluck('id')->toArray();
        $weeklyChanges = User::getBatchWeeklyChanges($userIds, $sportId);

        // Nhãn hàng tài trợ đang active
        $sponsors = Sponsor::active()->get();

        // Trả về data
        $data = [
            'user_info' => $userInfo,
            'settings' => $userSettings,
            'upcoming_mini_tournament' => ListMiniTournamentResource::collection($upcomingMiniTournaments),
            'upcoming_tournaments' => ListTournamentResource::collection($upcomingTournaments),
            'banners' => BannerResource::collection($banners),
            'sponsors' => SponsorResource::collection($sponsors),
            'my_club' => ListClubResource::collection($myClub),
            'leaderboard_club' => ListClubResource::collection($leaderboardClub),
            'leaderboard' => $leaderboard->map(function ($user) use ($weeklyChanges, $sportId) {
                $isVerify = app(LeaderboardQualifierService::class)->inspectUser($user->id, $sportId)['qualified']
                    || (bool) $user->total_matches_has_anchor;

                return [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'visibility' => $user->visibility,
                    'avatar_url' => $user->avatar_url,
                    'rank' => $user->rank,
                    'weekly_change' => $weeklyChanges[$user->id] ?? null,
                    'sports' => $user->relationLoaded('sports') && $user->sports ? UserSportResource::collection($user->sports) : [],
                    'clubs' => $user->clubs->map(function ($club) {
                        return [
                            'id' => $club->id,
                            'name' => $club->name,
                        ];
                    }),
                    'is_anchor' => (bool) $user->is_anchor,
                    'is_verify' => $isVerify,
                ];
            }),
        ];

        return ResponseHelper::success($data, 'Lấy dữ liệu thành công');
    }
}
