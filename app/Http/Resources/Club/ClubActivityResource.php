<?php

namespace App\Http\Resources\Club;

use App\Enums\ClubActivityParticipantStatus;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClubActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'club_id' => $this->club_id,
            'mini_tournament_id' => $this->mini_tournament_id,
            'title' => $this->title,
            'description' => $this->description,
            'type' => $this->type,
            'is_recurring' => $this->recurring_schedule !== null,
            'recurring_schedule' => $this->recurring_schedule,
            'recurrence_series_id' => $this->recurrence_series_id,
            'start_time' => $this->start_time?->format('c'),
            'end_time' => $this->end_time?->format('c'),
            'duration' => $this->duration,
            'cancellation_deadline' => $this->cancellation_deadline?->format('c'),
            'cancellation_deadline_minutes' => $this->cancellation_deadline_minutes,
            'cancellation_deadline_hours' => $this->cancellation_deadline_hours,
            'location' => $this->address,
            'address' => $this->address,
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'reminder_minutes' => $this->reminder_minutes,
            'fee_amount' => $this->fee_amount !== null ? (float) $this->fee_amount : null,
            'fee_description' => $this->fee_description,
            'guest_fee' => $this->guest_fee !== null ? (float) $this->guest_fee : null,
            'penalty_amount' => $this->penalty_amount !== null ? (float) $this->penalty_amount : null,
            'fee_split_type' => $this->fee_split_type?->value ?? 'fixed',
            'allow_member_invite' => (bool) ($this->allow_member_invite ?? false),
            'is_public' => (bool) ($this->is_public ?? true),
            'max_participants' => $this->max_participants !== null ? (int) $this->max_participants : null,
            'collected_amount' => (float) ($this->collected_amount ?? 0),
            'qr_code_url' => $this->qr_code_url,
            // URL dùng chung cho QR check-in và share. User quét/nhấn link → mở web app → FE xử lý redirect theo trạng thái user.
            'check_in_url' => $this->check_in_token
                ? url("/clubs/{$this->club_id}/detail-activity?activityId={$this->id}&token={$this->check_in_token}")
                : null,
            'status' => $this->status,
            'created_by' => $this->created_by,
            'creator_always_join' => (bool) ($this->creator_always_join ?? true),
            'has_transaction' => (bool) ($this->has_transaction ?? false),
            'fund_collection_id' => $this->fundCollection?->id !== null ? (int) $this->fundCollection->id : null,
            'participants_count' => $this->whenLoaded('participants', fn () => $this->participants->count()),
            'accepted_count' => $this->whenLoaded('participants', fn () => $this->participants->where('status', ClubActivityParticipantStatus::Accepted)->count()),
            'attended_count' => $this->whenLoaded('participants', fn () => $this->participants->where('status', ClubActivityParticipantStatus::Attended)->count()),
            'participants' => $this->whenLoaded('participants', fn () => ClubActivityParticipantResource::collection($this->participants)),
            'fund_collection' => $this->whenLoaded('fundCollection', fn () => new ClubFundCollectionResource($this->fundCollection)),
            'creator' => new UserResource($this->whenLoaded('creator')),
            'mini_tournament' => $this->whenLoaded('miniTournament'),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
