<?php

namespace App\Services\Dispatch;

/**
 * Kiểm tra tỉ số hợp lệ theo SPEC Mục 2 & Mục 10:
 *  - 10-8  -> Chưa đủ 11 điểm
 *  - 11-10 -> Chưa cách 2 điểm
 *  - 11-9  -> Hợp lệ
 *  - 13-11 -> Hợp lệ
 *  - 14-11 -> Quá 11 thì thắng đúng cách 2
 *  - 11-11 -> Hai đội không thể bằng điểm
 */
class DispatchScoreValidator
{
    /**
     * @return array{valid: bool, error: ?string, winner: ?string, confirmation_text: ?string}
     */
    public function validate(
        int $scoreA,
        int $scoreB,
        int $targetPoints = 11,
        int $winBy = 2,
        string $teamAName = 'Đội A',
        string $teamBName = 'Đội B',
    ): array {
        if ($scoreA < 0 || $scoreB < 0) {
            return [
                'valid' => false,
                'error' => 'Điểm số không được âm',
                'winner' => null,
                'confirmation_text' => null,
            ];
        }

        if ($scoreA === $scoreB) {
            return [
                'valid' => false,
                'error' => 'Hai đội không thể bằng điểm',
                'winner' => null,
                'confirmation_text' => null,
            ];
        }

        $high = max($scoreA, $scoreB);
        $low = min($scoreA, $scoreB);

        if ($high < $targetPoints) {
            return [
                'valid' => false,
                'error' => "Chưa đủ {$targetPoints} điểm",
                'winner' => null,
                'confirmation_text' => null,
            ];
        }

        if (($high - $low) < $winBy) {
            return [
                'valid' => false,
                'error' => "Chưa cách {$winBy} điểm",
                'winner' => null,
                'confirmation_text' => null,
            ];
        }

        if ($winBy >= 2 && $high > $targetPoints && ($high - $low) !== $winBy) {
            return [
                'valid' => false,
                'error' => "Quá {$targetPoints} thì thắng đúng cách {$winBy}",
                'winner' => null,
                'confirmation_text' => null,
            ];
        }

        $winner = $scoreA > $scoreB ? 'A' : 'B';
        $winnerName = $winner === 'A' ? $teamAName : $teamBName;
        $loserName = $winner === 'A' ? $teamBName : $teamAName;

        return [
            'valid' => true,
            'error' => null,
            'winner' => $winner,
            'confirmation_text' => "{$winnerName} thắng {$loserName} {$high}-{$low}",
        ];
    }
}
