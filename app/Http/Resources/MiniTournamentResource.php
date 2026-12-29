<?php

namespace App\Http\Resources;

use App\Http\Resources\Club\ClubFundCollectionResource;
use App\Models\MiniTournament;
use App\Models\MiniTournamentDuty;
use App\Models\MiniTournamentStaff;
use App\Models\User;
use App\Services\EventEditGuardService;
use App\Services\MiniTournamentService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Schema;

class MiniTournamentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $model = $this->resource;
        $participants = ($model instanceof Model && $model->relationLoaded('participants'))
            ? $model->participants
            : collect();

        $guard = app(EventEditGuardService::class);
        $deleteBlockReason = $guard->deletionBlockReason($model);

        if ($participants->isNotEmpty()) {
            app(MiniTournamentService::class)
                ->loadPlayedMatchesForParticipants($participants, $this->id);
        }

        $qrUrl = $this->qr_code_url;
        if ($qrUrl && !str_starts_with($qrUrl, 'http')) {
            $qrUrl = asset('storage/' . ltrim($qrUrl, '/'));
        }

        $posterUrl = $this->poster;
        if ($posterUrl && !str_starts_with($posterUrl, 'http')) {
            $posterUrl = asset('storage/' . ltrim($posterUrl, '/'));
        }

        $currentUserId = $request->user()?->id;

        if ($model instanceof Model && $model->relationLoaded('participants')) {
            $hasGuest = $participants->contains(
                fn ($p) => (bool) $p->is_guest && (bool) $p->is_confirmed && $p->declined_at === null
            );
        } elseif ($model instanceof Model && method_exists($model, 'participants')) {
            $hasGuest = $model->participants()
                ->where('is_guest', true)
                ->where('is_confirmed', true)
                ->whereNull('declined_at')
                ->exists();
        } else {
            $hasGuest = false;
        }
        $isCasual = in_array($this->play_mode, [MiniTournament::PLAY_MODE_CASUAL, 'casual'], true);
        $isRated = !$hasGuest && !$isCasual;

        // Tính has_invitation: user hiện tại có lời mời đang chờ (is_invited=true, is_confirmed=false, chưa declined)
        $hasInvitation = false;
        $invitedBy = null;
        if ($currentUserId) {
            $myParticipant = $participants->first(fn ($p) => (int) $p->user_id === (int) $currentUserId
                && (bool) $p->is_invited === true
                && (bool) $p->is_confirmed === false
                && $p->declined_at === null
            );
            if ($myParticipant) {
                $hasInvitation = true;
                // Load invitedBy relation nếu chưa loaded
                if ($myParticipant->relationLoaded('invitedBy') && $myParticipant->invitedBy) {
                    $invitedBy = new UserListResource($myParticipant->invitedBy);
                } elseif ($myParticipant->invited_by) {
                    $inviter = User::find($myParticipant->invited_by);
                    if ($inviter) {
                        $invitedBy = new UserListResource($inviter);
                    }
                }
            }
        }

        $data = [
            'id' => $this->id,
            'club_id' => $this->club_id,
            'poster' => $posterUrl,
            'sport' => new SportResource($this->whenLoaded('sport')),
            'name' => $this->name,
            'description' => $this->description,
            'play_mode' => $this->play_mode,
            'play_mode_text' => match ($this->play_mode) {
                MiniTournament::PLAY_MODE_CASUAL, 'casual' => 'Giải trí',
                MiniTournament::PLAY_MODE_COMPETITION, 'competition' => 'Thi đấu',
                MiniTournament::PLAY_MODE_PRACTICE, 'practice' => 'Luyện tập',
                default => null,
            },
            'format' => $this->format,
            'format_text' => match ($this->format) {
                MiniTournament::FORMAT_SINGLE, 'single' => 'Đánh đơn',
                MiniTournament::FORMAT_DOUBLE, 'double' => 'Đánh đôi',
                MiniTournament::FORMAT_MENS_DOUBLES, 'mens_doubles' => 'Đánh đôi nam',
                MiniTournament::FORMAT_WOMENS_DOUBLES, 'womens_doubles' => 'Đánh đôi nữ',
                MiniTournament::FORMAT_MIXED, 'mixed' => 'Đánh đôi nam nữ',
                default => null,
            },
            'club' => ($this->whenLoaded('club') && $this->club && $this->club->is_public !== false)
                ? new ClubResource($this->club)
                : null,

            // Updated time fields (converted to GMT+7)
            'start_time' => $this->start_time ? $this->start_time->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s') : null,
            'end_time' => $this->end_time ? $this->end_time->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s') : null,
            'duration' => $this->duration,

            'competition_location' => new CompetitionLocationResource($this->whenLoaded('competitionLocation')),
            'created_by' => new UserResource($this->whenLoaded('creator')),
            'is_private' => $this->is_private,

            // Updated fee fields
            'has_fee' => $this->has_fee,
            'auto_split_fee' => $this->auto_split_fee,
            'fee_amount' => $this->fee_amount,
            'fee_description' => $this->fee_description,
            'qr_code_url' => $qrUrl,
            'payment_account_id' => $this->payment_account_id,
            // Computed fee properties
            'fee_per_person' => $this->fee_per_person,
            'total_fee_expected' => $this->total_fee_expected,
            'final_fee_per_person' => $this->final_fee_per_person,
            'auto_payment_created' => (bool) $this->auto_payment_created,

            'max_players' => $this->max_players,

            // Rating
            'min_rating' => $this->min_rating,
            'max_rating' => $this->max_rating,
            'has_guest' => $hasGuest,
            'is_rated' => $isRated,

            // Gender (replaced gender_policy)
            'gender' => $this->gender,
            'gender_text' => $this->gender_text,

            // Updated new fields
            'apply_rule' => $this->apply_rule,
            'allow_cancellation' => $this->allow_cancellation,
            'cancellation_duration' => $this->cancellation_duration,
            'auto_approve' => $this->auto_approve,
            'allow_participant_add_friends' => $this->allow_participant_add_friends,

            'status' => $this->status,
            'status_text' => $this->status_text,
            'lifecycle_status' => $this->lifecycle_status ?? match ((int) $this->status) {
                MiniTournament::STATUS_DRAFT => MiniTournament::LIFECYCLE_DRAFT,
                MiniTournament::STATUS_CLOSED => MiniTournament::LIFECYCLE_CLOSED,
                MiniTournament::STATUS_CANCELLED => MiniTournament::LIFECYCLE_CANCELLED,
                default => MiniTournament::LIFECYCLE_PUBLISHED,
            },
            'started_at_actual' => $this->started_at_actual?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
            'closed_at_actual' => $this->closed_at_actual?->timezone('Asia/Ho_Chi_Minh')->format('Y-m-d\TH:i:s'),
            'invite_auto_join' => (bool) ($this->invite_auto_join ?? true),
            'scoring_mode' => $this->scoring_mode ?? MiniTournament::SCORING_MODE_OWNER_ONLY,
            'treasurer_user_id' => $this->treasurer_user_id,
            'coordinator_user_id' => $this->coordinator_user_id,
            'branding' => $this->branding,
            'series_occurrence_index' => $this->series_occurrence_index,
            'is_series_customized' => (bool) ($this->is_series_customized ?? false),
            'public_slug' => $this->public_slug,
            'pending_counts' => $model instanceof MiniTournament ? $model->pending_counts : null,
            'is_completed' => $this->is_completed,

            // Quyền sửa / xoá: đã hoàn thành → khoá cả hai; đã thu tiền hoặc
            // đã nhập trận → chỉ sửa thông tin chung, không xoá.
            'can_edit' => !$guard->isUpdateLocked($model),
            'can_delete' => $deleteBlockReason === null,
            'delete_block_reason' => $deleteBlockReason,

            // Invitation info for current user
            'has_invitation' => $hasInvitation,
            'invited_by' => $invitedBy,

            'staff' => $this->whenLoaded('staff', function () {
                return $this->buildStaffPayload();
            }),
            'duties' => $model instanceof MiniTournament && Schema::hasTable('mini_tournament_duties')
                ? MiniTournamentDuty::with('user:id,full_name,avatar_url')
                    ->where('mini_tournament_id', $model->id)
                    ->get()
                    ->groupBy('user_id')
                    ->map(function ($rows, $uid) {
                        $u = $rows->first()?->user;

                        return [
                            'user_id' => (int) $uid,
                            'user' => $u ? [
                                'id' => $u->id,
                                'full_name' => $u->full_name,
                                'avatar_url' => $u->avatar_url,
                            ] : null,
                            'duties' => $rows->pluck('duty')->values()->all(),
                        ];
                    })
                    ->values()
                    ->all()
                : [],
            'participants' => MiniParticipantResource::collection($participants),
            'matches' => $this->whenLoaded('matches', function () use ($model) {
                $this->matches->each(fn ($m) => $m->setRelation('miniTournament', $model));

                return MiniMatchResource::collection($this->matches);
            }),
            'all_users' => UserListResource::collection($this->all_users ?? collect()),
            'fund_collection' => new ClubFundCollectionResource(
                $this->whenLoaded('fundCollection')
            ),

            // Match format & session
            'match_format' => $this->match_format ?: null,
            'session_status' => $this->session_status,
            'is_session_started' => $this->is_session_started,
            'can_update_match_format' => $model->canUpdateMatchFormat(),

            // Recurring schedule
            // Same format as clubs: { period, week_days, recurring_date }
            'recurring_schedule' => $this->recurring_schedule,
            'recurrence_series_id' => $this->recurrence_series_id,
            'recurrence_series_cancelled_at' => $this->recurrence_series_cancelled_at,

            // Club fund integration
            'use_club_fund' => $this->use_club_fund,
            'included_in_club_fund' => $this->included_in_club_fund,
            'creator_join' => $this->creator_join,
            'club_fund_collection_id' => $this->club_fund_collection_id,

            // Current user participation
            'is_joined' => auth()->check()
                ? $participants->contains('user_id', auth()->id())
                : false,
            'zalo_link' => $this->zalo_link,
            'main_phone' => $this->main_phone,
            'sub_phone' => $this->sub_phone,
        ];

        // Include game rule fields only if apply_rule is true
        if ($this->apply_rule) {
            $data['set_number'] = $this->set_number;
            $data['base_points'] = $this->base_points;
            $data['points_difference'] = $this->points_difference;
            $data['max_points'] = $this->max_points;
        }

        // Spec v2: Kèo riêng tư — người ngoài không nhận được tên sân, danh sách người chơi, SĐT/Zalo
        if ($model instanceof MiniTournament && (bool) $model->is_private && !$model->canView($currentUserId)) {
            $data['competition_location'] = null;
            $data['participants'] = [];
            $data['all_users'] = [];
            $data['main_phone'] = null;
            $data['sub_phone'] = null;
            $data['zalo_link'] = null;
        }

        return $data;
    }

    /**
     * Build staff payload với 3 key rõ ràng theo plan RBAC v2:
     *  - organizer (Admin, role=1)
     *  - staff    (BTC, role=2)
     *  - referee  (Trọng tài, role=3)
     *
     * Đổi từ dạng số nhiều (organizers/staffs/referees) sang số ít
     * cho đồng bộ với Flutter model và docs FE.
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

        // (Đã bỏ block thành viên ảo — CLB guest giờ là User.is_guest, đã có user_id thật
        //  và đã được load qua `staff` (belongsToMany) phía trên)

        return [
            'organizer' => $organizers->values(),
            'staff' => $staffs->values(),
            'referee' => $referees->values(),
        ];
    }
}
