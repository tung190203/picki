<?php

namespace App\Services\Tournament;

use App\Models\Matches;

/**
 * Validate tỉ số từng set và xác định đội thắng cho một trận đấu giải.
 */
class MatchResultValidator
{
    /**
     * Validate toàn bộ set của trận đấu và cập nhật cờ `won_match` cho từng set.
     * Trả về chuỗi thông báo lỗi nếu không hợp lệ, hoặc `null` nếu hợp lệ.
     */
    public function validateAllMatchSets(Matches $match, array $rules): ?string
    {
        $pointsToWinSet = $rules['points_to_win_set'] ?? 11;
        $winningRule = $rules['winning_rule'] ?? 2;
        $maxPoints = (int) ($rules['max_points'] ?? 0);
        $homeTeamId = $match->home_team_id;
        $awayTeamId = $match->away_team_id;

        $sets = $match->results->groupBy('set_number');

        if ($sets->isEmpty()) {
            return 'Trận đấu chưa có kết quả nào';
        }

        foreach ($sets as $setNumber => $setResults) {
            if ($setResults->count() !== 2) {
                return "Set {$setNumber}: Thiếu điểm số của một trong hai đội";
            }

            $teamA = $setResults->firstWhere('team_id', $homeTeamId);
            $teamB = $setResults->firstWhere('team_id', $awayTeamId);

            if (!$teamA || !$teamB) {
                return "Set {$setNumber}: Dữ liệu không hợp lệ";
            }

            $validation = $this->validateMatchSetScore(
                (int) $teamA->score,
                (int) $teamB->score,
                (int) $setNumber,
                (int) $pointsToWinSet,
                (int) $homeTeamId,
                (int) $awayTeamId,
                (int) $winningRule,
                $maxPoints
            );

            if ($validation['error']) {
                return $validation['message'];
            }

            $winnerTeamId = $validation['winner'];
            $teamA->update(['won_match' => ($teamA->team_id == $winnerTeamId)]);
            $teamB->update(['won_match' => ($teamB->team_id == $winnerTeamId)]);
        }

        return null;
    }

    /**
     * Validate tỉ số của 1 set theo luật điểm thắng, điểm tối đa và cách biệt tối thiểu.
     *
     * @return array{error: bool, message?: string, winner?: int}
     */
    public function validateMatchSetScore(
        int $scoreA,
        int $scoreB,
        int $setNumber,
        int $pointsToWinSet,
        int $homeTeamId,
        int $awayTeamId,
        int $winningRule,
        int $maxPoints = 0
    ): array {
        if ($scoreA < 0 || $scoreB < 0) {
            return ['error' => true, 'message' => "Set {$setNumber}: Điểm số không hợp lệ"];
        }

        if ($scoreA === $scoreB) {
            return ['error' => true, 'message' => "Set {$setNumber}: Không được có tỉ số hòa ({$scoreA} - {$scoreB})"];
        }

        $winningScore = max($scoreA, $scoreB);
        if ($winningScore < $pointsToWinSet) {
            return [
                'error' => true,
                'message' => "Set {$setNumber}: Ít nhất 1 đội phải đạt {$pointsToWinSet} điểm (hiện tại: {$scoreA} - {$scoreB})",
            ];
        }

        if ($maxPoints > 0 && $winningScore > $maxPoints) {
            return [
                'error' => true,
                'message' => "Set {$setNumber}: Điểm số không được vượt quá điểm tối đa ({$maxPoints}) (hiện tại: {$scoreA} - {$scoreB})",
            ];
        }

        // Khi chạm điểm trần (cap), cho phép thắng cách biệt 1 điểm ngay cả khi winning_rule = 2
        $effectiveWinningRule = ($maxPoints > 0 && $winningScore === $maxPoints) ? 1 : $winningRule;
        $scoreDiff = abs($scoreA - $scoreB);
        if ($scoreDiff < $effectiveWinningRule) {
            return [
                'error' => true,
                'message' => "Set {$setNumber}: Điểm cách biệt phải lớn hơn hoặc bằng {$winningRule}",
            ];
        }

        return [
            'error' => false,
            'winner' => $scoreA > $scoreB ? $homeTeamId : $awayTeamId,
        ];
    }

    /**
     * Xác định đội thắng trận theo số set thắng; nếu hòa set thì phá bằng tổng điểm.
     * Trả về `null` nếu dữ liệu chưa đủ để quyết định.
     */
    public function resolveWinnerTeamId(Matches $match): ?int
    {
        $teamIds = $match->results->pluck('team_id')->unique()->values()->all();
        if (count($teamIds) < 2) {
            return null;
        }

        $setWins = array_fill_keys($teamIds, 0);
        foreach ($match->results as $r) {
            if ($r->won_match) {
                $setWins[$r->team_id] = ($setWins[$r->team_id] ?? 0) + 1;
            }
        }

        if (array_sum($setWins) === 0) {
            return null;
        }

        $maxWins = max($setWins);
        $tiedTeams = array_keys(array_filter($setWins, fn ($w) => $w === $maxWins));

        if (count($tiedTeams) === 1) {
            return (int) $tiedTeams[0];
        }

        $totals = array_fill_keys($teamIds, 0);
        foreach ($match->results as $r) {
            if (isset($totals[$r->team_id])) {
                $totals[$r->team_id] += (int) $r->score;
            }
        }

        $tieTotals = array_intersect_key($totals, array_flip($tiedTeams));
        $maxPts = max($tieTotals);
        $byPts = array_keys(array_filter($tieTotals, fn ($p) => $p === $maxPts));

        return count($byPts) === 1 ? (int) $byPts[0] : null;
    }
}
