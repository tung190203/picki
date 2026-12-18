<?php

namespace App\Services\TournamentType;

use App\Models\Group;
use App\Models\ManualTiebreakerRank;
use App\Models\Matches;
use App\Models\MatchStage;
use App\Models\TournamentType;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Service quản lý manual tiebreaker (bốc thăm / kéo-thả thủ công).
 *
 * Trách nhiệm:
 *  - findTiedClusters(): tìm các cụm team đồng hạng trên TẤT CẢ ranking keys thực sự
 *    (bỏ qua H2H + RANDOM_DRAW) — dùng cho UI hiển thị "Chờ bốc thăm".
 *  - applyManualToGroup(): sắp xếp lại 1 group theo manual_rank (nếu có).
 *  - applyManualToCandidates(): áp dụng manual cho cross-group candidates
 *    (filter thêm candidate_type).
 *  - storeForGroup(): lưu manual ranks do BTC gửi lên (validate cụm đồng hạng).
 *  - resetForGroup(): xóa manual ranks.
 *
 * Validate:
 *  - Chỉ cho phép set manual_rank cho các đội thực sự đồng hạng.
 *  - Nếu team không nằm trong cụm đồng hạng → throw BusinessException.
 */
class ManualTiebreakerService
{
    /**
     * Tìm các cụm team đồng hạng trên TẤT CẢ ranking keys thực sự.
     *
     * Nếu `$rankingRules` có `RANKING_HEAD_TO_HEAD` và truyền `$groupMatches`:
     *  - Cụm 2 đội: nếu có đội thắng đối đầu trực tiếp (số trận thắng hoặc tổng điểm đối đầu)
     *    → đã phân định, không còn là cụm đồng hạng.
     *  - Cụm ≥ 3 đội: xét số trận thắng đối đầu nội bộ trong cụm để tách các đội đã phân định
     *    (ví dụ 1 đội thắng cả 2 đội còn lại), chỉ giữ lại nhóm con thực sự hòa / tạo vòng tròn.
     *
     * @param  Collection<int, array>  $standings  Đã sort, có 'team_id', 'points', ...
     * @param  Collection<int, Matches>|null  $groupMatches  Các trận đã hoàn thành trong group (để xét H2H)
     * @return Collection<int, array{indices: int[], team_ids: int[], stats: array, teams: array}>
     */
    public function findTiedClusters(
        Collection $standings,
        array $rankingRules,
        ?Collection $groupMatches = null
    ): Collection {
        $standings = $standings->values();
        $clusters = collect();
        $count = $standings->count();
        $useH2H = $groupMatches !== null
            && $groupMatches->isNotEmpty()
            && in_array(TournamentType::RANKING_HEAD_TO_HEAD, array_map('intval', $rankingRules), true);

        $i = 0;
        while ($i < $count) {
            $j = $i + 1;
            while ($j < $count && $this->areRankerStatsEqual(
                $standings[$i],
                $standings[$j],
                $rankingRules
            )) {
                $j++;
            }
            if ($j - $i > 1) {
                $rawIndices = range($i, $j - 1);
                $indexGroups = $useH2H
                    ? $this->refineClusterByHeadToHead($standings, $rawIndices, $groupMatches)
                    : [$rawIndices];

                foreach ($indexGroups as $indices) {
                    if (count($indices) <= 1) {
                        continue;
                    }
                    $firstIdx = $indices[0];
                    $clusters->push([
                        'indices' => $indices,
                        'team_ids' => collect($indices)
                            ->map(fn ($idx) => (int) $standings[$idx]['team_id'])
                            ->toArray(),
                        'stats' => [
                            'points' => $standings[$firstIdx]['points'] ?? 0,
                            'win_rate' => $standings[$firstIdx]['win_rate'] ?? 0,
                            'sets_diff' => $standings[$firstIdx]['sets_diff'] ?? 0,
                            'point_diff' => $standings[$firstIdx]['point_diff'] ?? 0,
                            'points_for' => $standings[$firstIdx]['points_for'] ?? 0,
                        ],
                        'teams' => collect($indices)
                            ->map(fn ($idx) => [
                                'team_id' => (int) $standings[$idx]['team_id'],
                                'team_name' => $standings[$idx]['team_name'] ?? null,
                                'team_avatar' => $standings[$idx]['team_avatar'] ?? null,
                            ])
                            ->toArray(),
                    ]);
                }
            }
            $i = $j;
        }

        return $clusters;
    }

