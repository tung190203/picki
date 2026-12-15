<?php

namespace App\Services\Dispatch;

use App\Models\DispatchSession;
use Carbon\Carbon;

/**
 * Thuật toán mô phỏng kịch bản điều phối (SPEC Mục 3 & Mục 10).
 *
 * Chạy mô phỏng cho từng kịch bản:
 *  - Nhiều hạng mục (≥ 2): Gối đầu (overlap), Xen kẽ từng trận (alternate),
 *    Hai hạng mục xen kẽ + Mix sau (two_then_mix), Sân riêng cố định (dedicated — ẩn nếu số sân < số hạng mục).
 *  - 1 hạng mục: chỉ có "Bảng theo sân" (group_per_court).
 */
class DispatchSimulatorService
{
    /**
     * Chạy mô phỏng tất cả kịch bản khả dụng và chọn ra 1 phương án gợi ý.
     *
     * Mỗi phần tử trong `$matches`:
     *  - id: int|string
     *  - category_index: int (0=NAM, 1=NỮ, 2=MIX, ...)
     *  - category_name: string
     *  - category_is_mix: bool
     *  - stage_rank: int (0=vòng bảng, 1=TK, 2=BK, 3=CK)
     *  - group_index: int (0..3)
     *  - order_in_group: int (1..6)
     *  - team_a_key: ?string (null nếu chưa xác định đội vòng loại trực tiếp)
     *  - team_b_key: ?string
     *
     * @param  array<int, array<string, mixed>>  $matches
     * @param  array<int, int>  $courtFreeAtMinutes  [court_no (1..N) => phút rảnh tính từ mốc start]
     * @return array<string, mixed>
     */
    public function simulateAll(
        array $matches,
        int $courtCount,
        int $matchDurationMinutes,
        Carbon $startTime,
        int $categoryCount,
        array $courtFreeAtMinutes = [],
    ): array {
        $courtCount = max(1, min(99, $courtCount));
        $matchDurationMinutes = max(5, min(60, $matchDurationMinutes));

        if ($categoryCount <= 1) {
            $scenarios = [DispatchSession::SCENARIO_GROUP_PER_COURT];
        } else {
            $scenarios = [
                DispatchSession::SCENARIO_OVERLAP,
                DispatchSession::SCENARIO_ALTERNATE,
                DispatchSession::SCENARIO_TWO_THEN_MIX,
            ];
            if ($courtCount >= $categoryCount) {
                $scenarios[] = DispatchSession::SCENARIO_DEDICATED;
            }
        }

        $results = [];
        foreach ($scenarios as $scenario) {
            $results[] = $this->simulateScenario(
                $scenario,
                $matches,
                $courtCount,
                $matchDurationMinutes,
                $startTime,
                $categoryCount,
                $courtFreeAtMinutes
            );
        }

        // Tìm mốc xong sớm nhất để tính chênh lệch ("sớm nhất" hoặc "+X′")
        $earliestFinish = min(array_column($results, 'finish_minutes'));
        foreach ($results as &$res) {
            $diff = $res['finish_minutes'] - $earliestFinish;
            $res['diff_from_earliest_minutes'] = $diff;
            $res['finish_diff_label'] = $diff === 0 ? 'sớm nhất' : "+{$diff}′";
        }
        unset($res);

        // Quy tắc gợi ý (SPEC Mục 3):
        // hopLe = avg_wait <= 20'
        // Nếu không rỗng: chọn utilization cao nhất, bằng nhau lấy xong sớm hơn.
        // Ngược lại: chọn avg_wait thấp nhất.
        $eligible = array_values(array_filter($results, fn ($r) => $r['avg_wait_minutes'] <= 20));
        if (!empty($eligible)) {
            usort($eligible, function ($a, $b) {
                return ($b['court_utilization_pct'] <=> $a['court_utilization_pct'])
                    ?: ($a['finish_minutes'] <=> $b['finish_minutes']);
            });
            $recommendedKey = $eligible[0]['scenario'];
        } else {
            $sortedByWait = $results;
            usort($sortedByWait, fn ($a, $b) => ($a['avg_wait_minutes'] <=> $b['avg_wait_minutes']) ?: ($a['finish_minutes'] <=> $b['finish_minutes']));
            $recommendedKey = $sortedByWait[0]['scenario'];
        }

        $recommended = null;
        $fastest = null;
        foreach ($results as &$res) {
            $res['recommended'] = ($res['scenario'] === $recommendedKey);
            if ($res['recommended']) {
                $recommended = $res;
            }
            if ($fastest === null || $res['finish_minutes'] < $fastest['finish_minutes']) {
                $fastest = $res;
            }
        }
        unset($res);

        $reasonText = $this->buildRecommendationReason($recommended, $fastest, $categoryCount);

        return [
            'court_count' => $courtCount,
            'match_duration_minutes' => $matchDurationMinutes,
            'start_time' => $startTime->format('H:i'),
            'recommended_scenario' => $recommendedKey,
            'recommendation_reason' => $reasonText,
            'scenarios' => $results,
        ];
    }

