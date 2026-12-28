<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

class MiniMatchResource extends JsonResource
{
    private static array $extraPlayerFlags = [];

    public static function setExtraPlayerFlags(array $flags): void
    {
        self::$extraPlayerFlags = $flags;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    private function buildTeam($team): ?array
    {
        if (!($team instanceof MissingValue) && $team !== null && $team->id !== null) {
            return (new MiniTeamResource($team))
                ->forMiniTournament($this->mini_tournament_id)
                ->toArray(request());
        }

        return null;
    }

    public function toArray(Request $request): array
    {
        $groupedResults = [];
        if ($this->relationLoaded('results')) {
            $groupedResults = $this->results
                ->groupBy('set_number')
                ->mapWithKeys(function ($set, $setNumber) {
                    return [
                        "set{$setNumber}" => MiniMatchResultResource::collection($set),
                    ];
                })->toArray();
        }

        $team1Data = $this->buildTeam($this->whenLoaded('team1'));
        $team2Data = $this->buildTeam($this->whenLoaded('team2'));

        $hasAnchor = false;
        if ($this->relationLoaded('team1') && $this->team1 !== null && !($this->team1 instanceof MissingValue)) {
            foreach ($this->team1->members->pluck('user') as $user) {
                if ($user && ($user->is_anchor || ($user->total_matches_has_anchor ?? 0) >= 10)) {
                    $hasAnchor = true;
                    break;
                }
            }
        }
        if (!$hasAnchor && $this->relationLoaded('team2') && $this->team2 !== null && !($this->team2 instanceof MissingValue)) {
            foreach ($this->team2->members->pluck('user') as $user) {
                if ($user && ($user->is_anchor || ($user->total_matches_has_anchor ?? 0) >= 10)) {
                    $hasAnchor = true;
                    break;
                }
            }
        }

        return [
            'id' => $this->id,
            'name' => $this->name,
            'mini_tournament_id' => $this->mini_tournament_id,
            'round_number' => $this->round_number,
            'club_id' => $this->miniTournament?->club_id,
            'club' => ($this->relationLoaded('miniTournament') && $this->miniTournament?->relationLoaded('club') && $this->miniTournament?->club && $this->miniTournament?->club->is_public !== false)
                ? new ClubResource($this->miniTournament->club)
                : null,
            'team1' => $team1Data,
            'team2' => $this->is_bye ? null : $team2Data,
            'status' => $this->status,
            'team_win_id' => $this->team_win_id,
            'results_by_sets' => $groupedResults,
            'competition_location' => $this->whenLoaded('miniTournament', function () {
                return optional(optional($this->miniTournament)->competitionLocation)?->only(['id', 'name', 'latitude', 'longitude']);
            }),
            'has_anchor' => $hasAnchor,
            'is_bye' => (bool) $this->is_bye,
            'court_number' => $this->court_number,
            'disable_scoring' => (bool) $this->disable_scoring,
            'team1_confirm' => (bool) $this->team1_confirm,
            'team2_confirm' => (bool) $this->team2_confirm,
            'match_version' => (int) ($this->match_version ?? 1),
            'score_reported_by' => $this->score_reported_by,
            'score_reported_at' => $this->score_reported_at?->toIso8601String(),
            'score_report_note' => $this->score_report_note,
            'is_extra_players' => self::$extraPlayerFlags[$this->id] ?? [],
        ];
    }
}
