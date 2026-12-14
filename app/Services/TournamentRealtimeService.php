<?php

namespace App\Services;

use App\Events\TournamentScheduleUpdated;
use App\Events\TournamentStandingsUpdated;
use App\Http\Controllers\TournamentTypeController;
use App\Models\Matches;
use App\Models\Tournament;
use App\Models\TournamentType;
use App\Services\TournamentType\BracketService;
use App\Services\TournamentType\TournamentRankService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Service trung tâm phát sự kiện realtime cho giải đấu (kênh public `tournament.{id}`):
 * - `tournament.schedule_updated`: Bản mới nhất của trận đấu (đúng format bracket + `is_confirmed` + `is_final`)
 * - `tournament.standings_updated`: BXH các bảng (điểm + hiệu số) & BXH chung cuộc
 *
 * Mọi broadcast đều được bọc try/catch để lỗi kết nối Pusher không bao giờ làm hỏng
 * API mutation, và luôn kiểm soát kích thước payload < 8KB (Pusher limit = 10KB).
 */
class TournamentRealtimeService
{
    /**
     * Ngưỡng an toàn cho payload Pusher (10240B limit, trừ overhead envelope).
     */
    private const MAX_PAYLOAD_BYTES = 8192;

    public function __construct(
        private TournamentRankService $rankService,
        private BracketService $bracketService,
    ) {}

    // =========================================================================
    // Static shorthand helpers — gọi 1 dòng gọn gàng từ Controller / Observer
    // =========================================================================

    public static function matchUpdated(?Matches $match, string $reason = 'match_updated'): void
    {
        app(self::class)->broadcastMatchChanged($match?->fresh(['results', 'tournamentType']), $reason, false, 'match');
    }

    public static function matchConfirmed(?Matches $match, bool $isFinal = false): void
    {
        $fresh = $match?->fresh(['results', 'tournamentType']);
        $bothConfirmed = (bool) ($fresh?->home_team_confirm && $fresh?->away_team_confirm);
        app(self::class)->broadcastMatchChanged($fresh, 'match_confirmed', $bothConfirmed, 'match', $isFinal);
    }

    public static function matchStagesUpdated(?Matches $match, bool $isFinal = false): void
    {
        app(self::class)->broadcastMatchChanged($match?->fresh(['results', 'tournamentType']), 'stages_updated', false, 'match', $isFinal);
    }

    public static function teamsSwapped(?Matches $match): void
    {
        app(self::class)->broadcastMatchChanged($match?->fresh(['results', 'tournamentType']), 'teams_swapped', true, 'bracket');
    }

    public static function manualAdvanced(?Matches $match): void
    {
        app(self::class)->broadcastMatchChanged($match?->fresh(['results', 'tournamentType']), 'manual_advance', true, 'bracket');
    }

    public static function refereeUpdated(?Matches $match): void
    {
        app(self::class)->broadcastMatchChanged($match?->fresh(['results', 'tournamentType']), 'referee_updated', false, 'match');
    }

    public static function bracketChanged(TournamentType $type, string $reason): void
    {
        $service = app(self::class);
        $service->broadcastScheduleUpdated((int) $type->tournament_id, (int) $type->id, $reason, 'bracket');
        $service->broadcastStandingsUpdated((int) $type->tournament_id, (int) $type->id, $reason);
    }

    public static function courtBoardUpdated(Tournament $tournament): void
    {
        app(self::class)->broadcastScheduleUpdated(
            (int) $tournament->id,
            $tournament->tournamentTypes->first()?->id,
            'court_board_updated',
            'court'
        );
    }

    public static function tournamentCompleted(Tournament $tournament): void
    {
        app(self::class)->broadcastTournamentCompleted($tournament);
    }

