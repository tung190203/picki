<?php

namespace App\Services;

use App\Models\MatchMlpGame;
use App\Models\Tournament;
use Illuminate\Validation\ValidationException;

/**
 * Single source of truth for tournament scoring rules.
 *
 * - `inferScoringType(int $playerPerTeam)` — pure mapping from team size to
 *   the scoring system the engine should use. Server is authoritative; clients
 *   never pick `scoring_type` themselves.
 * - `defaultStagePoints(?int $count)` — ordered integer milestones for Rally
 *   scoring, default 3 stages @ 10/20/30.
 * - `validateStagePoints(array $points)` — enforces the business contract
 *   (count 2-5, strictly increasing, consecutive gap >= 5). Used by the
 *   TournamentType request and controllers; called from anywhere that needs
 *   the same rules.
 */
class TournamentScoringTypeInferrer
{
    public const SIDE_OUT = 'side_out';

    public const RALLY = 'rally';

    public const MLP = 'mlp';

    /** Legacy allowed values (giữ constant cho tương thích ngược, không còn chặn cứng ở request). */
    public const ALLOWED_PLAYER_PER_TEAM = [2, 3, 4];

    public const MLP_MIN_GAMES = 1;

    public const MLP_MAX_GAMES = 5;

    public const MLP_ALLOWED_GAME_TO = [11, 15, 21];

    public const MLP_ALLOWED_DB_TO = [15, 21];

    public const MLP_ALLOWED_DB_ROTATION = [2, 4];

    /** `player_per_team >= RALLY_PLAYER_THRESHOLD` ⇒ Rally scoring. */
    public const RALLY_PLAYER_THRESHOLD = 3;

    public const MIN_STAGES = 2;

    public const MAX_STAGES = 5;

    public const MIN_STAGE_GAP = 5;

    public const DEFAULT_STAGES = 3;

    public const DEFAULT_STAGE_VALUES = [10, 20, 30];

    /**
     * Xác định scoring_type chuẩn từ tournament.play_format (ưu tiên) hoặc fallback từ player_per_team.
     */
    public function resolveScoringType(?Tournament $tournament): string
    {
        if (!$tournament) {
            return self::SIDE_OUT;
        }

        return match ($tournament->resolvePlayFormat()) {
            Tournament::PLAY_FORMAT_TEAM_MLP => self::MLP,
            Tournament::PLAY_FORMAT_TEAM_RALLY => self::RALLY,
            default => self::SIDE_OUT,
        };
    }

    /**
     * Map a `player_per_team` value to the canonical scoring type (legacy helper).
     */
    public function inferScoringType(int $playerPerTeam): string
    {
        if ($playerPerTeam < self::RALLY_PLAYER_THRESHOLD) {
            return self::SIDE_OUT;
        }

        return self::RALLY;
    }

    /**
     * Cấu hình luật MLP mặc định theo SPEC Mục 2 & 4.
     *
     * @return array<string, mixed>
     */
    public function defaultMlpConfig(): array
    {
        return [
            'games' => [
                ['game_no' => 1, 'type' => MatchMlpGame::TYPE_WOMEN],
                ['game_no' => 2, 'type' => MatchMlpGame::TYPE_MEN],
                ['game_no' => 3, 'type' => MatchMlpGame::TYPE_MIXED],
                ['game_no' => 4, 'type' => MatchMlpGame::TYPE_MIXED],
            ],
            'game_to' => 11,
            'win_by' => 2,
            'play_all' => true,
            'db_enabled' => true,
            'db_to' => 21,
            'db_win_by' => 2,
            'db_rotation' => 4,
        ];
    }

