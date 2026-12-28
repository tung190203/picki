<?php

namespace App\Http\Resources;

use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ListMiniTournamentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $participants = $this->relationLoaded('participants') ? $this->participants : collect();

        if ($this->relationLoaded('participants')) {
            $hasGuest = $participants->contains(
                fn ($p) => (bool) $p->is_guest && (bool) $p->is_confirmed && $p->declined_at === null
            );
        } else {
            $hasGuest = $this->participants()
                ->where('is_guest', true)
                ->where('is_confirmed', true)
                ->whereNull('declined_at')
                ->exists();
        }
        $isCasual = in_array($this->play_mode, [MiniTournament::PLAY_MODE_CASUAL, 'casual'], true);
        $isRated = !$hasGuest && !$isCasual;

        $posterUrl = $this->poster;
        if ($posterUrl && !str_starts_with($posterUrl, 'http')) {
            $posterUrl = asset('storage/' . ltrim($posterUrl, '/'));
        }

        $data = [
            'id' => $this->id,
            'club_id' => $this->club_id,
            'poster' => $posterUrl,
            'start_time' => $this->start_time ? $this->start_time->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s') : null,
            'end_time' => $this->end_time ? $this->end_time->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s') : null,
            'duration' => $this->duration,
            'sport' => new SportResource($this->whenLoaded('sport')),
            'name' => $this->name,
            'description' => $this->description,
            'competition_location' => new CompetitionLocationResource($this->whenLoaded('competitionLocation')),
            'club' => ($this->whenLoaded('club') && $this->club && $this->club->is_public !== false)
                ? new ClubResource($this->club)
                : null,
            'status' => $this->status,
            'status_text' => $this->status_text,
            'lifecycle_status' => $this->lifecycle_status ?? match ((int) $this->status) {
                MiniTournament::STATUS_DRAFT => MiniTournament::LIFECYCLE_DRAFT,
                MiniTournament::STATUS_CLOSED => MiniTournament::LIFECYCLE_CLOSED,
                MiniTournament::STATUS_CANCELLED => MiniTournament::LIFECYCLE_CANCELLED,
                default => MiniTournament::LIFECYCLE_PUBLISHED,
            },
            'pending_counts' => $this->resource instanceof MiniTournament ? $this->resource->pending_counts : null,
            'is_completed' => in_array((int) $this->status, [MiniTournament::STATUS_CLOSED, MiniTournament::STATUS_CANCELLED], true),
            'has_fee' => $this->has_fee,
            'fee_amount' => $this->fee_amount,
            'gender' => $this->gender,
            'gender_text' => $this->gender_text,
            'max_players' => $this->max_players,
            'play_mode' => $this->play_mode,
            'has_guest' => $hasGuest,
            'is_rated' => $isRated,
            'format' => $this->format,
            'match_format' => $this->match_format ?: null,
            'session_status' => $this->session_status,
            'is_session_started' => $this->is_session_started,
            'apply_rule' => $this->apply_rule,
            'staff' => $this->whenLoaded('staff', function () {
                return $this->buildStaffPayload();
            }),
            'participants' => MiniParticipantResource::collection($participants),
            'matches' => $this->whenLoaded('matches', function () {
                return MiniMatchResource::collection($this->matches);
            }),
            'all_users' => UserListResource::collection($this->all_users ?? collect()),

            // Club fund integration
            'use_club_fund' => $this->use_club_fund,
            'included_in_club_fund' => $this->included_in_club_fund,
            'club_fund_collection_id' => $this->club_fund_collection_id,
            'zalo_link' => $this->zalo_link,

            // Current user participation
            'is_joined' => auth()->check()
                ? $participants->contains('user_id', auth()->id())
                : false,
        ];

        // Include game rule fields only if apply_rule is true
        if ($this->apply_rule) {
            $data['set_number'] = $this->set_number;
            $data['base_points'] = $this->base_points;
            $data['points_difference'] = $this->points_difference;
            $data['max_points'] = $this->max_points;
        }

        return $data;
    }

    /**
     * Build staff payload với 3 key rõ ràng (Admin/BTC/Trọng tài).
     */
    protected function buildStaffPayload(): array
    {
        $organizers = collect();
        $staffs = collect();
        $referees = collect();

        foreach ($this->staff as $user) {
            $role = (int) ($user->pivot->role ?? 0);
            $resource = (new MiniTournamentStaffResource($user))->resolve();

            if ($role === MiniTournamentStaff::ROLE_ADMIN) {
                $organizers->push($resource);
            } elseif ($role === MiniTournamentStaff::ROLE_STAFF) {
                $staffs->push($resource);
            } elseif ($role === MiniTournamentStaff::ROLE_REFEREE) {
                $referees->push($resource);
            }
        }

        return [
            'organizer' => $organizers->values(),
            'staff' => $staffs->values(),
            'referee' => $referees->values(),
        ];
    }
}
