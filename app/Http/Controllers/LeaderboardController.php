<?php

namespace App\Http\Controllers;

use App\Enums\PaymentStatusEnum;
use App\Helpers\ResponseHelper;
use App\Http\Resources\TeamLeaderboardResource;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\Matches;
use App\Models\Participant;
use App\Models\Sport;
use App\Models\Team;
use App\Models\TeamRanking;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Models\User;
use App\Models\UserSportScore;
use App\Services\BadgeService;
use App\Services\LeaderboardQualifierService;
use App\Services\TournamentType\TournamentRankService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;
use Tymon\JWTAuth\Facades\JWTAuth;

class LeaderboardController extends Controller
{
    public function __construct(
        private TournamentRankService $rankService,
    ) {}

    public function index(Request $request, ?int $tournamentId = null)
    {
        $validated = $request->validate([
            'per_page'       => 'sometimes|integer|min:1|max:200',
            'sport_id'       => 'sometimes|integer|exists:sports,id',
            'tournament_id'  => 'sometimes|integer|exists:tournaments,id',
        ]);

        $perPage = $validated['per_page'] ?? 15;
        $tournamentId = $tournamentId ?? ($validated['tournament_id'] ?? null);

        if (!$tournamentId) {
            return ResponseHelper::error('tournament_id là bắt buộc.', 422);
        }

        $sportId = $validated['sport_id'] ?? null;
        if (!$sportId) {
            $sport = Sport::where('slug', 'pickleball')->first();
            if (!$sport) {
                return ResponseHelper::error('Sport không tồn tại.', 404);
            }
            $sportId = $sport->id;
        }

        $tournamentTypeIds = TournamentType::where('tournament_id', $tournamentId)->pluck('id');
        if ($tournamentTypeIds->isEmpty()) {
            return ResponseHelper::success(['leaderboard' => [], 'is_final' => false], 'Không tìm thấy giải đấu.');
        }

        $tournament = Tournament::find($tournamentId);
        $isFinal = $tournament ? $tournament->is_completed : false;
        $hasFee = $tournament && $tournament->has_fee;

        // ✅ Dùng TournamentRankService để lấy rank + label chuẩn theo logic getRank
        $allRankData = [];
        foreach ($tournamentTypeIds as $typeId) {
            $rankData = $this->rankService->rankLabelsByTeam((int) $typeId);
            foreach ($rankData as $teamId => $labelData) {
                if (!isset($allRankData[$teamId])) {
                    $allRankData[$teamId] = $labelData;
                } else {
                    // Team có nhiều hơn 1 type → lấy rank tốt nhất (số nhỏ nhất)
                    if ($labelData['overall_rank'] !== null
                        && ($allRankData[$teamId]['overall_rank'] === null
                            || $labelData['overall_rank'] < $allRankData[$teamId]['overall_rank'])) {
                        $allRankData[$teamId] = $labelData;
                    }
                }
            }
        }

        // ✅ Build leaderboard với rank + rank_label mới
        // Eager-load cả members (user thật) + guestMembers (user ảo qua participant) để
        // team chỉ có guest/user ảo vẫn hiển thị trong leaderboard.
        $rankings = TeamRanking::with(['team.members', 'team.guestMembers.participant'])
            ->whereIn('tournament_type_id', $tournamentTypeIds)
            ->get();

        if ($rankings->isEmpty()) {
            return ResponseHelper::success(['leaderboard' => [], 'is_final' => $isFinal], 'Không có dữ liệu xếp hạng.');
        }

        $teamStats = $this->getTeamStats(
            $rankings->pluck('team_id')->unique(),
            $sportId,
            $tournamentId
        );

        // Preload participant records (cả user thật + guest/ảo qua participant_id)
        $realMemberIds = $rankings
            ->pluck('team.members')
            ->flatten()
            ->pluck('id')
            ->filter()
            ->unique()
            ->values();

        $guestParticipantIds = $rankings
            ->pluck('team.guestMembers')
            ->flatten()
            ->pluck('participant_id')
            ->filter()
            ->unique()
            ->values();

        $participantQuery = Participant::where('tournament_id', $tournamentId)
            ->where(function ($q) use ($realMemberIds, $guestParticipantIds) {
                if ($realMemberIds->isNotEmpty()) {
                    $q->whereIn('user_id', $realMemberIds);
                }
                if ($guestParticipantIds->isNotEmpty()) {
                    $q->orWhereIn('id', $guestParticipantIds);
                }
            });

        if ($hasFee) {
            $participantQuery->where('payment_status', PaymentStatusEnum::CONFIRMED);
        }

        // Key theo user_id cho real members. Guest (user_id null) tra cứp trực tiếp
        // qua quan hệ guestMembers.participant đã eager-load ở trên.
        $participants = $participantQuery->get()->keyBy('user_id');

        $currentUserId = Auth::id();
        $requiredPlayers = max(1, (int) ($tournament?->player_per_team ?? 1));

        $leaderboard = $rankings
            ->groupBy('team_id')
            ->filter(function ($teamRankings, $teamId) use ($teamStats, $allRankData, $requiredPlayers) {
                $team = $teamRankings->first()?->team;
                if (!$team) {
                    return false;
                }
                $memberCount = $team->members->count() + $team->guestMembers->count();
                $totalMatches = (int) ($teamStats[$teamId]['total_matches'] ?? 0);

                return !($memberCount < $requiredPlayers && $totalMatches === 0 && !isset($allRankData[(int) $teamId]));
            })
            ->map(function ($teamRankings, $teamId) use ($teamStats, $participants, $currentUserId, $allRankData) {
                $firstRanking = $teamRankings->first();
                $team = $firstRanking->team;
                $stats = $teamStats[$teamId] ?? ['total_matches' => 0, 'win_rate' => 0, 'total_vndupr' => 0, 'last_round' => null];
                $lastRound = $stats['last_round'] ?? null;

                // ✅ Lấy rank từ service (đã tính chuẩn)
                $rankInfo = $allRankData[(int) $teamId] ?? ['overall_rank' => null, 'rank_label' => null, 'is_champion' => false];
                $rank = $rankInfo['overall_rank'] ?? null;
                $rankLabel = $rankInfo['rank_label'] ?? null;
                $isChampion = (bool) ($rankInfo['is_champion'] ?? false);

                $tournamentTypes = $teamRankings->map(fn($r) => [
                    'id'   => $r->tournamentType->id,
                    'name' => $r->tournamentType->format_label ?? 'N/A',
                ])->values()->all();

                $memberUserIds = $team->members->pluck('id')->toArray();
                $isMyTeam = $currentUserId && in_array($currentUserId, $memberUserIds);

                // User thật (members) — match participant theo user_id
                $realMembers = $team->members->map(function ($m) use ($participants) {
                    $participant = $participants->get($m->id);
                    return [
                        'id'            => $m->id,
                        'full_name'     => $m->full_name,
                        'avatar_url'    => $m->avatar_url,
                        'is_guest'      => false,
                        'participant'   => $participant ? [
                            'id'                  => $participant->id,
                            'is_confirmed'        => (bool) $participant->is_confirmed,
                            'is_guest'            => (bool) $participant->is_guest,
                            'is_pending_confirmation' => (bool) $participant->is_pending_confirmation,
                            'is_absent'           => (bool) $participant->is_absent,
                            'guarantor_user_id'   => $participant->guarantor_user_id,
                            'checked_in_at'       => $participant->checked_in_at?->toIsoString(),
                        ] : null,
                    ];
                });

                // Guest/user ảo (guestMembers) — match participant theo participant_id
                $guestMembers = $team->guestMembers->map(function ($tm) use ($participants) {
                    $p = $tm->participant;
                    if (!$p) return null;
                    return [
                        'id'            => $p->id,
                        'full_name'     => $p->guest_name ?? 'Thành viên ảo',
                        'avatar_url'    => $p->guest_avatar,
                        'is_guest'      => true,
                        'participant'   => [
                            'id'                  => $p->id,
                            'is_confirmed'        => (bool) $p->is_confirmed,
                            'is_guest'            => (bool) $p->is_guest,
                            'is_pending_confirmation' => (bool) $p->is_pending_confirmation,
                            'is_absent'           => (bool) $p->is_absent,
                            'guarantor_user_id'   => $p->guarantor_user_id,
                            'checked_in_at'       => $p->checked_in_at?->toIsoString(),
                        ],
                    ];
                })->filter()->values();

                $members = $realMembers->concat($guestMembers)->values()->all();

                return [
                    'team' => $team,
                    'rank' => $rank,
                    'rank_label' => $rankLabel,
                    'total_matches' => $stats['total_matches'],
                    'win_rate' => $stats['win_rate'],
                    'last_round' => $lastRound,
                    'total_vndupr' => $stats['total_vndupr'],
                    'avatar' => $team->avatar,
                    'members' => $members,
                    'tournament_types' => $tournamentTypes,
                    'is_my_team' => $isMyTeam,
                    'is_champion' => $isChampion,
                ];
            })
            ->sort(function ($a, $b) {
                if ($a['is_champion'] && !$b['is_champion']) {
                    return -1;
                }
                if (!$a['is_champion'] && $b['is_champion']) {
                    return 1;
                }

                $rankA = $a['rank'] ?? 9999;
                $rankB = $b['rank'] ?? 9999;
                if ($rankA !== $rankB) {
                    return $rankA <=> $rankB;
                }

                if (($a['win_rate'] ?? 0) !== ($b['win_rate'] ?? 0)) {
                    return ($b['win_rate'] ?? 0) <=> ($a['win_rate'] ?? 0);
                }
                if (($a['total_matches'] ?? 0) !== ($b['total_matches'] ?? 0)) {
                    return ($b['total_matches'] ?? 0) <=> ($a['total_matches'] ?? 0);
                }
                return $a['team']->id <=> $b['team']->id;
            })
            ->values()
            ->map(function ($item, $index) {
                // ✅ Dùng overall_rank từ service (đã tính chuẩn Olympic convention, đồng hạng = cùng số)
                $finalRank = (int) ($item['rank'] ?? ($index + 1));

                return new TeamLeaderboardResource([
                    'id'            => $item['team']->id,
                    'name'          => $item['team']->name,
                    'avatar'        => $item['avatar'],
                    'total_vndupr' => $item['total_vndupr'],
                    'members'       => $item['members'],
                    'tournament_types' => $item['tournament_types'],
                    'is_my_team'    => $item['is_my_team'],
                ], $finalRank, $item['total_matches'], $item['win_rate'], $item['last_round'], $item['rank_label']);
            })
            ->take($perPage);

        return ResponseHelper::success([
            'leaderboard' => $leaderboard->values(),
            'is_final'   => $isFinal,
        ], 'Lấy dữ liệu leaderboard thành công');
    }