    /**
     * Validate và chuẩn hóa khối luật MLP theo SPEC Mục 2 & 4.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validateMlpConfig(array $config): array
    {
        $defaults = $this->defaultMlpConfig();
        $rawGames = $config['games'] ?? $defaults['games'];

        if (!is_array($rawGames) || count($rawGames) < self::MLP_MIN_GAMES || count($rawGames) > self::MLP_MAX_GAMES) {
            throw ValidationException::withMessages([
                'match_rules.mlp.games' => ['Số game MLP phải từ ' . self::MLP_MIN_GAMES . ' đến ' . self::MLP_MAX_GAMES . '.'],
            ]);
        }

        $games = [];
        foreach (array_values($rawGames) as $idx => $g) {
            $type = is_array($g) ? ($g['type'] ?? null) : (is_string($g) ? $g : null);
            if (!in_array($type, MatchMlpGame::GAME_TYPES, true)) {
                throw ValidationException::withMessages([
                    "match_rules.mlp.games.{$idx}" => ['Loại game ' . ($idx + 1) . ' không hợp lệ (women, men, mixed).'],
                ]);
            }
            $games[] = [
                'game_no' => $idx + 1,
                'type' => $type,
            ];
        }

        $gameTo = (int) ($config['game_to'] ?? $defaults['game_to']);
        if (!in_array($gameTo, self::MLP_ALLOWED_GAME_TO, true)) {
            throw ValidationException::withMessages([
                'match_rules.mlp.game_to' => ['Điểm mỗi game MLP phải là 11, 15 hoặc 21.'],
            ]);
        }

        $winBy = (int) ($config['win_by'] ?? $defaults['win_by']);
        if (!in_array($winBy, [1, 2], true)) {
            throw ValidationException::withMessages([
                'match_rules.mlp.win_by' => ['Quy tắc thắng game phải là cách 1 hoặc cách 2.'],
            ]);
        }

        $dbTo = (int) ($config['db_to'] ?? $defaults['db_to']);
        if (!in_array($dbTo, self::MLP_ALLOWED_DB_TO, true)) {
            throw ValidationException::withMessages([
                'match_rules.mlp.db_to' => ['Điểm DreamBreaker phải là 15 hoặc 21.'],
            ]);
        }

        $dbWinBy = (int) ($config['db_win_by'] ?? $defaults['db_win_by']);
        if (!in_array($dbWinBy, [1, 2], true)) {
            throw ValidationException::withMessages([
                'match_rules.mlp.db_win_by' => ['Cách biệt DreamBreaker phải là 1 hoặc 2.'],
            ]);
        }

        $dbRotation = (int) ($config['db_rotation'] ?? $defaults['db_rotation']);
        if (!in_array($dbRotation, self::MLP_ALLOWED_DB_ROTATION, true)) {
            throw ValidationException::withMessages([
                'match_rules.mlp.db_rotation' => ['Đổi người DreamBreaker chỉ hỗ trợ sau 2 hoặc 4 pha.'],
            ]);
        }

        return [
            'games' => $games,
            'game_to' => $gameTo,
            'win_by' => $winBy,
            'play_all' => array_key_exists('play_all', $config) ? (bool) $config['play_all'] : $defaults['play_all'],
            'db_enabled' => array_key_exists('db_enabled', $config) ? (bool) $config['db_enabled'] : $defaults['db_enabled'],
            'db_to' => $dbTo,
            'db_win_by' => $dbWinBy,
            'db_rotation' => $dbRotation,
        ];
    }

    /**
     * Default ordered milestones for Rally scoring.
     *
     * Returns the first `$count` items of the full default sequence
     * [10, 20, 30, 40, 50] (or a clamped count if out of bounds). Defaults
     * are spaced 10 apart — well above `MIN_STAGE_GAP` (5), so they always
     * pass validation.
     *
     * @return array<int, int>
     */
    public function defaultStagePoints(?int $count = null): array
    {
        $count = $count ?? self::DEFAULT_STAGES;
        $count = max(self::MIN_STAGES, min(self::MAX_STAGES, $count));

        $full = [];
        for ($i = 0; $i < self::MAX_STAGES; $i++) {
            $full[] = self::DEFAULT_STAGE_VALUES[0] + ($i * 10);
        }

        return array_values(array_slice($full, 0, $count));
    }

    /**
     * Validate the stage-point contract for Rally scoring.
     *
     * Rules:
     *  - count in [MIN_STAGES, MAX_STAGES]
     *  - every value is a positive integer
     *  - strictly increasing
     *  - consecutive diff >= MIN_STAGE_GAP
     *
     * @param  array<int, mixed>  $stagePoints
     * @return array<int, int> The validated, normalized array.
     *
     * @throws ValidationException
     */
    public function validateStagePoints(array $stagePoints): array
    {
        $count = count($stagePoints);

        if ($count < self::MIN_STAGES) {
            throw ValidationException::withMessages([
                'match_rules.stage_points' => [
                    'Số chặng tối thiểu là ' . self::MIN_STAGES . " (hiện tại: {$count}).",
                ],
            ]);
        }
        if ($count > self::MAX_STAGES) {
            throw ValidationException::withMessages([
                'match_rules.stage_points' => [
                    'Số chặng tối đa là ' . self::MAX_STAGES . " (hiện tại: {$count}).",
                ],
            ]);
        }

        $normalized = [];
        foreach ($stagePoints as $idx => $value) {
            if (!is_numeric($value) || (int) $value != $value) {
                throw ValidationException::withMessages([
                    "match_rules.stage_points.{$idx}" => [
                        'Mốc điểm chặng ' . ($idx + 1) . ' phải là số nguyên.',
                    ],
                ]);
            }
            $intVal = (int) $value;
            if ($intVal < 1) {
                throw ValidationException::withMessages([
                    "match_rules.stage_points.{$idx}" => [
                        'Mốc điểm chặng ' . ($idx + 1) . ' phải ≥ 1.',
                    ],
                ]);
            }
            $normalized[] = $intVal;
        }

        for ($i = 1; $i < $count; $i++) {
            $prev = $normalized[$i - 1];
            $curr = $normalized[$i];
            if ($curr <= $prev) {
                throw ValidationException::withMessages([
                    'match_rules.stage_points' => [
                        'Các mốc điểm phải tăng nghiêm ngặt (chặng ' . ($i + 1) . " ≤ chặng {$i}).",
                    ],
                ]);
            }
            if (($curr - $prev) < self::MIN_STAGE_GAP) {
                throw ValidationException::withMessages([
                    'match_rules.stage_points' => [
                        'Khoảng cách tối thiểu giữa hai mốc liền kề là ' . self::MIN_STAGE_GAP
                            . ' điểm (chặng ' . ($i + 1) . " - chặng {$i} = " . ($curr - $prev) . ').',
                    ],
                ]);
            }
        }

        return $normalized;
    }
}
