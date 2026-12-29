<?php

namespace App\Http\Resources;

use App\Models\MiniTournamentDuty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Schema;

class MiniParticipantResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'is_confirmed' => (bool) $this->is_confirmed,
            'self_confirmed' => (bool) ($this->self_confirmed ?? true),
            'is_invited' => (bool) $this->is_invited,
            'invited_by' => $this->invited_by,
            'invited_by_user' => new UserListResource($this->whenLoaded('invitedBy')),
            'payment_status' => $this->payment_status?->value,
            'payment_status_label' => $this->payment_status?->label(),
            'joined_at' => $this->created_at->format('d-m-Y'),
            'user' => $this->is_guest
                ? ($this->user
                    ? [
                        'id' => $this->user->id,
                        'name' => $this->user->full_name,
                        'avatar_url' => $this->user->avatar_url,
                        'is_guest' => (bool) $this->user->is_guest,
                    ]
                    : [
                        'id' => null,
                        'name' => (string) ($this->guest_name ?? ''),
                        'avatar_url' => $this->guest_avatar,
                        'is_guest' => (bool) $this->is_guest,
                    ])
                : new UserListResource($this->whenLoaded('user')),
            // Guest fields
            'is_guest' => (bool) $this->is_guest,
            'guest_name' => $this->when($this->is_guest, $this->guest_name),
            'guest_phone' => $this->when($this->is_guest, $this->guest_phone),
            'avatar_url' => $this->user?->avatar_url,
            'guest_avatar' => $this->when($this->is_guest, $this->guest_avatar),
            'guarantor' => new UserListResource($this->whenLoaded('guarantor')),
            'guarantor_user_id' => $this->when($this->is_guest, $this->guarantor_user_id),
            'guarantor_name' => $this->when($this->is_guest, fn () => $this->guarantor?->full_name),
            'guarantor_participant_id' => $this->when($this->is_guest, function () {
                // ponytail: dùng map đã batch ở controller, chỉ query khi thiếu (giữ nguyên response).
                if ($this->getAttribute('_guarantor_participant_id') !== null || array_key_exists('_guarantor_participant_id', $this->getAttributes())) {
                    return $this->getAttribute('_guarantor_participant_id');
                }
                if (!$this->relationLoaded('miniTournament') && !$this->relationLoaded('guarantor')) {
                    return null;
                }

                return $this->guarantor
                    ? $this->miniTournament
                        ->participants()
                        ->where('user_id', $this->guarantor_user_id)
                        ->value('id')
                    : null;
            }),
            'estimated_level' => $this->when(
                $this->is_guest,
                fn () => $this->estimated_level !== null ? (float) $this->estimated_level : null
            ),
            'is_pending_confirmation' => $this->when($this->is_guest, (bool) $this->is_pending_confirmation),
            'is_absent' => (bool) $this->is_absent,
            'checked_in_at' => $this->checked_in_at?->format('d-m-Y H:i'),
            'is_declined' => $this->declined_at !== null,
            'slot_status' => $this->slot_status ?? ($this->is_confirmed ? 'confirmed' : ($this->is_invited ? 'invited' : 'pending')),
            'waitlist_position' => $this->waitlist_position,
            'attendance_status' => $this->attendance_status ?? ($this->is_absent ? 'absent' : ($this->checked_in_at ? 'arrived' : 'not_arrived')),
            'guest_scope' => $this->guest_scope ?? 'event_only',
            'match_tier' => $this->match_tier,
            'duties' => $this->user_id && Schema::hasTable('mini_tournament_duties')
                ? MiniTournamentDuty::where('mini_tournament_id', $this->mini_tournament_id)
                    ->where('user_id', $this->user_id)
                    ->pluck('duty')
                    ->values()
                    ->all()
                : [],
            'player_group' => $this->player_group,
            'modified_score' => $this->modified_score,
            'modify_gender' => $this->modify_gender,
            'modified_avatar' => $this->modified_avatar,
            'effective_score' => $this->effective_score,
            'played_matches' => $this->played_matches,
        ];
    }
}