    /**
     * Mô phỏng một kịch bản cụ thể theo mã giả SPEC Mục 3.
     *
     * @param  array<int, array<string, mixed>>  $matches
     * @param  array<int, int>  $courtFreeAtMinutes
     * @return array<string, mixed>
     */
    public function simulateScenario(
        string $scenario,
        array $matches,
        int $courtCount,
        int $matchDuration,
        Carbon $startTime,
        int $categoryCount,
        array $courtFreeAtMinutes = [],
    ): array {
        // Sắp xếp danh sách ứng viên theo khóa kịch bản
        $remaining = $matches;
        usort($remaining, fn ($a, $b) => $this->compareSortKey($scenario, $a, $b));

        // Khởi tạo trạng thái sân (1..courtCount)
        $courtFreeAt = [];
        $courtQueues = [];
        $courtBusyMinutes = [];
        for ($c = 1; $c <= $courtCount; $c++) {
            $courtFreeAt[$c] = max(0, (int) ($courtFreeAtMinutes[$c] ?? 0));
            $courtQueues[$c] = [];
            $courtBusyMinutes[$c] = 0;
        }

        // Chia sân cho kịch bản Sân riêng cố định (dedicated)
        $dedicatedCourtsByCategory = $this->assignDedicatedCourts($courtCount, max(1, $categoryCount));

        // Theo dõi tiến độ từng vòng của mỗi hạng mục & lịch sử nghỉ của mỗi đội
        $stageRemainingCount = []; // [catIdx][stageRank] => số trận chưa xong
        $stageFinishedAt = []; // [catIdx][stageRank] => phút trận cuối cùng của vòng đó kết thúc
        foreach ($remaining as $m) {
            $cat = (int) $m['category_index'];
            $stg = (int) $m['stage_rank'];
            $stageRemainingCount[$cat][$stg] = ($stageRemainingCount[$cat][$stg] ?? 0) + 1;
        }

        $teamBusyUntil = []; // [teamKey => phút đang bận tới]
        $teamLastEnd = []; // [teamKey => phút kết thúc trận gần nhất]
        $waitSamples = []; // danh sách thời gian chờ (phút) giữa 2 trận của từng đội
        $categoryIntervals = []; // [catIdx => [['start' => int, 'end' => int], ...]]
        $scheduledSlots = []; // thông tin chi tiết từng trận đã xếp

        $t = min($courtFreeAt);
        $maxIterations = max(1, count($remaining)) * $matchDuration * 4 + 2000;
        $iter = 0;

        while (!empty($remaining) && $iter < $maxIterations) {
            $iter++;
            $assignedAnyAtT = false;

            for ($c = 1; $c <= $courtCount; $c++) {
                if ($courtFreeAt[$c] > $t || empty($remaining)) {
                    continue;
                }

                $candidateIdx = $this->pickCandidateIndex(
                    $scenario,
                    $remaining,
                    $c,
                    $courtCount,
                    $t,
                    $dedicatedCourtsByCategory,
                    $stageRemainingCount,
                    $stageFinishedAt,
                    $teamBusyUntil
                );

                if ($candidateIdx === null) {
                    continue;
                }

                $m = $remaining[$candidateIdx];
                array_splice($remaining, $candidateIdx, 1);

                $startMin = $t;
                $endMin = $t + $matchDuration;
                $courtFreeAt[$c] = $endMin;
                $courtBusyMinutes[$c] += $matchDuration;
                $courtQueues[$c][] = $m['id'];

                $cat = (int) $m['category_index'];
                $stg = (int) $m['stage_rank'];

                // Ghi thời gian chờ của 2 đội
                foreach (['team_a_key', 'team_b_key'] as $tkField) {
                    $tk = $m[$tkField] ?? null;
                    if ($tk !== null && $tk !== '') {
                        if (isset($teamLastEnd[$tk])) {
                            $waitSamples[] = max(0, $startMin - $teamLastEnd[$tk]);
                        }
                        $teamLastEnd[$tk] = $endMin;
                        $teamBusyUntil[$tk] = $endMin;
                    }
                }

                // Cập nhật hoàn thành vòng
                $stageRemainingCount[$cat][$stg]--;
                $stageFinishedAt[$cat][$stg] = max($stageFinishedAt[$cat][$stg] ?? 0, $endMin);

                $categoryIntervals[$cat][] = ['start' => $startMin, 'end' => $endMin];
                $scheduledSlots[] = [
                    'match_id' => $m['id'],
                    'court_no' => $c,
                    'start_minute' => $startMin,
                    'end_minute' => $endMin,
                ];

                $assignedAnyAtT = true;
            }

            if (!$assignedAnyAtT) {
                // Nhảy nhanh tới mốc sự kiện tiếp theo (sân rảnh hoặc đội rảnh) để tối ưu tốc độ
                $nextEvents = [];
                foreach ($courtFreeAt as $cf) {
                    if ($cf > $t) {
                        $nextEvents[] = $cf;
                    }
                }
                foreach ($teamBusyUntil as $tb) {
                    if ($tb > $t) {
                        $nextEvents[] = $tb;
                    }
                }
                $t = !empty($nextEvents) ? min($nextEvents) : ($t + 1);
            }
        }

        $finishMinutes = !empty($courtFreeAt) ? max($courtFreeAt) : 0;
        $totalCapacity = max(1, $finishMinutes * $courtCount);
        $totalBusy = array_sum($courtBusyMinutes);
        $utilizationPct = (int) round(($totalBusy / $totalCapacity) * 100);

        $avgWait = !empty($waitSamples) ? (int) round(array_sum($waitSamples) / count($waitSamples)) : 0;
        $maxWait = !empty($waitSamples) ? (int) max($waitSamples) : 0;

        $waitColor = $avgWait <= 20 ? 'green' : ($avgWait <= 40 ? 'yellow' : 'red');

        // Gộp các đoạn liên tiếp cho mỗi hạng mục (thanh timeline trong thẻ kịch bản)
        $mergedTimelines = [];
        foreach ($categoryIntervals as $catIdx => $intervals) {
            usort($intervals, fn ($a, $b) => $a['start'] <=> $b['start']);
            $merged = [];
            foreach ($intervals as $seg) {
                if (empty($merged) || $seg['start'] > $merged[count($merged) - 1]['end']) {
                    $merged[] = $seg;
                } else {
                    $merged[count($merged) - 1]['end'] = max($merged[count($merged) - 1]['end'], $seg['end']);
                }
            }
            $mergedTimelines[$catIdx] = $merged;
        }

        return [
            'scenario' => $scenario,
            'label' => DispatchSession::SCENARIO_LABELS[$scenario] ?? $scenario,
            'description' => $this->scenarioDescription($scenario),
            'finish_minutes' => $finishMinutes,
            'finish_time' => $startTime->copy()->addMinutes($finishMinutes)->format('H:i'),
            'court_utilization_pct' => min(100, $utilizationPct),
            'avg_wait_minutes' => $avgWait,
            'max_wait_minutes' => $maxWait,
            'wait_color' => $waitColor,
            'category_timelines' => $mergedTimelines,
            'court_queues' => $courtQueues,
            'scheduled_slots' => $scheduledSlots,
        ];
    }

