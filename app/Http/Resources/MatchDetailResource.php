<?php

namespace App\Http\Resources;

use App\Models\Matches;
use App\Models\TournamentType;
use App\Services\TournamentScoringTypeInferrer;
use App\Services\TournamentType\BracketService;
use App\Traits\FormatsTeamMembers;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MatchDetailResource extends JsonResource
{
    use FormatsTeamMembers;

    public function toArray(Request $request): array
    {
        $homeTeam = $this->homeTeam;
        $awayTeam = $this->awayTeam;
        $tournamentType = $this->tournamentType;
        $scoringType = $tournamentType?->getScoringType();

        // ✅ ROUND LẤY TRỰC TIẾP & TÍNH TÊN VÒNG TIẾNG VIỆT
        $roundNumber = $this->round;
        $roundName = $this->resolveRoundName($tournamentType);

        $legs = collect();

        if ($tournamentType) {
            switch ($tournamentType->format) {

                /* =========================
                   ROUND ROBIN → 1 LEG
                ========================= */
                case TournamentType::FORMAT_ROUND_ROBIN:
                    $sets = $this->results->isEmpty()
                        ? (object) []
                        : $this->results
                            ->groupBy('set_number')
                            ->mapWithKeys(fn ($setGroup, $setNumber) => [
                                'set_' . $setNumber => $setGroup->map(fn ($r) => [
                                    'team_id' => $r->team_id,
                                    'score' => $r->score,
                                    'won_match' => $r->won_match,
                                ])->values(),
                            ])
                            ->toArray();

                    $legs = collect([
                        [
                            'id' => $this->id,
                            'leg' => 1,
                            'status' => $this->status,
                            'confirmed_at' => ($this->confirmed_at ?? $this->finished_at)?->toIso8601String(),
                            'confirmed_by' => $this->confirmedBy ? ['id' => $this->confirmedBy->id, 'name' => $this->confirmedBy->full_name] : null,
                            'court' => $this->court ?? $this->tournamentCourt?->sort_order,
                            'court_id' => $this->court_id,
                            'court_name' => $this->tournamentCourt?->name,
                            'scheduled_at' => $this->scheduled_at,
                            'referee_id' => $this->referee_id,
                            'referee' => $this->referee ? ['id' => $this->referee->id, 'name' => $this->referee->full_name] : null,
                            'sets' => $sets,
                        ],
                    ]);
                    break;

                    /* =========================
                       ELIMINATION / MIXED
                    ========================= */
                case TournamentType::FORMAT_ELIMINATION:
                case TournamentType::FORMAT_MIXED:
                default:
                    if ($this->home_team_id && $this->away_team_id) {

                        $legs = Matches::with(['results', 'referee', 'legReferee', 'confirmedBy', 'tournamentCourt'])
                            ->where('tournament_type_id', $this->tournament_type_id)
                            ->where('round', $this->round) // ✅ QUAN TRỌNG
                            ->where(function ($q) {
                                $q->where(function ($sub) {
                                    $sub->where('home_team_id', $this->home_team_id)
                                        ->where('away_team_id', $this->away_team_id);
                                })->orWhere(function ($sub) {
                                    $sub->where('home_team_id', $this->away_team_id)
                                        ->where('away_team_id', $this->home_team_id);
                                });
                            })
                            ->orderBy('leg')
                            ->get()
                            ->map(function ($match) {

                                $sets = $match->results->isEmpty()
                                    ? (object) []
                                    : $match->results
                                        ->groupBy('set_number')
                                        ->mapWithKeys(fn ($setGroup, $setNumber) => [
                                            'set_' . $setNumber => $setGroup->map(fn ($r) => [
                                                'team_id' => $r->team_id,
                                                'score' => $r->score,
                                                'won_match' => $r->won_match,
                                            ])->values(),
                                        ])
                                        ->toArray();

                                return [
                                    'id' => $match->id,                 // ✅ CẦN CHO UPDATE
                                    'leg' => $match->leg,
                                    'status' => $match->status,
                                    'confirmed_at' => ($match->confirmed_at ?? $match->finished_at)?->toIso8601String(),
                                    'confirmed_by' => $match->confirmedBy ? ['id' => $match->confirmedBy->id, 'name' => $match->confirmedBy->full_name] : null,
                                    'court' => $match->court ?? $match->tournamentCourt?->sort_order,
                                    'court_id' => $match->court_id,
                                    'court_name' => $match->tournamentCourt?->name,
                                    'scheduled_at' => $match->scheduled_at,
                                    'referee_id' => $match->leg == 1 ? $match->referee_id : ($match->leg_referee_id ?? $match->referee_id),
                                    'referee' => $match->leg == 1
                                        ? ($match->referee ? ['id' => $match->referee->id, 'name' => $match->referee->full_name] : null)
                                        : ($match->legReferee ? ['id' => $match->legReferee->id, 'name' => $match->legReferee->full_name] : null),
                                    'sets' => $sets,
                                ];
                            });
                    }
                    break;
            }
        }

        return [
            'id' => $this->id, // match cha
            'name_of_match' => $this->formatNameOfMatch(),
            'round' => $roundNumber,
            'round_name' => $roundName,

            'home_team' => $homeTeam ? [
                'id' => $homeTeam->id,
                'name' => $homeTeam->name,
                'members' => self::formatMembers(
                    $homeTeam->members,
                    $tournamentType?->tournament_id,
                    null,
                    'tournament',
                    $homeTeam->guestMembers
                ),
            ] : null,

            'away_team' => $awayTeam ? [
                'id' => $awayTeam->id,
                'name' => $awayTeam->name,
                'members' => self::formatMembers(
                    $awayTeam->members,
                    $tournamentType?->tournament_id,
                    null,
                    'tournament',
                    $awayTeam->guestMembers
                ),
            ] : null,

            // ✅ QUAN TRỌNG NHẤT
            'legs' => $legs->values(),

            // ✅ Phase 3 — Rally Scoring stages
            'rally_stages' => $scoringType === TournamentScoringTypeInferrer::RALLY
                ? $this->whenLoaded('stages', fn () => $this->stages->map(fn ($stage) => [
                    'stage_no' => $stage->stage_no,
                    'cumulative_score_a' => $stage->cumulative_score_a,
                    'cumulative_score_b' => $stage->cumulative_score_b,
                    'stage_score_a' => $stage->stage_score_a,
                    'stage_score_b' => $stage->stage_score_b,
                    'status' => $stage->status,
                    'winner_team_id' => $stage->winner_team_id,
                    'target_point' => $stage->target_point,
                    'completed_at' => $stage->completed_at?->toIso8601String(),
                    'members' => [
                        'team_a' => $stage->members->where('team_id', $this->home_team_id)->map(fn ($m) => [
                            'user_id' => $m->user_id,
                            'name' => $m->user?->full_name,
                        ])->values(),
                        'team_b' => $stage->members->where('team_id', $this->away_team_id)->map(fn ($m) => [
                            'user_id' => $m->user_id,
                            'name' => $m->user?->full_name,
                        ])->values(),
                    ],
                ])->values())
                : null,

            // ✅ Thể thức Đội MLP (trận cha + game con + luật)
            'decided_by' => $this->decided_by,
            'mlp_home_games_won' => $this->mlp_home_games_won,
            'mlp_away_games_won' => $this->mlp_away_games_won,
            'mlp_rules' => $scoringType === TournamentScoringTypeInferrer::MLP
                ? $tournamentType?->getMlpRules()
                : null,
            'mlp_games' => $scoringType === TournamentScoringTypeInferrer::MLP
                ? $this->whenLoaded('mlpGames', fn () => $this->mlpGames->map(fn ($g) => [
                    'id' => $g->id,
                    'game_no' => $g->game_no,
                    'game_type' => $g->game_type,
                    'type_label' => $g->type_label,
                    'home_player_ids' => $g->home_player_ids ?? [],
                    'away_player_ids' => $g->away_player_ids ?? [],
                    'score_a' => $g->score_a,
                    'score_b' => $g->score_b,
                    'winner_team_id' => $g->winner_team_id,
                    'status' => $g->status,
                    'completed_at' => $g->completed_at?->toIso8601String(),
                ])->values())
                : null,

            'is_bye' => $this->is_bye,
            'is_loser_bracket' => $this->is_loser_bracket,
            'is_third_place' => $this->is_third_place,
            'is_final' => $this->isFinal(),
            'winner_id' => $this->winner_id,
            'has_anchor' => collect()
                ->merge(
                    $homeTeam
                        ? $homeTeam->members
                        : collect()
                )
                ->merge(
                    $awayTeam
                        ? $awayTeam->members
                        : collect()
                )
                ->contains(function ($user) {
                    return $user->is_anchor
                        || ($user->total_matches_has_anchor ?? 0) >= 10;
                }),
        ];
    }

    /**
     * Tính tên vòng đấu tiếng Việt cho match detail popup:
     * - Tranh hạng 3: "Tranh hạng 3"
     * - Round Robin / vòng bảng (group_id !== null): "Vòng {round}"
     * - Elimination / Mixed knockout: "Chung kết", "Bán kết", "Tứ kết", "Vòng 1/8", "Vòng 1/16", ...
     */
    private function resolveRoundName(?TournamentType $tournamentType): string
    {
        if ((bool) $this->is_third_place) {
            return 'Tranh hạng 3';
        }

        $roundNumber = (int) $this->round;

        if (
            !$tournamentType
            || (int) $tournamentType->format === TournamentType::FORMAT_ROUND_ROBIN
            || $this->group_id !== null
        ) {
            return "Vòng {$roundNumber}";
        }

        $branch = $this->bracket_type ?: 'main';
        $maxRound = Matches::where('tournament_type_id', $this->tournament_type_id)
            ->whereNull('group_id')
            ->where(fn ($q) => $q->whereNull('is_third_place')->orWhere('is_third_place', false))
            ->where(function ($q) use ($branch) {
                if ($branch === 'main') {
                    $q->whereNull('bracket_type')->orWhere('bracket_type', 'main');
                } else {
                    $q->where('bracket_type', $branch);
                }
            })
            ->max('round');

        if ($maxRound === null || $roundNumber <= 0) {
            return "Vòng {$roundNumber}";
        }

        $diff = (int) $maxRound - $roundNumber;
        if ($diff < 0) {
            return "Vòng {$roundNumber}";
        }

        return match ($diff) {
            0 => 'Chung kết',
            1 => 'Bán kết',
            2 => 'Tứ kết',
            default => 'Vòng 1/' . (2 ** $diff),
        };
    }

    /**
     * Format đầy đủ tên trận đấu theo chuẩn:
     * "Giải <tên giải> - <Vòng> <STT trận> (trừ Chung kết / Tranh hạng Ba)"
     *
     * Ví dụ:
     *  - Giải ABC - Bảng A Trận 1
     *  - Giải ABC - Bảng B Trận 2
     *  - Giải ABC - Tứ kết 1
     *  - Giải ABC - Bán kết 2
     *  - Giải ABC - Chung kết
     *  - Giải ABC - Tranh hạng Ba
     */
    private function formatNameOfMatch(): ?string
    {
        $tournamentType = $this->tournamentType;
        $tournamentName = trim((string) ($tournamentType?->tournament?->name ?? ''));
        if ($tournamentName === '') {
            return $this->name_of_match;
        }

        $prefix = preg_match('/^giải\s+/iu', $tournamentName)
            ? $tournamentName
            : "Giải {$tournamentName}";

        // 1. Trận tranh hạng Ba
        if ((bool) $this->is_third_place) {
            return "{$prefix} - Tranh hạng Ba";
        }

        // 2. Trận vòng bảng (có group_id)
        if ($this->group_id) {
            $rawGroup = trim((string) ($this->group?->name ?? ''));
            $groupLabel = $rawGroup !== ''
                ? (preg_match('/^bảng\b/iu', $rawGroup) ? $rawGroup : "Bảng {$rawGroup}")
                : 'Vòng bảng';

            $siblingIds = Matches::where('tournament_type_id', $this->tournament_type_id)
                ->where('group_id', $this->group_id)
                ->where('is_bye', false)
                ->where(fn ($q) => $q->whereNull('leg')->orWhere('leg', 1))
                ->orderBy('id')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $matchOrder = $this->resolveMatchOrder($siblingIds);

            return "{$prefix} - {$groupLabel} Trận {$matchOrder}";
        }

        // 3. Trận vòng loại trực tiếp / Round Robin (không có group_id)
        $roundSiblingIds = Matches::where('tournament_type_id', $this->tournament_type_id)
            ->whereNull('group_id')
            ->where('round', $this->round)
            ->where('is_bye', false)
            ->where(fn ($q) => $q->whereNull('is_third_place')->orWhere('is_third_place', false))
            ->where(fn ($q) => $q->whereNull('leg')->orWhere('leg', 1))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $pairCount = max(1, count($roundSiblingIds));
        $matchOrder = $this->resolveMatchOrder($roundSiblingIds);
        $format = (int) ($tournamentType?->format ?? TournamentType::FORMAT_ELIMINATION);

        if ($format === TournamentType::FORMAT_ROUND_ROBIN) {
            return "{$prefix} - Vòng {$this->round} Trận {$matchOrder}";
        }

        // Trận Chung kết (1 cặp duy nhất trong vòng cuối)
        if ($pairCount === 1) {
            return "{$prefix} - Chung kết";
        }

        $roundLabel = app(BracketService::class)->getRoundName((int) $this->round, $pairCount, $format);

        return "{$prefix} - {$roundLabel} {$matchOrder}";
    }

    /**
     * Xác định STT (1-based) của trận hiện tại trong danh sách các trận cùng bảng / cùng vòng.
     *
     * @param  int[]  $siblingIds
     */
    private function resolveMatchOrder(array $siblingIds): int
    {
        $idx = array_search((int) $this->id, $siblingIds, true);
        if ($idx !== false) {
            return $idx + 1;
        }

        // Trường hợp trận là leg >= 2, tìm leg 1 của cùng cặp đấu
        if ((int) ($this->leg ?? 1) > 1 && $this->home_team_id && $this->away_team_id) {
            $leg1Id = Matches::where('tournament_type_id', $this->tournament_type_id)
                ->where('round', $this->round)
                ->where('group_id', $this->group_id)
                ->where('leg', 1)
                ->where(function ($q) {
                    $q->where(function ($sub) {
                        $sub->where('home_team_id', $this->home_team_id)
                            ->where('away_team_id', $this->away_team_id);
                    })->orWhere(function ($sub) {
                        $sub->where('home_team_id', $this->away_team_id)
                            ->where('away_team_id', $this->home_team_id);
                    });
                })
                ->value('id');

            if ($leg1Id !== null) {
                $legIdx = array_search((int) $leg1Id, $siblingIds, true);
                if ($legIdx !== false) {
                    return $legIdx + 1;
                }
            }
        }

        return 1;
    }
}
