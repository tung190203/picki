<?php

namespace App\Http\Resources\Admin;

use App\Http\Resources\FacilityResource;
use App\Http\Resources\LocationResource;
use App\Http\Resources\SportResource;
use App\Http\Resources\UserResource;
use App\Models\CompetitionLocationYard;
use App\Models\MiniTournament;
use App\Models\Tournament;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminCompetitionLocationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $now = Carbon::now();

        $activeMiniTournaments = $this->relationLoaded('miniTournaments')
            ? $this->miniTournaments->filter(function ($t) use ($now) {
                if ($t->status !== MiniTournament::STATUS_OPEN) {
                    return false;
                }
                if ($t->session_status === MiniTournament::SESSION_STATUS_FINISHED) {
                    return false;
                }
                if ($t->relationLoaded('matches') && $t->is_completed) {
                    return false;
                }
                if ($t->end_time !== null) {
                    return $t->end_time->gte($now);
                }

                return $t->start_time === null || $t->start_time->gte($now->copy()->startOfDay());
            })->values()
            : collect();

        $activeTournaments = $this->relationLoaded('tournaments')
            ? $this->tournaments->filter(function ($t) use ($now) {
                if ($t->status !== Tournament::OPEN) {
                    return false;
                }
                if ($t->relationLoaded('tournamentTypes') && $t->is_completed) {
                    return false;
                }
                if ($t->end_date !== null) {
                    $end = Carbon::parse($t->end_date);
                    if ($end->format('H:i:s') === '00:00:00') {
                        return $end->endOfDay()->gte($now);
                    }

                    return $end->gte($now);
                }

                return $t->start_date === null || Carbon::parse($t->start_date)->endOfDay()->gte($now);
            })->values()
            : collect();

        $activeMatchesCount = $activeMiniTournaments->count();
        $activeTournamentsCount = $activeTournaments->count();

        $summary = sprintf(
            'Đang có %d kèo - %d giải đấu',
            $activeMatchesCount,
            $activeTournamentsCount
        );

        return [
            'id' => $this->id,
            'location_id' => $this->location_id,
            'location' => new LocationResource($this->whenLoaded('location')),
            'name' => $this->name,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'image' => $this->image,
            'image_url' => $this->image ? (str_starts_with($this->image, 'http') ? $this->image : asset($this->image)) : null,
            'address' => $this->address,
            'phone' => $this->phone,
            'opening_time' => $this->opening_time,
            'closing_time' => $this->closing_time,
            'note_booking' => $this->note_booking,
            'website' => $this->website,
            'sports' => SportResource::collection($this->whenLoaded('sports')),
            'yard_types' => $this->whenLoaded('competitionLocationYards', function () {
                return $this->competitionLocationYards->pluck('yard_type')->unique()->map(function ($type) {
                    return [
                        'type' => $type,
                        'name' => match ($type) {
                            CompetitionLocationYard::TYPE_INDOOR => 'Trong nhà',
                            CompetitionLocationYard::TYPE_OUTDOOR => 'Ngoài trời',
                            CompetitionLocationYard::TYPE_PRIVATE_RENTAL => 'Thuê riêng',
                            CompetitionLocationYard::TYPE_PAY_FEE => 'Đóng phí',
                            CompetitionLocationYard::TYPE_ROOF => 'Mái che',
                            default => 'Unknown',
                        },
                    ];
                })->values();
            }),
            'yards' => $this->whenLoaded('competitionLocationYards', function () {
                return $this->competitionLocationYards->map(function ($yard) {
                    return [
                        'id' => $yard->id,
                        'yard_number' => $yard->yard_number,
                        'yard_type' => $yard->yard_type,
                        'yard_type_name' => $yard->yard_type_name,
                    ];
                })->values();
            }),
            'facilities' => FacilityResource::collection($this->whenLoaded('facilities')),

            'status' => $this->status,
            'is_banned' => (bool) ($this->is_banned ?? false),

            'active_matches_count' => $activeMatchesCount,
            'active_tournaments_count' => $activeTournamentsCount,

            'active_tournaments' => $activeTournaments->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'type' => 'tournament',
                'status' => $t->status,
                'start_date' => $t->start_date
                    ? Carbon::parse($t->start_date)->format('Y-m-d')
                    : null,
                'created_by' => new UserResource($t->creator),
            ])->values(),

            'active_mini_tournaments' => $activeMiniTournaments->map(fn ($t) => [
                'id' => $t->id,
                'name' => $t->name,
                'status' => $t->status,
                'start_date' => $t->start_time?->format('Y-m-d'),
                'created_by' => new UserResource($t->creator),
            ])->values(),

            'summary' => $summary,

            'created_by' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'full_name' => $this->creator->full_name,
                'avatar_url' => $this->creator->avatar_url,
            ] : null),

            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
