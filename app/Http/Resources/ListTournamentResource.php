<?php

namespace App\Http\Resources;

use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ListTournamentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $participants = $this->whenLoaded('participants');

        return [
            'id' => $this->id,
            'poster' => $this->poster_url,
            'name' => $this->name,
            'start_date' => $this->start_date,
            'end_date' => $this->end_date,
            'status' => $this->status,
            'is_private' => (bool) $this->is_private,
            'is_public' => !(bool) $this->is_private,
            'competition_location' => new CompetitionLocationResource($this->whenLoaded('competitionLocation')),
            'description' => $this->description,
            'created_by' => $this->whenLoaded('createdBy', function () {
                return [
                    'id' => $this->createdBy->id,
                    'name' => $this->createdBy->full_name,
                    'avatar_url' => $this->createdBy->avatar_url,
                    'gender' => $this->createdBy->gender,
                ];
            }),
            'club' => $this->whenLoaded('club', function () {
                return [
                    'id' => $this->club->id,
                    'name' => $this->club->name,
                ];
            }),
            'is_joined' => $this->relationLoaded('participants') && auth()->check()
                ? ($this->participants->contains('user_id', auth()->id()) ?? false)
                : false,
            'zalo_link' => $this->zalo_link,
            'max_players' => $this->max_player ?? $this->max_team ?? null,
            'max_participants' => $this->max_player ?? $this->max_team ?? null,
            'participants_count' => ($participants && is_countable($participants)) ? $participants->count() : ($this->participants_count ?? 0),
            'is_completed' => in_array((int) $this->status, [Tournament::CLOSED, Tournament::CANCELLED], true),
        ];
    }
}