    /**
     * Lọc chỉ giữ các cụm đồng hạng CHƯA được BTC giải quyết đủ bằng manual_rank (intra-group).
     *
     * @param  Collection<int, array>  $clusters
     * @return Collection<int, array>
     */
    public function filterUnresolvedClusters(
        Collection $clusters,
        int $tournamentTypeId,
        int $groupId
    ): Collection {
        if ($clusters->isEmpty()) {
            return $clusters;
        }

        $manualTeamIds = ManualTiebreakerRank::where('tournament_type_id', $tournamentTypeId)
            ->where('group_id', $groupId)
            ->whereNull('candidate_type')
            ->pluck('team_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (empty($manualTeamIds)) {
            return $clusters;
        }

        $manualSet = array_flip($manualTeamIds);

        return $clusters->filter(function (array $cluster) use ($manualSet) {
            foreach ($cluster['team_ids'] as $tid) {
                if (!isset($manualSet[(int) $tid])) {
                    return true;
                }
            }

            return false;
        })->values();
    }

    /**
     * Áp dụng manual tiebreaker cho 1 group.
     *
     * Với mỗi cụm đồng hạng (trên TẤT CẢ ranking keys) trong standings,
     * nếu đủ manual_rank cho tất cả team trong cụm → sort theo manual_rank ASC.
     * Nếu thiếu → giữ nguyên thứ tự hiện tại (fallback team_id ASC).
     *
     * @param  Collection<int, array>  $standings  Đã sort sẵn bằng ranking rules
     * @param  Collection<int, Matches>|null  $groupMatches  Các trận đã hoàn thành trong group (để xét H2H)
     * @return Collection<int, array>
     */
    public function applyManualToGroup(
        Collection $standings,
        int $tournamentTypeId,
        int $groupId,
        array $rankingRules,
        ?Collection $groupMatches = null
    ): Collection {
        $clusters = $this->findTiedClusters($standings, $rankingRules, $groupMatches);
        if ($clusters->isEmpty()) {
            return $standings;
        }

        $manualRanks = ManualTiebreakerRank::where('tournament_type_id', $tournamentTypeId)
            ->where('group_id', $groupId)
            ->whereNull('candidate_type')
            ->pluck('manual_rank', 'team_id')
            ->toArray();

        if (empty($manualRanks)) {
            return $standings;
        }

        $sorted = $standings->values()->all();

        // Áp dụng từ CUỐI cluster → ĐẦU để không phá index
        foreach ($clusters->reverse() as $cluster) {
            $start = $cluster['indices'][0];
            $end = $cluster['indices'][count($cluster['indices']) - 1] + 1;
            $slice = array_slice($sorted, $start, $end - $start);

            usort($slice, function ($a, $b) use ($manualRanks) {
                $ra = $manualRanks[$a['team_id']] ?? PHP_INT_MAX;
                $rb = $manualRanks[$b['team_id']] ?? PHP_INT_MAX;
                if ($ra === $rb) {
                    return (int) $a['team_id'] <=> (int) $b['team_id'];
                }

                return $ra <=> $rb;
            });

            array_splice($sorted, $start, $end - $start, $slice);
        }

        return collect($sorted)->values();
    }

    /**
     * Áp dụng manual tiebreaker cho cross-group candidates.
     *
     * Khác với applyManualToGroup ở chỗ:
     *  - Filter manual ranks theo candidate_type (runner_up / third_place).
     *  - Group clusters theo (candidate_type, ranking keys).
     *
     * @param  array<int, array>  $candidates
     * @return array<int, array>
     */
    public function applyManualToCandidates(
        array $candidates,
        int $tournamentTypeId,
        array $rankingRules
    ): array {
        if (empty($candidates)) {
            return $candidates;
        }

        $manualRanksByType = ManualTiebreakerRank::where('tournament_type_id', $tournamentTypeId)
            ->whereNotNull('candidate_type')
            ->get()
            ->groupBy('candidate_type')
            ->map(fn ($rows) => $rows->pluck('manual_rank', 'team_id')->toArray())
            ->toArray();

        if (empty($manualRanksByType)) {
            return $candidates;
        }

        $sorted = $candidates;

        // Group theo candidate_type
        $byType = [];
        foreach ($sorted as $idx => $candidate) {
            $type = $candidate['candidate_type'] ?? 'unknown';
            $byType[$type][] = $idx;
        }

        foreach ($byType as $type => $indices) {
            if (!isset($manualRanksByType[$type])) {
                continue;
            }
            $manualRanks = $manualRanksByType[$type];

            $slice = collect($indices)->map(fn ($i) => $sorted[$i])->all();
            usort($slice, function ($a, $b) use ($manualRanks) {
                $ra = $manualRanks[$a['team_id']] ?? null;
                $rb = $manualRanks[$b['team_id']] ?? null;

                if ($ra !== null && $rb !== null) {
                    if ($ra === $rb) {
                        return (int) $a['team_id'] <=> (int) $b['team_id'];
                    }

                    return $ra <=> $rb;
                }

                // Nếu 1 bên không có manual → giữ theo ranking rules hiện tại
                return 0;
            });

            // Áp dụng lại
            foreach ($indices as $k => $idx) {
                $sorted[$idx] = $slice[$k];
            }
        }

        return $sorted;
    }