    private function getTeamStats($teamIds, int $sportId, int $tournamentId): array
    {
        $tournamentTypes = TournamentType::where('tournament_id', $tournamentId)
            ->get(['id', 'format'])
            ->keyBy('id');

        $matches = DB::table('matches as m')
            ->join('tournament_types as tt', 'm.tournament_type_id', '=', 'tt.id')
            ->whereIn('tt.tournament_id', [$tournamentId])
            ->whereIn('m.home_team_id', $teamIds)
            ->where('m.status', 'completed')
            ->whereNotNull('m.winner_id')
            ->where(function ($q) {
                $q->whereNull('m.is_third_place')->orWhere('m.is_third_place', false);
            })
            ->select('m.home_team_id as team_id', 'm.winner_id', 'm.round')
            ->unionAll(
                DB::table('matches as m')
                    ->join('tournament_types as tt', 'm.tournament_type_id', '=', 'tt.id')
                    ->whereIn('tt.tournament_id', [$tournamentId])
                    ->whereIn('m.away_team_id', $teamIds)
                    ->where('m.status', 'completed')
                    ->whereNotNull('m.winner_id')
                    ->where(function ($q) {
                        $q->whereNull('m.is_third_place')->orWhere('m.is_third_place', false);
                    })
                    ->select('m.away_team_id as team_id', 'm.winner_id', 'm.round')
            );

        $statsRaw = DB::table(DB::raw("({$matches->toSql()}) as combined"))
            ->mergeBindings($matches)
            ->select('team_id')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN winner_id = team_id THEN 1 ELSE 0 END) as wins')
            ->groupBy('team_id')
            ->get();

