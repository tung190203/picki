<?php

namespace App\Http\Controllers\MiniTournamentV2;

use App\Helpers\ResponseHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\MiniTournamentV2\Concerns\MiniTournamentV2Helpers;
use App\Http\Resources\UserListResource;
use App\Models\Club\ClubMember;
use App\Models\MiniParticipant;
use App\Models\MiniTournament;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MiniParticipantCandidateController extends Controller
{
    use MiniTournamentV2Helpers;

    /**
     * POST /api/mini-participants/candidates/{id}
     * Màn 3A: Tìm người sát theo kèo — server tự lấy sân, CLB và lịch từ kèo.
     * 4 nhóm theo thứ tự ưu tiên: previous_session -> same_club -> friends -> near_court.
     * Mỗi người chỉ xuất hiện ở 1 nhóm.
     */
    public function candidates(Request $request, int $id)
    {
        $tournament = MiniTournament::with('competitionLocation')->find($id);
        if (!$tournament) {
            return ResponseHelper::error('Kèo đấu không tồn tại', 404);
        }

        $actorId = (int) $request->user()->id;
        if (!$this->canCoordinate($tournament, $actorId)) {
            return ResponseHelper::error('Bạn không có quyền tìm/mời người chơi cho kèo này', 403);
        }

        $search = trim((string) $request->input('search', ''));
        $filters = is_array($request->input('filters')) ? $request->input('filters') : [];
        $hasSearch = $search !== '';

        $minLevel = !$hasSearch && isset($filters['min_level']) && $filters['min_level'] !== null ? (float) $filters['min_level'] : null;
        $maxLevel = !$hasSearch && isset($filters['max_level']) && $filters['max_level'] !== null ? (float) $filters['max_level'] : null;
        $maxDistanceKm = !$hasSearch && isset($filters['distance']) && $filters['distance'] !== null ? (float) $filters['distance'] : null;
        $noConflict = !$hasSearch && !empty($filters['no_conflict']);
        $genderFilter = !$hasSearch && isset($filters['gender']) && $filters['gender'] !== null ? (int) $filters['gender'] : null;
        $requestedGroup = $request->input('group'); // optional: same_club | friends | near_court
        $page = max((int) $request->input('page', 1), 1);
        $perGroupLimit = min(max((int) $request->input('per_page', 30), 1), 100);

        // 1. Trạng thái tham gia hiện tại trong kèo này
        $existingParticipants = MiniParticipant::where('mini_tournament_id', $tournament->id)
            ->whereNotNull('user_id')
            ->get()
            ->keyBy('user_id');

        // 2. Tập ID cho từng nhóm nguồn
        // 2a. previous_session: người chơi từ buổi trước cùng chuỗi hoặc cùng chủ kèo
        $previousQuery = MiniTournament::where('id', '!=', $tournament->id)
            ->where('lifecycle_status', '!=', MiniTournament::LIFECYCLE_CANCELLED);

        if ($tournament->recurrence_series_id) {
            $previousQuery->where('recurrence_series_id', $tournament->recurrence_series_id);
        } else {
            $previousQuery->where('created_by', $tournament->created_by);
        }

        $previousTournamentIds = $previousQuery->orderByDesc('start_time')->limit(10)->pluck('id');

        $previousStats = $previousTournamentIds->isNotEmpty()
            ? MiniParticipant::whereIn('mini_tournament_id', $previousTournamentIds)
                ->whereNotNull('user_id')
                ->where('is_confirmed', true)
                ->where('is_guest', false)
                ->select('user_id', DB::raw('COUNT(DISTINCT mini_tournament_id) as played_sessions'))
                ->groupBy('user_id')
                ->pluck('played_sessions', 'user_id')
            : collect();

        $previousUserIds = $previousStats->keys()->map(fn ($v) => (int) $v)->all();

        // 2b. same_club: chỉ khi kèo có club_id
        $sameClubUserIds = $tournament->club_id
            ? ClubMember::where('club_id', $tournament->club_id)
                ->where('membership_status', 'joined')
                ->pluck('user_id')
                ->map(fn ($v) => (int) $v)
                ->all()
            : [];

        // 2c. friends: mutual follows của người đang mở màn hình
        $friendUserIds = DB::table('follows as f1')
            ->join('follows as f2', function ($join) use ($actorId) {
                $join->on('f1.user_id', '=', 'f2.followable_id')
                    ->on('f1.followable_id', '=', 'f2.user_id')
                    ->where('f1.followable_type', User::class)
                    ->where('f2.followable_type', User::class)
                    ->where('f1.user_id', $actorId);
            })
            ->pluck('f1.followable_id')
            ->map(fn ($v) => (int) $v)
            ->all();

        $acquaintanceSet = array_flip(array_unique(array_merge($previousUserIds, $sameClubUserIds, $friendUserIds)));

        // 2d. near_court / search pool
        $courtLat = $tournament->competitionLocation?->latitude ? (float) $tournament->competitionLocation->latitude : null;
        $courtLng = $tournament->competitionLocation?->longitude ? (float) $tournament->competitionLocation->longitude : null;

        $nearCourtQuery = User::where('is_guest', false)
            ->where('id', '!=', $actorId);

        if ($hasSearch) {
            $nearCourtQuery->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        } elseif ($courtLat !== null && $courtLng !== null) {
            // Tính khoảng cách tới sân trước bằng Haversine, xếp gần sân lên đầu rồi mới lấy 200
            $haversineSql = '(6371 * acos(LEAST(1.0, GREATEST(-1.0, cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?)) + sin(radians(?)) * sin(radians(latitude))))))';
            $nearCourtQuery->whereNotNull('latitude')
                ->whereNotNull('longitude')
                ->select('id')
                ->selectRaw("{$haversineSql} as calc_distance_km", [$courtLat, $courtLng, $courtLat])
                ->orderBy('calc_distance_km', 'asc');
        }

        $nearCourtIds = $nearCourtQuery->limit(200)->pluck('id')->map(fn ($v) => (int) $v)->all();

        $allCandidateIds = array_values(array_unique(array_merge(
            $previousUserIds,
            $sameClubUserIds,
            $friendUserIds,
            $nearCourtIds
        )));

        $usersQuery = User::with(['sports.sport', 'sports.scores'])
            ->whereIn('id', $allCandidateIds)
            ->where('is_guest', false)
            ->where('id', '!=', $actorId);

        if ($hasSearch) {
            $usersQuery->where(function ($q) use ($search) {
                $q->where('full_name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        $usersById = $usersQuery->get()->keyBy('id');

        // 3. Rating map cho môn của kèo
        $ratingsByUser = DB::table('user_sport_scores')
            ->join('user_sport', 'user_sport.id', '=', 'user_sport_scores.user_sport_id')
            ->where('user_sport.sport_id', $tournament->sport_id)
            ->where('user_sport_scores.score_type', 'vndupr_score')
            ->whereIn('user_sport.user_id', $usersById->keys()->all())
            ->groupBy('user_sport.user_id')
            ->select('user_sport.user_id', DB::raw('MAX(user_sport_scores.score_value) as score_value'))
            ->pluck('score_value', 'user_id');

        // 4. Conflict map: kèo khác trùng giờ [start_time, end_time]
        $conflictsByUser = [];
        if ($tournament->start_time && $tournament->end_time && $usersById->isNotEmpty()) {
            $overlapping = MiniParticipant::with('miniTournament:id,name,start_time,end_time')
                ->whereIn('user_id', $usersById->keys()->all())
                ->where('is_confirmed', true)
                ->where('mini_tournament_id', '!=', $tournament->id)
                ->whereHas('miniTournament', function ($q) use ($tournament) {
                    $q->where('lifecycle_status', '!=', MiniTournament::LIFECYCLE_CANCELLED)
                        ->where('status', '!=', MiniTournament::STATUS_CANCELLED)
                        ->where('start_time', '<', $tournament->end_time)
                        ->where('end_time', '>', $tournament->start_time);
                })
                ->get();

            foreach ($overlapping as $op) {
                if (!isset($conflictsByUser[$op->user_id]) && $op->miniTournament) {
                    $conflictsByUser[$op->user_id] = [
                        'mini_tournament_id' => $op->miniTournament->id,
                        'name' => $op->miniTournament->name,
                        'start_time' => $op->miniTournament->start_time?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
                        'end_time' => $op->miniTournament->end_time?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
                    ];
                }
            }
        }

        // 5. Xây dựng 4 nhóm theo thứ tự ưu tiên, không trùng user
        $assigned = [];
        $hiddenCount = 0;

        $buildGroupItems = function (array $candidateIds, bool $allowFull) use (
            $usersById,
            $existingParticipants,
            $previousStats,
            $acquaintanceSet,
            $ratingsByUser,
            $conflictsByUser,
            $courtLat,
            $courtLng,
            $minLevel,
            $maxLevel,
            $maxDistanceKm,
            $noConflict,
            $genderFilter,
            $perGroupLimit,
            $page,
            &$assigned,
            &$hiddenCount
        ) {
            $items = [];
            foreach ($candidateIds as $uid) {
                if (isset($assigned[$uid]) || !$usersById->has($uid)) {
                    continue;
                }

                /** @var User $user */
                $user = $usersById->get($uid);
                $distanceKm = $this->calculateDistanceKm($courtLat, $courtLng, $user->latitude, $user->longitude);
                $rating = isset($ratingsByUser[$uid]) ? (float) $ratingsByUser[$uid] : null;
                $conflict = $conflictsByUser[$uid] ?? null;

                // Áp dụng filters (bỏ qua khi có search)
                if ($genderFilter !== null && (int) $user->gender !== $genderFilter) {
                    $hiddenCount++;

                    continue;
                }
                if ($minLevel !== null && $rating !== null && $rating < $minLevel) {
                    $hiddenCount++;

                    continue;
                }
                if ($maxLevel !== null && $rating !== null && $rating > $maxLevel) {
                    $hiddenCount++;

                    continue;
                }
                if ($maxDistanceKm !== null && $distanceKm !== null && $distanceKm > $maxDistanceKm) {
                    $hiddenCount++;

                    continue;
                }
                if ($noConflict && $conflict !== null) {
                    $hiddenCount++;

                    continue;
                }

                $assigned[$uid] = true;

                $existing = $existingParticipants->get($uid);
                $participation = null;
                if ($existing) {
                    if ($existing->is_confirmed || $existing->slot_status === MiniParticipant::SLOT_CONFIRMED) {
                        $participation = 'joined';
                    } elseif ($existing->is_invited || $existing->slot_status === MiniParticipant::SLOT_INVITED) {
                        $participation = 'invited';
                    } else {
                        $participation = 'pending';
                    }
                }

                $userPayload = (new UserListResource($user))->resolve();
                $userPayload['gender'] = $user->gender !== null ? (int) $user->gender : null;
                $userPayload['rating'] = $rating;

                $items[] = [
                    'user' => $userPayload,
                    'rating' => $rating,
                    'distance_km' => $distanceKm,
                    'played_sessions' => (int) ($previousStats[$uid] ?? 0),
                    'is_acquaintance' => isset($acquaintanceSet[$uid]),
                    'participation' => $participation,
                    'conflict' => $conflict,
                ];
            }

            $total = count($items);
            $hasMore = false;
            if (!$allowFull) {
                $offset = ($page - 1) * $perGroupLimit;
                $hasMore = ($offset + $perGroupLimit) < $total;
                $items = array_slice($items, $offset, $perGroupLimit);
            }

            return ['total' => $total, 'page' => $allowFull ? 1 : $page, 'per_page' => $allowFull ? $total : $perGroupLimit, 'has_more' => $hasMore, 'items' => $items];
        };

        $groups = [];

        $prevData = $buildGroupItems($previousUserIds, true);
        if ((!$requestedGroup || $requestedGroup === 'previous_session') && $prevData['total'] > 0) {
            $groups[] = [
                'key' => 'previous_session',
                'title' => 'Buổi trước',
                'total' => $prevData['total'],
                'page' => 1,
                'has_more' => false,
                'items' => $prevData['items'],
            ];
        }

        if ($tournament->club_id) {
            $clubData = $buildGroupItems($sameClubUserIds, false);
            if ((!$requestedGroup || $requestedGroup === 'same_club') && $clubData['total'] > 0) {
                $groups[] = [
                    'key' => 'same_club',
                    'title' => 'Cùng CLB',
                    'total' => $clubData['total'],
                    'page' => $clubData['page'],
                    'has_more' => $clubData['has_more'],
                    'items' => $clubData['items'],
                ];
            }
        }

        $friendsData = $buildGroupItems($friendUserIds, false);
        if ((!$requestedGroup || $requestedGroup === 'friends') && $friendsData['total'] > 0) {
            $groups[] = [
                'key' => 'friends',
                'title' => 'Bạn bè',
                'total' => $friendsData['total'],
                'page' => $friendsData['page'],
                'has_more' => $friendsData['has_more'],
                'items' => $friendsData['items'],
            ];
        }

        $nearData = $buildGroupItems($nearCourtIds, false);
        if ((!$requestedGroup || $requestedGroup === 'near_court') && $nearData['total'] > 0) {
            $groups[] = [
                'key' => 'near_court',
                'title' => 'Gần sân',
                'total' => $nearData['total'],
                'page' => $nearData['page'],
                'has_more' => $nearData['has_more'],
                'items' => $nearData['items'],
            ];
        }

        return ResponseHelper::success([
            'hidden_count' => $hiddenCount,
            'groups' => $groups,
        ], 'Lấy danh sách gợi ý người chơi thành công');
    }

    private function calculateDistanceKm(?float $lat1, ?float $lng1, $lat2, $lng2): ?float
    {
        if ($lat1 === null || $lng1 === null || $lat2 === null || $lng2 === null) {
            return null;
        }

        $earthRadius = 6371;
        $dLat = deg2rad((float) $lat2 - $lat1);
        $dLng = deg2rad((float) $lng2 - $lng1);
        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad((float) $lat2))
            * sin($dLng / 2) * sin($dLng / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return round($earthRadius * $c, 1);
    }
}