    protected function pickCandidateIndex(
        string $scenario,
        array $remaining,
        int $courtNo,
        int $courtCount,
        int $t,
        array $dedicatedCourtsByCategory,
        array $stageRemainingCount,
        array $stageFinishedAt,
        array $teamBusyUntil,
    ): ?int {
        $preferHomeCourt = in_array($scenario, [
            DispatchSession::SCENARIO_OVERLAP,
            DispatchSession::SCENARIO_TWO_THEN_MIX,
            DispatchSession::SCENARIO_GROUP_PER_COURT,
        ], true);

        $fallbackIdx = null;

        foreach ($remaining as $idx => $m) {
            $cat = (int) $m['category_index'];
            $stg = (int) $m['stage_rank'];

            // Kiểm tra điều kiện sân theo kịch bản Sân riêng cố định
            if ($scenario === DispatchSession::SCENARIO_DEDICATED) {
                $allowedCourts = $dedicatedCourtsByCategory[$cat] ?? [];
                if (!in_array($courtNo, $allowedCourts, true)) {
                    continue;
                }
            }

            // Vòng loại trực tiếp: mọi vòng trước cùng hạng mục phải đã xong trước t
            if ($stg > 0) {
                $prevBlocked = false;
                for ($prev = 0; $prev < $stg; $prev++) {
                    if (($stageRemainingCount[$cat][$prev] ?? 0) > 0) {
                        $prevBlocked = true;
                        break;
                    }
                    if (($stageFinishedAt[$cat][$prev] ?? 0) > $t) {
                        $prevBlocked = true;
                        break;
                    }
                }
                if ($prevBlocked) {
                    continue;
                }
            }

            // Cả hai đội không đang đánh ở sân khác tại t
            $teamA = $m['team_a_key'] ?? null;
            $teamB = $m['team_b_key'] ?? null;
            if (($teamA && ($teamBusyUntil[$teamA] ?? 0) > $t) || ($teamB && ($teamBusyUntil[$teamB] ?? 0) > $t)) {
                continue;
            }

            // Ưu tiên "sân nhà" cho vòng bảng (SPEC Mục 3):
            // Sân nhà của một bảng = ((categoryIndex * 4 + groupIndex) % courtCount) + 1
            if ($preferHomeCourt && $stg === 0) {
                $homeCourt = ((($cat * 4) + (int) $m['group_index']) % $courtCount) + 1;
                if ($homeCourt === $courtNo) {
                    return $idx;
                }
                if ($fallbackIdx === null) {
                    $fallbackIdx = $idx;
                }

                continue;
            }

            return $idx;
        }

        return $fallbackIdx;
    }