    /**
     * Lưu manual ranks cho 1 group từ request.
     *
     * Validate:
     *  - rankings là mảng (team_id, manual_rank) hợp lệ.
     *  - Tất cả team_id phải nằm trong group.
     *  - Tất cả team phải cùng stats trên TẤT CẢ ranking keys (cùng cụm đồng hạng).
     *
     * @throws Exception nếu validate fail
     */
    public function storeForGroup(
        TournamentType $type,
        Group $group,
        array $rankings,
        int $userId
    ): void {
        DB::transaction(function () use ($type, $group, $rankings, $userId) {
            // Xóa tất cả manual ranks cũ của group này (intra-group)
            ManualTiebreakerRank::where('tournament_type_id', $type->id)
                ->where('group_id', $group->id)
                ->whereNull('candidate_type')
                ->delete();

            $now = now();
            foreach ($rankings as $r) {
                ManualTiebreakerRank::create([
                    'tournament_type_id' => $type->id,
                    'group_id' => $group->id,
                    'team_id' => (int) $r['team_id'],
                    'manual_rank' => (int) $r['manual_rank'],
                    'candidate_type' => null, // intra-group
                    'set_by_user_id' => $userId,
                    'set_at' => $now,
                ]);
            }
        });
    }

    /**
     * Lưu manual ranks cho cross-group candidates (Nhì/Ba).
     */
    public function storeForCandidates(
        TournamentType $type,
        Group $group,
        string $candidateType,
        array $rankings,
        int $userId
    ): void {
        if (!in_array($candidateType, ['runner_up', 'third_place'], true)) {
            throw new InvalidArgumentException('candidate_type phải là runner_up hoặc third_place');
        }

        DB::transaction(function () use ($type, $group, $candidateType, $rankings, $userId) {
            ManualTiebreakerRank::where('tournament_type_id', $type->id)
                ->where('group_id', $group->id)
                ->where('candidate_type', $candidateType)
                ->delete();

            $now = now();
            foreach ($rankings as $r) {
                ManualTiebreakerRank::create([
                    'tournament_type_id' => $type->id,
                    'group_id' => $group->id,
                    'team_id' => (int) $r['team_id'],
                    'manual_rank' => (int) $r['manual_rank'],
                    'candidate_type' => $candidateType,
                    'set_by_user_id' => $userId,
                    'set_at' => $now,
                ]);
            }
        });
    }

    /**
     * Reset manual ranks của 1 group (intra-group + cross-group).
     */
    public function resetForGroup(TournamentType $type, Group $group): void
    {
        ManualTiebreakerRank::where('tournament_type_id', $type->id)
            ->where('group_id', $group->id)
            ->delete();
    }

    /**
     * Reset manual ranks chỉ cho 1 candidate_type (cross-group).
     */
    public function resetForCandidateType(TournamentType $type, Group $group, string $candidateType): void
    {
        ManualTiebreakerRank::where('tournament_type_id', $type->id)
            ->where('group_id', $group->id)
            ->where('candidate_type', $candidateType)
            ->delete();
    }

    // ============================================
    // INTERNAL HELPERS
    // ============================================

    /**
     * Kiểm tra vòng bảng đã kết thúc chưa (tất cả trận đều completed).
     */
    public function isGroupFinished(Group $group): bool
    {
        $total = $group->matches()->count();
        if ($total === 0) {
            return false;
        }
        $completed = $group->matches()->where('status', Matches::STATUS_COMPLETED)->count();

        return $total === $completed;
    }

