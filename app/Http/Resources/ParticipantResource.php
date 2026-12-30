<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ParticipantResource extends JsonResource
{
    private bool $omitNestedUserSports = false;

    /**
     * Không trả sports trong nested user (member đã có sports ở root — TeamMemberResource).
     */
    public function withoutNestedUserSports(): static
    {
        $clone = clone $this;
        $clone->omitNestedUserSports = true;

        return $clone;
    }

    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->user?->full_name,
            'avatar' => $this->user?->avatar_url,
            'is_confirmed' => (bool) $this->is_confirmed,
            'self_confirmed' => (bool) ($this->self_confirmed ?? true),
            'self_registered' => (bool) ($this->self_registered ?? false),
            'is_guest' => (bool) $this->is_guest,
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
                : ($this->omitNestedUserSports
                    ? (new UserListResource($this->whenLoaded('user')))->withoutSports()
                    : new UserListResource($this->whenLoaded('user'))),
            'guest_name' => $this->when($this->is_guest, $this->guest_name),
            'guest_phone' => $this->when($this->is_guest && $this->canViewerSeeGuestPhone($request), $this->guest_phone),
            'guest_avatar' => $this->when($this->is_guest, $this->guest_avatar),
            'guarantor' => new UserListResource($this->whenLoaded('guarantor')),
            'guarantor_user_id' => $this->when($this->is_guest, $this->guarantor_user_id),
            'guarantor_name' => $this->when($this->is_guest, fn () => $this->guarantor?->full_name),
            'estimated_level' => $this->when($this->is_guest, (float) $this->estimated_level),
            'is_pending_confirmation' => $this->when($this->is_guest, (bool) $this->is_pending_confirmation),
            'checked_in_at' => $this->checked_in_at,
            'is_absent' => (bool) $this->is_absent,
            'payment_status' => $this->payment_status,
            'payment_status_text' => $this->payment_status ? $this->payment_status->label() : null,
            'payment' => new TournamentParticipantPaymentResource($this->whenLoaded('payments')),
            'modified_score' => $this->modified_score,
            'effective_score' => $this->effective_score,
        ];
    }

    private function canViewerSeeGuestPhone(Request $request): bool
    {
        $viewerId = $request->user()?->id ?? auth()->id();
        if (!$viewerId) {
            return false;
        }
        if (User::isAppAdmin((int) $viewerId)) {
            return true;
        }
        if ($this->guarantor_user_id && (int) $this->guarantor_user_id === (int) $viewerId) {
            return true;
        }
        $tournament = $this->relationLoaded('tournament') ? $this->tournament : $this->tournament()->first();
        if (!$tournament) {
            return false;
        }

        return (int) $tournament->created_by === (int) $viewerId
            || $tournament->tournamentStaffs()->where('user_id', $viewerId)->exists();
    }
}