    protected function compareSortKey(string $scenario, array $a, array $b): int
    {
        $aCat = (int) $a['category_index'];
        $bCat = (int) $b['category_index'];
        $aStg = (int) $a['stage_rank'];
        $bStg = (int) $b['stage_rank'];
        $aOrd = (int) $a['order_in_group'];
        $bOrd = (int) $b['order_in_group'];
        $aGrp = (int) $a['group_index'];
        $bGrp = (int) $b['group_index'];
        $aMix = !empty($a['category_is_mix']) ? 1 : 0;
        $bMix = !empty($b['category_is_mix']) ? 1 : 0;

        return match ($scenario) {
            DispatchSession::SCENARIO_OVERLAP => [$aCat, $aStg, $aOrd, $aGrp] <=> [$bCat, $bStg, $bOrd, $bGrp],
            DispatchSession::SCENARIO_ALTERNATE => [$aStg, $aOrd, $aCat, $aGrp] <=> [$bStg, $bOrd, $bCat, $bGrp],
            DispatchSession::SCENARIO_TWO_THEN_MIX => [$aMix, $aStg, $aOrd, $aCat, $aGrp] <=> [$bMix, $bStg, $bOrd, $bCat, $bGrp],
            DispatchSession::SCENARIO_DEDICATED => [$aStg, $aGrp, $aOrd, $aCat] <=> [$bStg, $bGrp, $bOrd, $bCat],
            default => [$aStg, $aOrd, $aGrp, $aCat] <=> [$bStg, $bOrd, $bGrp, $bCat], // group_per_court
        };
    }

    /**
     * Phân sân cho kịch bản Sân riêng cố định (dedicated).
     *
     * @return array<int, array<int, int>>
     */
    protected function assignDedicatedCourts(int $courtCount, int $categoryCount): array
    {
        $map = [];
        for ($i = 0; $i < $categoryCount; $i++) {
            $map[$i] = [];
        }
        for ($c = 1; $c <= $courtCount; $c++) {
            $catIdx = ($c - 1) % $categoryCount;
            $map[$catIdx][] = $c;
        }

        return $map;
    }

    protected function scenarioDescription(string $scenario): string
    {
        return match ($scenario) {
            DispatchSession::SCENARIO_OVERLAP => 'Mỗi bảng đánh liền trên một sân. Hạng mục trước xong vòng bảng thì sân dư chuyển cho hạng mục sau.',
            DispatchSession::SCENARIO_ALTERNATE => 'Mỗi sân luân phiên 1 trận giữa các hạng mục để cùng tiến độ.',
            DispatchSession::SCENARIO_TWO_THEN_MIX => 'Hai hạng mục đầu luân phiên trước, Đôi nam nữ (Mix) gối đầu sau cùng.',
            DispatchSession::SCENARIO_DEDICATED => 'Chia sân cố định theo hạng mục, mỗi hạng mục chỉ đánh trên sân của mình.',
            default => 'Mỗi bảng đánh liền trên một sân, sau đó đánh vòng loại trực tiếp để VĐV nghỉ ngắn nhất.',
        };
    }

    protected function buildRecommendationReason(?array $rec, ?array $fastest, int $categoryCount): string
    {
        if (!$rec) {
            return '';
        }

        if ($categoryCount <= 1) {
            return "Giải 1 hạng mục dùng phương án 'Bảng theo sân': VĐV chờ trung bình {$rec['avg_wait_minutes']}′, sân hoạt động {$rec['court_utilization_pct']}%, dự kiến xong {$rec['finish_time']}.";
        }

        $msg = "App gợi ý '{$rec['label']}': VĐV chỉ chờ trung bình {$rec['avg_wait_minutes']}′ giữa hai trận, sân hoạt động {$rec['court_utilization_pct']}%, xong {$rec['finish_time']}.";

        if ($fastest && $fastest['scenario'] !== $rec['scenario'] && $fastest['finish_minutes'] < $rec['finish_minutes']) {
            $earlier = $rec['finish_minutes'] - $fastest['finish_minutes'];
            $msg .= " '{$fastest['label']}' xong sớm hơn {$earlier}′ nhưng VĐV phải chờ trung bình {$fastest['avg_wait_minutes']}′, dễ nguội người.";
        }

        return $msg;
    }
}