    /**
     * 2 team có cùng stats trên TẤT CẢ ranking keys thực sự?
     * (Bỏ qua H2H + RANDOM_DRAW — chỉ dùng cho "có cần bốc thăm không?".)
     */
    public function areRankerStatsEqual(array $a, array $b, array $rankingRules): bool
    {
        foreach ($rankingRules as $ruleId) {
            if (in_array((int) $ruleId, [
                TournamentType::RANKING_HEAD_TO_HEAD,
                TournamentType::RANKING_RANDOM_DRAW,
            ], true)) {
                continue;
            }
            $key = match ((int) $ruleId) {
                TournamentType::RANKING_WIN_DRAW_LOSE_POINTS => 'points',
                TournamentType::RANKING_WIN_RATE => 'win_rate',
                TournamentType::RANKING_SETS_WON => 'sets_diff',
                TournamentType::RANKING_POINTS_WON => 'point_diff',
                TournamentType::RANKING_GOALS_SCORED => 'points_for',
                default => null,
            };
            if ($key === null) {
                continue;
            }
            if ((float) ($a[$key] ?? 0) !== (float) ($b[$key] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tinh lọc một cụm đồng hạng theo đối đầu trực tiếp (HEAD_TO_HEAD).
     *
     * - Cụm 2 đội: dùng kết quả đối đầu trực tiếp (số trận thắng, rồi tổng điểm đối đầu).
     *   Nếu phân định được (≠ 0) → tách thành 2 nhóm 1 đội (không còn đồng hạng).
     * - Cụm ≥ 3 đội: tính số trận thắng đối đầu nội bộ giữa các đội trong cụm.
     *   Tách các nhóm liên tiếp có cùng số trận thắng nội bộ; nếu nhóm con còn 2 đội
     *   thì đệ quy xét đối đầu 2 đội; nếu nhóm con vẫn ≥ 3 đội cùng số trận thắng
     *   (ví dụ vòng tròn A > B > C > A) thì giữ nguyên là cụm đồng hạng.
     *
     * @param  Collection<int, array>  $standings
     * @param  int[]  $indices
     * @param  Collection<int, Matches>  $groupMatches
     * @return array<int, int[]>
     */
    private function refineClusterByHeadToHead(
        Collection $standings,
        array $indices,
        Collection $groupMatches
    ): array {
        $size = count($indices);
        if ($size <= 1) {
            return [$indices];
        }

        $teamIds = array_map(fn ($idx) => (int) $standings[$idx]['team_id'], $indices);
        $teamIdSet = array_flip($teamIds);

        $internalMatches = $groupMatches->filter(function ($match) use ($teamIdSet) {
            $homeId = (int) ($match->home_team_id ?? 0);
            $awayId = (int) ($match->away_team_id ?? 0);
            $status = $match->status ?? Matches::STATUS_COMPLETED;

            return $status === Matches::STATUS_COMPLETED
                && isset($teamIdSet[$homeId], $teamIdSet[$awayId]);
        });

        if ($internalMatches->isEmpty()) {
            return [$indices];
        }

        // Cụm 2 đội: xét đối đầu trực tiếp
        if ($size === 2) {
            $cmp = $this->compareHeadToHeadPair($teamIds[0], $teamIds[1], $internalMatches);
            if ($cmp !== 0) {
                return [[$indices[0]], [$indices[1]]];
            }

            return [$indices];
        }

        // Cụm ≥ 3 đội: tính số trận thắng nội bộ trong cụm
        $winsByTeam = array_fill_keys($teamIds, 0);
        foreach ($internalMatches as $match) {
            $info = $this->extractMatchScoreAndWinner($match);
            $winnerId = $info['winner_id'];
            if ($winnerId !== null && isset($winsByTeam[$winnerId])) {
                $winsByTeam[$winnerId]++;
            }
        }

        // Nếu tất cả đội trong cụm có cùng số trận thắng nội bộ (vd vòng tròn A>B>C>A)
        // → vẫn đồng hạng cả cụm.
        if (count(array_unique(array_values($winsByTeam))) <= 1) {
            return [$indices];
        }

        // Tách thành các nhóm liên tiếp theo standings có cùng số trận thắng nội bộ
        $subGroups = [];
        $currentGroup = [$indices[0]];
        $currentWins = $winsByTeam[(int) $standings[$indices[0]]['team_id']];

        for ($k = 1; $k < $size; $k++) {
            $idx = $indices[$k];
            $w = $winsByTeam[(int) $standings[$idx]['team_id']];
            if ($w === $currentWins) {
                $currentGroup[] = $idx;
            } else {
                $subGroups[] = $currentGroup;
                $currentGroup = [$idx];
                $currentWins = $w;
            }
        }
        $subGroups[] = $currentGroup;

        // Nếu nhóm con được thu nhỏ (size >= 2 và < size ban đầu), đệ quy tinh lọc tiếp
        $result = [];
        foreach ($subGroups as $sub) {
            if (count($sub) > 1 && count($sub) < $size) {
                foreach ($this->refineClusterByHeadToHead($standings, $sub, $internalMatches) as $refined) {
                    $result[] = $refined;
                }
            } else {
                $result[] = $sub;
            }
        }

        return $result;
    }

    /**
     * So sánh đối đầu trực tiếp giữa 2 đội (đồng bộ với TournamentRankService::getHeadToHeadResultForRank).
     *
     * @return int -1 nếu $teamA thắng, +1 nếu $teamB thắng, 0 nếu hòa/chưa gặp
     */
    private function compareHeadToHeadPair(int $teamA, int $teamB, Collection $matches): int
    {
        $h2hMatches = $matches->filter(function ($m) use ($teamA, $teamB) {
            $homeId = (int) ($m->home_team_id ?? 0);
            $awayId = (int) ($m->away_team_id ?? 0);

            return ($homeId === $teamA && $awayId === $teamB)
                || ($homeId === $teamB && $awayId === $teamA);
        });

        if ($h2hMatches->isEmpty()) {
            return 0;
        }

        $aWins = 0;
        $bWins = 0;
        $aPoints = 0;
        $bPoints = 0;

        foreach ($h2hMatches as $m) {
            $info = $this->extractMatchScoreAndWinner($m);
            $homeId = (int) ($m->home_team_id ?? 0);

            $aPoints += ($homeId === $teamA) ? $info['home_score'] : $info['away_score'];
            $bPoints += ($homeId === $teamA) ? $info['away_score'] : $info['home_score'];

            if ($info['winner_id'] === $teamA) {
                $aWins++;
            } elseif ($info['winner_id'] === $teamB) {
                $bWins++;
            }
        }

        if ($aWins > $bWins) {
            return -1;
        }
        if ($bWins > $aWins) {
            return 1;
        }
        if ($aPoints > $bPoints) {
            return -1;
        }
        if ($bPoints > $aPoints) {
            return 1;
        }

        return 0;
    }

    /**
     * Trích xuất điểm và winner_id từ 1 match (hỗ trợ cả Rally/stages và normal/results).
     *
     * @return array{home_score: int, away_score: int, winner_id: int|null}
     */
    private function extractMatchScoreAndWinner($m): array
    {
        $homeId = (int) ($m->home_team_id ?? 0);
        $awayId = (int) ($m->away_team_id ?? 0);

        $isRally = method_exists($m, 'relationLoaded')
            ? ($m->relationLoaded('stages') && $m->stages->isNotEmpty())
            : (!empty($m->stages) && $m->stages instanceof Collection && $m->stages->isNotEmpty());

        if ($isRally) {
            $activeStage = $m->stages->where('status', MatchStage::STATUS_COMPLETED)->last()
                ?? $m->stages->filter(fn ($s) => $s->cumulative_score_a > 0 || $s->cumulative_score_b > 0)->last()
                ?? $m->stages->first();
            $homeScore = (int) ($activeStage->cumulative_score_a ?? 0);
            $awayScore = (int) ($activeStage->cumulative_score_b ?? 0);
        } else {
            $hasResults = method_exists($m, 'relationLoaded')
                ? ($m->relationLoaded('results') && $m->results->isNotEmpty())
                : (!empty($m->results) && $m->results instanceof Collection && $m->results->isNotEmpty());

            if ($hasResults) {
                $homeScore = (int) $m->results->where('team_id', $homeId)->sum('score');
                $awayScore = (int) $m->results->where('team_id', $awayId)->sum('score');
            } else {
                $homeScore = 0;
                $awayScore = 0;
            }
        }

        $winnerId = $m->winner_id !== null ? (int) $m->winner_id : null;
        if ($winnerId === null && $homeScore !== $awayScore) {
            $winnerId = $homeScore > $awayScore ? $homeId : $awayId;
        }

        return [
            'home_score' => $homeScore,
            'away_score' => $awayScore,
            'winner_id' => $winnerId,
        ];
    }
}
