<?php

namespace App\Http\Resources\Map;

use App\Http\Resources\UserSportResource;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MapTournamentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $location = $this->whenLoaded('competitionLocation');
        $club = $this->whenLoaded('club');
        $participants = $this->whenLoaded('participants');
        $teams = $this->whenLoaded('teams');
        $createdBy = $this->whenLoaded('createdBy');

        $participantsCount = (int) ($this->participants_count ?? $participants?->count() ?? 0);

        return [
            'id'           => $this->id,
            'club_id'     => $this->club_id,
            'is_private'  => (bool) $this->is_private,
            'name'         => $this->name,
            'type'         => 'tournament',
            'poster'       => $this->poster_url,
            'description'  => $this->description,
            'start_date'   => $this->start_date,
            'starts_at'    => $this->start_date,
            'start_time'   => $this->start_date ? Carbon::parse($this->start_date)->format('H:i') : null,
            'end_date'     => $this->end_date,
            'status'       => $this->status,
            'has_fee'      => $this->has_fee,
            'fee_amount'   => $this->has_fee ? (float) $this->fee_amount : null,
            'max_players'  => $this->max_player,
            'max_team'       => $this->max_team,
            'participated_team' => $teams ? $teams->filter(fn($t) => (($t->members_count ?? 0) + ($t->guest_members_count ?? 0)) >= 2)->count() : 0,
            'sports'      => $this->whenLoaded('sports', fn() =>
                UserSportResource::collection($this->sports)
            ),
            'competition_location' => $location ? [
                'id'       => $location->id,
                'name'     => $location->name,
                'latitude' => $location->latitude,
                'longitude'=> $location->longitude,
                'address'  => $location->address,
            ] : null,
            // Flat geo fields
            'lat'            => $location?->latitude,
            'lng'            => $location?->longitude,
            'location_name' => $location?->name,
            'address'       => $location?->address,
            // Nested club
            'club' => $club ? [
                'id'   => $club->id,
                'name' => $club->name,
            ] : null,
            // Creator
            'created_by' => $createdBy ? [
                'id'         => $createdBy->id,
                'name'       => $createdBy->full_name,
                'avatar_url' => $createdBy->avatar_url,
                'gender'     => $createdBy->gender,
            ] : null,
            'slot_status'   => $this->computeSlotStatus(),
            'distance'      => is_numeric($this->distance) ? round((float) $this->distance, 1) : null,
            'marker_type'   => 'tournament',
            // Membership — use preloaded batch data to avoid N+1
            'is_joined'     => $this->preloaded_is_joined ?? $this->isJoinedBy(auth()->id()),
            'is_registered' => $this->preloaded_is_registered ?? $this->isRegisteredBy(auth()->id()),
        ];
    }

    private function computeSlotStatus(): string
    {
        $max = (int) $this->max_player;
        if ($max <= 0) {
            $max = (int) $this->player_per_team * (int) $this->max_team;
        }
        $current = (int) ($this->participants_count ?? $this->participants?->count() ?? 0);
        $remaining = $max - $current;

        return $remaining > 0 ? 'con_trong' : 'da_day';
    }
}