        $lastRoundByTeam = $this->resolveLastRoundLabelsByTeam($tournamentTypes, $teamIds);

        $stats = [];
        foreach ($teamIds as $teamId) {
            $row = $statsRaw->first(fn($r) => $r->team_id == $teamId);
            $stats[$teamId] = [
                'total_matches' => (int) ($row->total ?? 0),
                'win_rate'      => $row && $row->total > 0 ? round(($row->wins / $row->total) * 100, 2) : 0,
                'total_vndupr'  => 0,
                'last_round'    => $lastRoundByTeam[(int) $teamId] ?? null,
            ];
        }

        $this->loadVnduprAvg($stats, $teamIds, $sportId, $tournamentId);

        return $stats;
    }

    /**
     * Tính tên vòng cuối cùng (`last_round`) cho từng đội dựa trên format thực tế
     * và số vòng tối đa của từng nhánh (main/sub) thay vì hardcode số round.
     */
    private function resolveLastRoundLabelsByTeam($tournamentTypes, $teamIds): array
    {
        if ($tournamentTypes->isEmpty()) {
            return [];
        }

        $ttIds = $tournamentTypes->keys()->all();
        $teamIdSet = array_flip(collect($teamIds)->map(fn ($id) => (int) $id)->all());

        // Lấy toàn bộ trận (không bye) của giải để biết finalRound thực tế của từng nhánh
        $allMatches = DB::table('matches')
            ->whereIn('tournament_type_id', $ttIds)
            ->where(function ($q) {
                $q->whereNull('is_bye')->orWhere('is_bye', false);
            })
            ->get([
                'tournament_type_id',
                'group_id',
                'bracket_type',
                'round',
                'status',
                'winner_id',
                'is_third_place',
                'home_team_id',
                'away_team_id',
            ]);

        // Tính finalRound cho từng (tournament_type_id, branch)
        $branchFinalRounds = [];
        foreach ($allMatches as $m) {
            $type = $tournamentTypes->get($m->tournament_type_id);
            if (!$type) {
                continue;
            }
            $format = (int) $type->format;
            if ($format === TournamentType::FORMAT_MIXED && $m->group_id !== null) {
                continue;
            }
            if ($format !== TournamentType::FORMAT_ELIMINATION && $format !== TournamentType::FORMAT_MIXED) {
                continue;
            }
            $branch = $m->bracket_type ?: 'main';
            $round = (int) $m->round;
            $current = $branchFinalRounds[$m->tournament_type_id][$branch] ?? 0;
            if ($round > $current) {
                $branchFinalRounds[$m->tournament_type_id][$branch] = $round;
            }
        }

        // Thu thập thông tin vòng cao nhất đã hoàn thành (không tính tranh hạng 3) cho từng đội
        $teamProgress = []; // teamId => ['knockout_main' => [typeId, round], 'knockout_sub' => [...], 'pool' => true, 'round_robin' => true]
        foreach ($allMatches as $m) {
            if ($m->status !== Matches::STATUS_COMPLETED || $m->winner_id === null) {
                continue;
            }
            if ((bool) ($m->is_third_place ?? false)) {
                continue;
            }

            $type = $tournamentTypes->get($m->tournament_type_id);
            if (!$type) {
                continue;
            }
            $format = (int) $type->format;
            $branch = $m->bracket_type ?: 'main';
            $round = (int) $m->round;

            foreach ([(int) $m->home_team_id, (int) $m->away_team_id] as $tid) {
                if (!$tid || !isset($teamIdSet[$tid])) {
                    continue;
                }

                if ($format === TournamentType::FORMAT_ROUND_ROBIN) {
                    $teamProgress[$tid]['round_robin'] = true;
                } elseif ($format === TournamentType::FORMAT_MIXED && $m->group_id !== null) {
                    $teamProgress[$tid]['pool'] = true;
                } elseif ($format === TournamentType::FORMAT_ELIMINATION || $format === TournamentType::FORMAT_MIXED) {
                    $key = $branch === 'main' ? 'knockout_main' : 'knockout_sub';
                    $existing = $teamProgress[$tid][$key] ?? null;
                    if ($existing === null || $round > $existing['round']) {
                        $teamProgress[$tid][$key] = [
                            'type_id' => (int) $m->tournament_type_id,
                            'branch'  => $branch,
                            'round'   => $round,
                        ];
                    }
                }
            }
        }

        $result = [];
        foreach ($teamProgress as $tid => $prog) {
            if (isset($prog['knockout_main'])) {
                $ko = $prog['knockout_main'];
                $finalRound = $branchFinalRounds[$ko['type_id']][$ko['branch']] ?? $ko['round'];
                $result[$tid] = $this->formatKnockoutRoundLabel($finalRound, $ko['round']);
            } elseif (isset($prog['knockout_sub'])) {
                $ko = $prog['knockout_sub'];
                $finalRound = $branchFinalRounds[$ko['type_id']][$ko['branch']] ?? $ko['round'];
                $result[$tid] = $this->formatKnockoutRoundLabel($finalRound, $ko['round']);
            } elseif (!empty($prog['pool'])) {
                $result[$tid] = 'Vòng bảng';
            } elseif (!empty($prog['round_robin'])) {
                $result[$tid] = 'Vòng tròn';
            }
        }

        return $result;
    }

    private function formatKnockoutRoundLabel(int $finalRound, int $round): string
    {
        $distance = $finalRound - $round;
        return match ($distance) {
            0 => 'Chung kết',
            1 => 'Bán kết',
            2 => 'Tứ kết',
            3 => 'Vòng 1/8',
            4 => 'Vòng 1/16',
            default => "Vòng {$round}",
        };
    }    private function loadVnduprAvg(array &$stats, $teamIds, int $sportId, int $tournamentId): void
    {
        if (empty($stats)) return;

        $teams = Team::with(['members.sports' => function ($q) use ($sportId) {
            $q->where('sport_id', $sportId);
        }])->whereIn('id', $teamIds)->get();

        $allMemberIds = $teams->flatMap(fn($t) => $t->members->pluck('id'))->filter()->unique()->values()->all();
        if (empty($allMemberIds)) return;

        // Load guest participants: use estimated_level instead of vndupr_score
        $guestScores = [];
        if (!empty($allMemberIds)) {
            $guestScores = Participant::where('tournament_id', $tournamentId)
                ->whereIn('user_id', $allMemberIds)
                ->where('is_guest', true)
                ->whereNotNull('estimated_level')
                ->get()
                ->keyBy('user_id')
                ->map(fn($p) => (float) $p->estimated_level);
        }

        $allUserSportIds = collect();
        $memberToSports = [];

        foreach ($teams as $team) {
            foreach ($team->members as $member) {
                // Skip guests — they use estimated_level, not UserSportScore
                if ($guestScores->has($member->id)) {
                    continue;
                }
                foreach ($member->sports as $us) {
                    $allUserSportIds->push($us->id);
                    $memberToSports[$member->id][] = $us->id;
                }
            }
        }

        if ($allUserSportIds->isEmpty()) {
            // Only guests in team — use estimated_level totals
            foreach ($teams as $team) {
                if (!isset($stats[$team->id])) continue;
                $teamScores = [];
                foreach ($team->members as $member) {
                    if ($guestScores->has($member->id)) {
                        $teamScores[] = $guestScores->get($member->id);
                    }
                }
                $stats[$team->id]['total_vndupr'] = !empty($teamScores)
                    ? round(array_sum($teamScores), 3) : 0.0;
            }
            return;
        }

        $scoreMap = UserSportScore::whereIn('user_sport_id', $allUserSportIds)
            ->where('score_type', UserSportScore::VNDUPR_SCORE)
            ->get()
            ->groupBy('user_sport_id')
            ->map(fn($col) => $col->sortByDesc('created_at')->first());

        foreach ($teams as $team) {
            $scores = [];
            foreach ($team->members as $member) {
                // Guest: use estimated_level
                if ($guestScores->has($member->id)) {
                    $scores[] = $guestScores->get($member->id);
                    continue;
                }
                // Real user: use vndupr_score from UserSportScore
                $sportIds = $memberToSports[$member->id] ?? [];
                foreach ($sportIds as $usId) {
                    $latest = $scoreMap->get($usId);
                    if ($latest) {
                        $scores[] = (float) $latest->score_value;
                    }
                }
            }
            if (isset($stats[$team->id])) {
                $stats[$team->id]['total_vndupr'] = !empty($scores)
                    ? round(array_sum($scores), 3) : 0.0;
            }
        }
    }

    public function getLeaderboard(Request $request)
    {
        $validated = $request->validate([
            'scope'    => 'required|in:all,club,friend,allClubs,top50,top100',
            'club_id'  => 'required_if:scope,club|integer|exists:clubs,id',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page'     => 'sometimes|integer|min:1',
        ]);

        $scope = $validated['scope'];
        $perPage = $validated['per_page'] ?? 50;
        $page = $validated['page'] ?? 1;

        // Auto-save leaderboard scope preference
        $user = $request->user();
        if (!$user) {
            $token = $request->bearerToken();
            if ($token) {
                try {
                    $user = JWTAuth::parseToken()->authenticate();
                } catch (Throwable $e) {
                    $user = null;
                }
            }
        }
        if ($user) {
            $settings = $user->settings ?? [];
            $needsSave = false;

            if (!isset($settings['leaderboard_scope']) || $settings['leaderboard_scope'] !== $scope) {
                $settings['leaderboard_scope'] = $scope;
                $needsSave = true;
            }

            if ($scope === 'club' && !empty($validated['club_id'])) {
                $savedClubId = $settings['leaderboard_club_id'] ?? null;
                if ($savedClubId !== (string) $validated['club_id']) {
                    $settings['leaderboard_club_id'] = (string) $validated['club_id'];
                    $needsSave = true;
                }
            } elseif ($scope !== 'club' && array_key_exists('leaderboard_club_id', $settings)) {
                unset($settings['leaderboard_club_id']);
                $needsSave = true;
            }

            if ($needsSave) {
                $user->settings = $settings;
                $user->save();
            }
        }

        $sport = Sport::where('slug', 'pickleball')->first();
        $sportId = $sport?->id ?? 1;

        if ($scope === 'all') {
            $leaderboardData = $this->getSystemLeaderboard($sportId, $perPage, $page);

            return ResponseHelper::success([
                'scope'       => $scope,
                'leaderboard' => $leaderboardData['items'],
                'meta'        => [
                    'total'     => $leaderboardData['total'],
                    'per_page'  => $perPage,
                    'page'      => $page,
                    'last_page' => $leaderboardData['last_page'],
                ],
            ], 'Lấy bảng xếp hạng thành công');
        }

        if ($scope === 'top50') {
            $leaderboardData = $this->getSystemLeaderboard($sportId, $perPage, $page);

            return ResponseHelper::success([
                'scope'       => $scope,
                'leaderboard' => $leaderboardData['items'],
                'meta'        => [
                    'total'     => $leaderboardData['total'],
                    'per_page'  => $perPage,
                    'page'      => $page,
                    'last_page' => $leaderboardData['last_page'],
                ],
            ], 'Lấy bảng xếp hạng thành công');
        }

        if ($scope === 'top100') {
            $leaderboardData = $this->getSystemLeaderboard($sportId, $perPage, $page, 100);

            return ResponseHelper::success([
                'scope'       => $scope,
                'leaderboard' => $leaderboardData['items'],
                'meta'        => [
                    'total'     => $leaderboardData['total'],
                    'per_page'  => $perPage,
                    'page'      => $page,
                    'last_page' => $leaderboardData['last_page'],
                ],
            ], 'Lấy bảng xếp hạng thành công');
        }

        if ($scope === 'allClubs') {
            $leaderboardData = $this->getAllClubsLeaderboard($perPage, $page);

            return ResponseHelper::success([
                'scope'       => $scope,
                'leaderboard' => $leaderboardData['items'],
                'meta'        => [
                    'total'     => $leaderboardData['total'],
                    'per_page'  => $perPage,
                    'page'      => $page,
                    'last_page' => $leaderboardData['last_page'],
                ],
            ], 'Lấy bảng xếp hạng club thành công');
        }

        $leaderboardData = match ($scope) {
            'club'   => $this->getClubLeaderboard((int) $validated['club_id'], $sportId, $perPage, $page),
            'friend' => $this->getFriendsLeaderboard($sportId, $perPage, $page),
        };

        return ResponseHelper::success([
            'scope'       => $scope,
            'leaderboard' => $leaderboardData['items'],
            'meta'        => [
                'total'     => $leaderboardData['total'],
                'per_page'  => $perPage,
                'page'      => $page,
                'last_page' => $leaderboardData['last_page'],
            ],
        ], 'Lấy bảng xếp hạng thành công');
    }

    public function getSystemLeaderboard(int $sportId, int $perPage, int $page, int $maxTotal = 50): array
    {
        $excludedEmail = 'vrplus2018@gmail.com';

        // Single source of truth: who is qualified for the leaderboard?
        // User is qualified when: has badge OR qualified match count >= ranking_matches
        // (or legacy fallback on total_matches_has_anchor for matches predating the new column).
        $qualifiedUserIds = app(LeaderboardQualifierService::class)->qualifiedUserIds($sportId);
        if (empty($qualifiedUserIds)) {
            return ['items' => [], 'total' => 0, 'last_page' => 1];
        }

        // OPTIMIZED: Cache the total count for 5 minutes instead of counting every request
        $cacheKey = "leaderboard_total:{$sportId}:" . User::getRankingMatches() . ":{$maxTotal}";
        $total = Cache::remember($cacheKey, 300, function () use ($sportId, $excludedEmail, $maxTotal, $qualifiedUserIds) {
            $scoreSubQuery = UserSportScore::query()
                ->select(
                    'user_sport.user_id',
                    DB::raw('MAX(user_sport_scores.score_value) as vndupr_score')
                )
                ->join('user_sport', 'user_sport.id', '=', 'user_sport_scores.user_sport_id')
                ->where('user_sport.sport_id', $sportId)
                ->where('user_sport_scores.score_type', 'vndupr_score')
                ->groupBy('user_sport.user_id');

            $count = User::query()
                ->joinSub($scoreSubQuery, 'scores', 'scores.user_id', '=', 'users.id')
                ->where('users.email', '!=', $excludedEmail)
                ->whereIn('users.id', $qualifiedUserIds)
                ->count();

            return min($count, $maxTotal);
        });

        // For large offsets (>100), use cursor-based pagination for better performance
        $offset = ($page - 1) * $perPage;

        $scoreSubQuery = UserSportScore::query()
            ->select(
                'user_sport.user_id',
                DB::raw('MAX(user_sport_scores.score_value) as vndupr_score')
            )
            ->join('user_sport', 'user_sport.id', '=', 'user_sport_scores.user_sport_id')
            ->where('user_sport.sport_id', $sportId)
            ->where('user_sport_scores.score_type', 'vndupr_score')
            ->groupBy('user_sport.user_id');

        $baseQuery = User::query()
            ->joinSub($scoreSubQuery, 'scores', 'scores.user_id', '=', 'users.id')
            ->where('users.email', '!=', $excludedEmail)
            ->whereIn('users.id', $qualifiedUserIds)
            ->select(
                'users.id',
                'scores.vndupr_score'
            )
            ->with(['clubs:id,name', 'userBadges.badge'])
            ->orderByDesc('scores.vndupr_score');

        // Use ROW_NUMBER() for ranking - more efficient than offset for large datasets
        // Cap limit to not exceed maxTotal
        $effectiveLimit = min($perPage, max(0, $maxTotal - $offset));

        $leaderboard = $baseQuery
            ->addSelect(
                'users.full_name',
                'users.visibility',
                'users.avatar_url',
                DB::raw('ROW_NUMBER() OVER (ORDER BY scores.vndupr_score DESC) as rank')
            )
            ->offset($offset)
            ->limit($effectiveLimit)
            ->get();

        $userIds = $leaderboard->pluck('id')->toArray();
        $weeklyChanges = User::getBatchWeeklyChanges($userIds, $sportId);

        $items = $leaderboard->map(function ($user) use ($weeklyChanges) {
            $badgesData = $this->formatUserBadges($user->userBadges->all());
            return [
                'id'           => $user->id,
                'full_name'    => $user->full_name,
                'visibility'   => $user->visibility,
                'avatar_url'   => $user->avatar_url,
                'rank'         => (int) $user->rank,
                'vndupr_score' => round((float) $user->vndupr_score, 3),
                'weekly_change' => $weeklyChanges[$user->id] ?? null,
                'clubs'        => $user->clubs->map(fn($c) => ['id' => $c->id, 'name' => $c->name]),
                'badges'       => $badgesData['badges'],
                'primary_badge' => $badgesData['primary_badge'],
            ];
        });

        return [
            'items'     => $items,
            'total'     => $total,
            'last_page' => (int) ceil($total / $perPage),
        ];
    }

    private function getClubLeaderboard(int $clubId, int $sportId, int $perPage, int $page): array
    {
        $club = Club::findOrFail($clubId);
        $memberIds = $club->joinedMembers()->pluck('user_id')->filter()->unique();

        if ($memberIds->isEmpty()) {
            return ['items' => [], 'total' => 0, 'last_page' => 1];
        }

        $scoreSubQuery = UserSportScore::query()
            ->select(
                'user_sport.user_id',
                DB::raw('MAX(user_sport_scores.score_value) as vndupr_score')
            )
            ->join('user_sport', 'user_sport.id', '=', 'user_sport_scores.user_sport_id')
            ->where('user_sport.sport_id', $sportId)
            ->where('user_sport_scores.score_type', 'vndupr_score')
            ->whereIn('user_sport.user_id', $memberIds)
            ->groupBy('user_sport.user_id');

        $baseQuery = User::query()
            ->joinSub($scoreSubQuery, 'scores', function ($join) {
                $join->on('scores.user_id', '=', 'users.id');
            })
            ->with(['clubs:id,name', 'userBadges.badge'])
            ->select(
                'users.id',
                'users.full_name',
                'users.visibility',
                'users.avatar_url',
                'scores.vndupr_score'
            )
            ->orderByDesc('scores.vndupr_score');

        $total = $baseQuery->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $leaderboard = $baseQuery->offset($offset)->limit($perPage)->get();

        $userIds = $leaderboard->pluck('id')->toArray();
        $weeklyChanges = User::getBatchWeeklyChanges($userIds, $sportId);

        $items = $leaderboard->map(function ($user, $index) use ($page, $perPage, $weeklyChanges) {
            $badgesData = $this->formatUserBadges($user->userBadges->all());
            return [
                'id'         => $user->id,
                'full_name'  => $user->full_name,
                'visibility' => $user->visibility,
                'avatar_url'  => $user->avatar_url,
                'rank'       => ($page - 1) * $perPage + $index + 1,
                'vndupr_score' => round((float) $user->vndupr_score, 3),
                'weekly_change' => $weeklyChanges[$user->id] ?? null,
                'clubs'      => $user->clubs->map(fn($c) => ['id' => $c->id, 'name' => $c->name]),
                'badges'     => $badgesData['badges'],
                'primary_badge' => $badgesData['primary_badge'],
            ];
        });

        return [
            'items'    => $items,
            'total'    => $total,
            'last_page' => $lastPage,
        ];
    }

    private function getFriendsLeaderboard(int $sportId, int $perPage, int $page): array
    {
        $user = auth()->user();
        if (!$user) {
            return ['items' => [], 'total' => 0, 'last_page' => 1];
        }
        /** @var \App\Models\User $user */
        $friendIds = $user->friends()->pluck('users.id');
        if ($friendIds->isEmpty()) {
            return ['items' => [], 'total' => 0, 'last_page' => 1];
        }

        $scoreSubQuery = UserSportScore::query()
            ->select(
                'user_sport.user_id',
                DB::raw('MAX(user_sport_scores.score_value) as vndupr_score')
            )
            ->join('user_sport', 'user_sport.id', '=', 'user_sport_scores.user_sport_id')
            ->where('user_sport.sport_id', $sportId)
            ->where('user_sport_scores.score_type', 'vndupr_score')
            ->whereIn('user_sport.user_id', $friendIds)
            ->groupBy('user_sport.user_id');

        $baseQuery = User::query()
            ->joinSub($scoreSubQuery, 'scores', function ($join) {
                $join->on('scores.user_id', '=', 'users.id');
            })
            ->whereIn('users.id', $friendIds)
            ->with(['clubs:id,name', 'userBadges.badge'])
            ->select(
                'users.id',
                'users.full_name',
                'users.visibility',
                'users.avatar_url',
                'scores.vndupr_score'
            )
            ->orderByDesc('scores.vndupr_score');

        $total = $baseQuery->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;

        $leaderboard = $baseQuery->offset($offset)->limit($perPage)->get();

        $userIds = $leaderboard->pluck('id')->toArray();
        $weeklyChanges = User::getBatchWeeklyChanges($userIds, $sportId);

        $items = $leaderboard->map(function ($user, $index) use ($page, $perPage, $weeklyChanges) {
            $badgesData = $this->formatUserBadges($user->userBadges->all());
            return [
                'id'         => $user->id,
                'full_name'  => $user->full_name,
                'visibility' => $user->visibility,
                'avatar_url'  => $user->avatar_url,
                'rank'       => ($page - 1) * $perPage + $index + 1,
                'vndupr_score' => round((float) $user->vndupr_score, 3),
                'weekly_change' => $weeklyChanges[$user->id] ?? null,
                'clubs'      => $user->clubs->map(fn($c) => ['id' => $c->id, 'name' => $c->name]),
                'badges'     => $badgesData['badges'],
                'primary_badge' => $badgesData['primary_badge'],
            ];
        });

        return [
            'items'    => $items,
            'total'    => $total,
            'last_page' => $lastPage,
        ];
    }

    private function getAllClubsLeaderboard(int $perPage, int $page): array
    {
        // Pre-load all club members with their vndupr scores in single queries to avoid N+1.
        // withCount('virtualMembers') để quantity_members cộng cả thành viên ảo.
        $clubs = Club::allClubs()
            ->with(['members.user'])
            ->withCount('guestProfiles')
            ->get();

        // Batch load vndupr scores for all users in all clubs
        $allMemberUserIds = $clubs->flatMap(fn($club) =>
            $club->members->pluck('user_id')
        )->filter()->unique()->values()->toArray();

        $userMaxScores = [];
        if (!empty($allMemberUserIds)) {
            $userScores = DB::table('user_sport_scores as uss')
                ->join('user_sport as us', 'uss.user_sport_id', '=', 'us.id')
                ->whereIn('us.user_id', $allMemberUserIds)
                ->where('uss.score_type', 'vndupr_score')
                ->select('us.user_id', DB::raw('MAX(uss.score_value) as max_score'))
                ->groupBy('us.user_id')
                ->get()
                ->keyBy('user_id');

            foreach ($userScores as $userId => $score) {
                $userMaxScores[(int) $userId] = (float) $score->max_score;
            }
        }

        // Calculate max score per club using pre-loaded data
        $clubs = $clubs->map(function ($club) use ($userMaxScores) {
            $maxScore = $club->members
                ->map(fn($m) => $userMaxScores[$m->user_id] ?? null)
                ->filter()
                ->max();
            $club->max_score = (float) ($maxScore ?? 0);
            return $club;
        })->sortByDesc('max_score');

        $total = $clubs->count();
        $offset = ($page - 1) * $perPage;
        $paginated = $clubs->slice($offset, $perPage)->values();

        $items = $paginated->map(function ($club, $index) use ($page, $perPage) {
            return [
                'id'               => $club->id,
                'name'             => $club->name,
                'logo_url'         => $club->logo_url,
                'is_verified'      => (bool) $club->is_verified,
                'quantity_members' => $club->members->count() + (int) ($club->virtual_members_count ?? 0),
                'max_score'        => $club->max_score,
                'rank'             => ($page - 1) * $perPage + $index + 1,
            ];
        });

        return [
            'items'     => $items,
            'total'     => $total,
            'last_page' => (int) ceil($total / $perPage),
        ];
    }

    /**
     * Format badges data from userBadges relationship for Leaderboard display.
     * Mở toàn bộ huy hiệu (không còn giới hạn 4 loại như trước).
     * primary_badge được lấy từ huy hiệu người dùng chọn khoe lên avatar (is_avatar = true).
     * Nếu không chọn thì primary_badge = null.
     *
     * @return array{badges: array, featured_badges: array, primary_badge: array|null}
     */
    private function formatUserBadges(array $userBadges): array
    {
        if (empty($userBadges)) {
            return [
                'badges' => [],
                'featured_badges' => [],
                'primary_badge' => null,
            ];
        }

        $validUserBadges = array_values(array_filter($userBadges, function ($userBadge) {
            return (bool) $userBadge?->badge;
        }));

        if (empty($validUserBadges)) {
            return [
                'badges' => [],
                'featured_badges' => [],
                'primary_badge' => null,
            ];
        }

        usort($validUserBadges, function ($a, $b) {
            $pA = (int) ($a->badge->priority ?? 0);
            $pB = (int) ($b->badge->priority ?? 0);
            return $pB <=> $pA;
        });

        $badges = array_map(fn ($userBadge) => [
            'name' => $userBadge->badge->name,
            'type' => $userBadge->badge->code,
            'icon_url' => $userBadge->badge->icon_url,
        ], $validUserBadges);

        $badgeService = app(BadgeService::class);

        $featuredBadges = $badgeService->sortFeaturedUserBadges($validUserBadges)->map(fn ($userBadge) => [
            'name' => $userBadge->badge->name,
            'type' => $userBadge->badge->code,
            'icon_url' => $userBadge->badge->icon_url,
        ])->values()->all();

        $primaryBadge = $badgeService->resolvePrimaryBadge($validUserBadges);

        return [
            'badges' => $badges,
            'featured_badges' => $featuredBadges,
            'primary_badge' => $primaryBadge,
        ];
    }
}