    /**
     * Đồng bộ realtime khi thông tin đội (tên, avatar, thành viên) thay đổi.
     */
    public static function teamInfoUpdated(Tournament $tournament, string $reason = 'team_updated'): void
    {
        Cache::forget('tournament:ranks:' . $tournament->id);

        foreach ($tournament->tournamentTypes()->get() as $type) {
            self::bracketChanged($type, $reason);
        }
    }

    /**
     * Đồng bộ lại sơ đồ + phát socket khi thêm/xóa/chia lại đội (khi chưa có trận có kết quả).
     */
    public static function syncAfterTeamRosterChanged(Tournament $tournament, string $reason = 'team_roster_changed'): void
    {
        Cache::forget('tournament:ranks:' . $tournament->id);

        $types = $tournament->tournamentTypes()->get();
        if ($types->isEmpty()) {
            return;
        }

        $typeController = app(TournamentTypeController::class);
        foreach ($types as $type) {
            $typeController->syncMatchesAfterTeamChange($type);
            self::bracketChanged($type, $reason);
        }
    }

    /**
     * Phát sự kiện cập nhật BXH các bảng + BXH chung cuộc cho một TournamentType.
     */
    public function broadcastStandingsUpdated(
        int $tournamentId,
        ?int $tournamentTypeId,
        string $reason,
        ?int $triggerMatchId = null,
    ): void {
        try {
            $type = $tournamentTypeId
                ? TournamentType::with('tournament')->find($tournamentTypeId)
                : TournamentType::with('tournament')->where('tournament_id', $tournamentId)->first();

            if (!$type) {
                return;
            }

            // Xóa cache rank cấp tournament trước khi tính để đảm bảo dữ liệu mới nhất.
            Cache::forget('tournament:ranks:' . $tournamentId);

            $computed = $this->rankService->compute((int) $type->id);
            $isCompleted = (bool) ($type->tournament?->is_completed ?? false);

            $compactGroups = $this->compactGroupRankings($computed['group_rankings'] ?? []);
            $compactOverall = $this->compactOverallRankings($computed['overall_rankings'] ?? []);
            $truncated = false;

            $probe = [
                'tournament_id' => $tournamentId,
                'tournament_type_id' => (int) $type->id,
                'format' => (int) $type->format,
                'is_completed' => $isCompleted,
                'reason' => $reason,
                'trigger_match_id' => $triggerMatchId,
                'truncated' => false,
                'group_rankings' => $compactGroups,
                'overall_rankings' => $compactOverall,
                'updated_at' => now()->toIso8601String(),
                'version' => (int) round(microtime(true) * 1000),
            ];

            if (strlen((string) json_encode($probe, JSON_UNESCAPED_UNICODE)) > self::MAX_PAYLOAD_BYTES) {
                $truncated = true;
                $compactGroups = [];
                $compactOverall = [];
            }

            broadcast(new TournamentStandingsUpdated(
                tournamentId: $tournamentId,
                tournamentTypeId: (int) $type->id,
                format: (int) $type->format,
                isCompleted: $isCompleted,
                reason: $reason,
                triggerMatchId: $triggerMatchId,
                groupRankings: $compactGroups,
                overallRankings: $compactOverall,
                truncated: $truncated,
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[TournamentRealtimeService] broadcastStandingsUpdated failed', [
                'tournament_id' => $tournamentId,
                'tournament_type_id' => $tournamentTypeId,
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Phát sự kiện cập nhật lịch thi đấu / sơ đồ thi đấu (kèm data bản mới nhất của trận).
     */
    public function broadcastScheduleUpdated(
        int $tournamentId,
        ?int $tournamentTypeId,
        string $reason,
        string $scope = 'match',
        ?Matches $match = null,
        ?bool $isFinalOverride = null,
    ): void {
        try {
            $isConfirmed = $match
                ? (bool) (($match->home_team_confirm && $match->away_team_confirm) || $match->status === Matches::STATUS_COMPLETED)
                : false;

            $action = match ($reason) {
                'match_confirmed' => $isConfirmed ? 'confirmed' : 'saved',
                'match_updated', 'stages_updated' => 'saved',
                default => 'updated',
            };

            $isFinal = $isFinalOverride ?? ($match ? $match->isFinal() : false);
            $isTournamentCompleted = $match
                ? (bool) ($match->tournamentType?->tournament?->fresh()?->is_completed ?? false)
                : false;

            $matchPayload = $match ? $this->buildBracketMatchPayload($match, $isFinal) : null;
            $bracketMatchId = $matchPayload['match_id'] ?? ($match ? (int) $match->id : null);

            broadcast(new TournamentScheduleUpdated(
                tournamentId: $tournamentId,
                tournamentTypeId: $tournamentTypeId,
                reason: $reason,
                scope: $scope,
                matchId: $bracketMatchId,
                match: $matchPayload,
                action: $action,
                isConfirmed: $isConfirmed,
                isFinal: $isFinal,
                isTournamentCompleted: $isTournamentCompleted,
                triggerMatchId: $match ? (int) $match->id : null,
            ))->toOthers();
        } catch (Throwable $e) {
            Log::warning('[TournamentRealtimeService] broadcastScheduleUpdated failed', [
                'tournament_id' => $tournamentId,
                'tournament_type_id' => $tournamentTypeId,
                'reason' => $reason,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Tiện ích gọi khi một trận đấu vừa thay đổi (saved / confirmed / swapped / ...).
     */
    public function broadcastMatchChanged(
        ?Matches $match,
        string $reason,
        bool $includeStandings = false,
        string $scope = 'match',
        ?bool $isFinalOverride = null,
    ): void {
        if (!$match) {
            return;
        }

        $match->loadMissing(['tournamentType.tournament', 'results']);
        $tournamentId = (int) ($match->tournamentType?->tournament_id ?? 0);
        $tournamentTypeId = $match->tournament_type_id ? (int) $match->tournament_type_id : null;

        if ($tournamentId <= 0) {
            return;
        }

        $this->broadcastScheduleUpdated(
            tournamentId: $tournamentId,
            tournamentTypeId: $tournamentTypeId,
            reason: $reason,
            scope: $scope,
            match: $match,
            isFinalOverride: $isFinalOverride,
        );

        if ($includeStandings && $tournamentTypeId) {
            $this->broadcastStandingsUpdated(
                tournamentId: $tournamentId,
                tournamentTypeId: $tournamentTypeId,
                reason: $reason,
                triggerMatchId: (int) $match->id,
            );
        }
    }

    /**
     * Phát sự kiện cập nhật BXH chung cuộc cho tất cả các thể thức của giải khi giải hoàn thành.
     */
    public function broadcastTournamentCompleted(Tournament $tournament): void
    {
        try {
            $types = $tournament->tournamentTypes()->get();
            foreach ($types as $type) {
                $this->broadcastStandingsUpdated(
                    tournamentId: (int) $tournament->id,
                    tournamentTypeId: (int) $type->id,
                    reason: 'tournament_completed',
                );
            }
        } catch (Throwable $e) {
            Log::warning('[TournamentRealtimeService] broadcastTournamentCompleted failed', [
                'tournament_id' => $tournament->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Build object trận đấu đúng format của API `getBracket` để client (Mobile & Web)
     * ghi đè thẳng vào bracket mà không cần gọi lại API bracket.
     */
    public function buildBracketMatchPayload(Matches $match, bool $isFinal = false): array
    {
        $relations = [
            'results',
            'homeTeam.members',
            'homeTeam.guestMembers.participant',
            'awayTeam.members',
            'awayTeam.guestMembers.participant',
            'referee',
            'legReferee',
            'tournamentCourt',
        ];

        $legs = $this->loadSiblingLegs($match, $relations);
        $leg1 = $legs->firstWhere('leg', 1) ?? $legs->first() ?? $match;

        $baseHomeId = $leg1->home_team_id;
        $baseAwayId = $leg1->away_team_id;
        $homeTotal = 0;
        $awayTotal = 0;

        $formattedLegs = $legs->map(function (Matches $leg) use ($baseHomeId, $baseAwayId, &$homeTotal, &$awayTotal) {
            $details = $this->bracketService->calculateLegDetails($leg);

            if ($leg->status === Matches::STATUS_COMPLETED) {
                if ($details['winner_team_id'] === $baseHomeId) {
                    $homeTotal += 3;
                } elseif ($details['winner_team_id'] === $baseAwayId) {
                    $awayTotal += 3;
                }
            }

            return [
                'id' => (int) $leg->id,
                'leg' => (int) ($leg->leg ?? 1),
                'court' => $leg->court ?? $leg->tournamentCourt?->sort_order,
                'court_id' => $leg->court_id ? (int) $leg->court_id : null,
                'court_name' => $leg->tournamentCourt?->name,
                'home_score' => $details['home_score_calculated'],
                'away_score' => $details['away_score_calculated'],
                'status' => $leg->status,
                'live_status' => $leg->live_status,
                'scheduled_at' => $leg->scheduled_at,
                'is_completed' => $leg->status === Matches::STATUS_COMPLETED,
                'home_team_confirm' => (bool) $leg->home_team_confirm,
                'away_team_confirm' => (bool) $leg->away_team_confirm,
                'referee' => (int) ($leg->leg ?? 1) === 1
                    ? ($leg->referee ? ['id' => (int) $leg->referee->id, 'name' => $leg->referee->full_name] : null)
                    : ($leg->legReferee ? ['id' => (int) $leg->legReferee->id, 'name' => $leg->legReferee->full_name] : null),
                'sets' => $details['sets'],
            ];
        })->values()->all();

        $allCompleted = $legs->every(fn (Matches $l) => $l->status === Matches::STATUS_COMPLETED);
        $winnerTeamId = $homeTotal > $awayTotal
            ? $baseHomeId
            : ($awayTotal > $homeTotal ? $baseAwayId : ($leg1->winner_id ? (int) $leg1->winner_id : null));

        $payload = [
            'id' => (int) $leg1->id,
            'match_id' => (int) $leg1->id,
            'group_id' => $leg1->group_id ? (int) $leg1->group_id : null,
            'round' => (int) $leg1->round,
            'bracket_type' => $leg1->bracket_type,
            'is_third_place' => (bool) $leg1->is_third_place,
            'home_team' => $this->bracketService->formatTeamLightweight($leg1->homeTeam),
            'away_team' => $this->bracketService->formatTeamLightweight($leg1->awayTeam),
            'is_bye' => (bool) $leg1->is_bye,
            'is_final' => $isFinal,
            'legs' => $formattedLegs,
            'aggregate_score' => [
                'home' => $homeTotal,
                'away' => $awayTotal,
            ],
            'winner_team_id' => $winnerTeamId ? (int) $winnerTeamId : null,
            'status' => $allCompleted ? Matches::STATUS_COMPLETED : 'pending',
            'live_status' => $match->live_status,
            'home_team_confirm' => (bool) $match->home_team_confirm,
            'away_team_confirm' => (bool) $match->away_team_confirm,
            'current_set' => (int) ($match->current_set ?: 1),
            'match_version' => (int) ($match->match_version ?? 0),
        ];

        // Đảm bảo payload không vượt ngưỡng Pusher 8KB ngay cả khi đội có quá nhiều thành viên
        if (strlen((string) json_encode($payload, JSON_UNESCAPED_UNICODE)) > self::MAX_PAYLOAD_BYTES) {
            if (is_array($payload['home_team'])) {
                $payload['home_team']['members'] = [];
            }
            if (is_array($payload['away_team'])) {
                $payload['away_team']['members'] = [];
            }
        }

        return $payload;
    }

    /**
     * Lấy tất cả các leg cùng cặp đấu (nếu có nhiều lượt đi/về).
     * Fallback về chính `$match` nếu là model in-memory (vd trong unit test) hoặc chưa có đủ 2 đội.
     */
    private function loadSiblingLegs(Matches $match, array $relations): Collection
    {
        if (!$match->exists || !$match->tournament_type_id || !$match->home_team_id || !$match->away_team_id) {
            return collect([$match]);
        }

        $homeId = (int) $match->home_team_id;
        $awayId = (int) $match->away_team_id;

        $query = Matches::with($relations)
            ->where('tournament_type_id', $match->tournament_type_id)
            ->where('round', $match->round)
            ->where('is_third_place', (bool) $match->is_third_place)
            ->where(function ($q) use ($homeId, $awayId) {
                $q->where(function ($pair) use ($homeId, $awayId) {
                    $pair->where('home_team_id', $homeId)->where('away_team_id', $awayId);
                })->orWhere(function ($pair) use ($homeId, $awayId) {
                    $pair->where('home_team_id', $awayId)->where('away_team_id', $homeId);
                });
            })
            ->orderBy('leg');

        if ($match->group_id !== null) {
            $query->where('group_id', $match->group_id);
        } else {
            $query->whereNull('group_id');
        }

        if ($match->bracket_type !== null) {
            $query->where('bracket_type', $match->bracket_type);
        }

        $legs = $query->get();

        return $legs->isNotEmpty() ? $legs : collect([$match->loadMissing($relations)]);
    }

    /**
     * Rút gọn group_rankings chỉ giữ số liệu cần thiết để patch realtime (điểm + hiệu số + hạng).
     */
    public function compactGroupRankings(array $groupRankings): array
    {
        return array_values(array_map(function (array $group) {
            $rows = array_values(array_map(function (array $row, int $index) {
                return [
                    'team_id' => (int) ($row['team_id'] ?? 0),
                    'rank' => (int) ($row['rank'] ?? ($index + 1)),
                    'rank_label' => $row['rank_label'] ?? null,
                    'played' => (int) ($row['played'] ?? $row['matches_played'] ?? 0),
                    'wins' => (int) ($row['wins'] ?? $row['won'] ?? 0),
                    'losses' => (int) ($row['losses'] ?? $row['lost'] ?? 0),
                    'points' => $row['points'] ?? 0,
                    'point_diff' => (int) ($row['point_diff'] ?? 0),
                ];
            }, $group['rankings'] ?? [], array_keys($group['rankings'] ?? [])));

            return [
                'group_id' => (int) ($group['group_id'] ?? 0),
                'group_name' => $group['group_name'] ?? '',
                'rankings' => $rows,
            ];
        }, $groupRankings));
    }

    /**
     * Rút gọn overall_rankings chỉ giữ số liệu cần thiết để patch BXH chung cuộc realtime.
     */
    public function compactOverallRankings(array $overallRankings): array
    {
        return array_values(array_map(function (array $row, int $index) {
            return [
                'team_id' => (int) ($row['team_id'] ?? 0),
                'overall_rank' => (int) ($row['overall_rank'] ?? $row['rank'] ?? ($index + 1)),
                'rank' => (int) ($row['rank'] ?? $row['overall_rank'] ?? ($index + 1)),
                'rank_label' => $row['rank_label'] ?? null,
                'played' => (int) ($row['played'] ?? $row['matches_played'] ?? 0),
                'wins' => (int) ($row['wins'] ?? $row['won'] ?? 0),
                'losses' => (int) ($row['losses'] ?? $row['lost'] ?? 0),
                'points' => $row['points'] ?? 0,
                'point_diff' => (int) ($row['point_diff'] ?? 0),
                '_is_champion' => (bool) ($row['_is_champion'] ?? false),
            ];
        }, $overallRankings, array_keys($overallRankings)));
    }
}
