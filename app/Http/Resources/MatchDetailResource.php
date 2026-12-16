<?php

namespace App\Http\Resources;

use App\Models\Matches;
use App\Models\TournamentType;
use App\Services\TournamentScoringTypeInferrer;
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

        // ✅ ROUND LẤY TRỰC TIẾP
        $roundNumber = $this->round;
        $roundName = "Vòng {$roundNumber}";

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
                            'court' => $this->court ?? $this->tournamentCourt?->sort_order,
                            'court_id' => $this->court_id,
                            'court_name' => $this->tournamentCourt?->name,
                            'scheduled_at' => $this->scheduled_at,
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

                        $legs = Matches::with(['results', 'referee', 'legReferee', 'tournamentCourt'])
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
                                    'court' => $match->court ?? $match->tournamentCourt?->sort_order,
                                    'court_id' => $match->court_id,
                                    'court_name' => $match->tournamentCourt?->name,
                                    'scheduled_at' => $match->scheduled_at,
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
            'name_of_match' => $this->name_of_match,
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
}
