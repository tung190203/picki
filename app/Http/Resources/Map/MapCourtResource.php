<?php

namespace App\Http\Resources\Map;

use App\Models\MiniTournament;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MapCourtResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'name'            => $this->name,
            'image'           => $this->image,
            'latitude'        => $this->latitude,
            'longitude'       => $this->longitude,
            'address'         => $this->address,
            'phone'           => $this->phone,
            'opening_time'    => $this->opening_time,
            'closing_time'    => $this->closing_time,
            'note_booking'    => $this->note_booking,
            'website'         => $this->website,
            'number_of_yards' => $this->whenLoaded('competitionLocationYards', fn() => $this->competitionLocationYards->count()),
            'sport'           => $this->whenLoaded('sports', function () {
                $sport = $this->sports->first();
                return $sport ? [
                    'id'   => $sport->id,
                    'name' => $sport->name,
                    'icon' => $sport->icon,
                ] : null;
            }),
            'distance'     => $this->when(isset($this->distance), fn() => round($this->distance, 1)),
            'marker_type'  => 'court',
            'active_matches_count' => $this->when(
                $this->relationLoaded('miniTournaments'),
                fn() => $this->miniTournaments->where('status', MiniTournament::STATUS_OPEN)->count(),
                $this->active_matches_count ?? 0
            ),
            'active_tournaments_count' => $this->when(
                $this->relationLoaded('tournaments'),
                fn() => $this->tournaments->where('status', Tournament::OPEN)->count(),
                $this->active_tournaments_count ?? 0
            ),
        ];
    }
}
