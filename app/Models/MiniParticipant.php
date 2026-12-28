<?php

namespace App\Models;

use App\Enums\PaymentStatusEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

class MiniParticipant extends Model
{
    use HasFactory, Notifiable, SoftDeletes;

    public const SLOT_INVITED = 'invited';

    public const SLOT_PENDING = 'pending';

    public const SLOT_WAITLIST = 'waitlist';

    public const SLOT_CONFIRMED = 'confirmed';

    public const SLOT_LEFT = 'left';

    public const ATTENDANCE_NOT_ARRIVED = 'not_arrived';

    public const ATTENDANCE_ARRIVED = 'arrived';

    public const ATTENDANCE_LATE = 'late';

    public const ATTENDANCE_ABSENT = 'absent';

    public const ATTENDANCE_LEFT_EARLY = 'left_early';

    public const GUEST_SCOPE_EVENT_ONLY = 'event_only';

    public const GUEST_SCOPE_CLUB = 'club';

    protected $fillable = [
        'mini_tournament_id',
        'type',
        'user_id',
        'team_id',
        'is_confirmed',
        'is_invited',
        'invited_by',
        'declined_at',
        'payment_status',
        'is_guest',
        'guest_name',
        'guest_phone',
        'guest_avatar',
        'guarantor_user_id',
        'estimated_level',
        'is_absent',
        'rating_before',
        'rating_after',
        'rank_before',
        'rank_after',
        'rank_change',
        'checked_in_at',
        'is_pending_confirmation',
        'self_confirmed',
        'player_group',
        'modified_score',
        'modify_gender',
        'match_tier',
        'skip_next_round',
        'modified_avatar',
        'slot_status',
        'waitlist_position',
        'attendance_status',
        'guest_scope',
        'guest_registered_via_web',
        'device_fingerprint',
    ];

    protected $casts = [
        'is_invited' => 'boolean',
        'payment_status' => PaymentStatusEnum::class,
        'is_guest' => 'boolean',
        'is_absent' => 'boolean',
        'guest_registered_via_web' => 'boolean',
        'waitlist_position' => 'integer',
        'rating_before' => 'decimal:2',
        'rating_after' => 'decimal:2',
        'rank_before' => 'integer',
        'rank_after' => 'integer',
        'rank_change' => 'integer',
        'checked_in_at' => 'datetime',
        'declined_at' => 'datetime',
        'is_pending_confirmation' => 'boolean',
        'self_confirmed' => 'boolean',
        'modified_score' => 'decimal:2',
        'modify_gender' => 'integer',
        'match_tier' => 'string',
        'skip_next_round' => 'boolean',
    ];

    const PER_PAGE = 20;

    public function miniTournament()
    {
        return $this->belongsTo(MiniTournament::class);
    }

    // Nếu là user
    public function user()
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    // Team (khi tham gia đấu đôi)
    public function team()
    {
        return $this->belongsTo(MiniTeam::class, 'team_id');
    }

    /**
     * Get the guarantor (người bảo lãnh) for guest participants
     */
    public function guarantor()
    {
        return $this->belongsTo(User::class, 'guarantor_user_id')->withTrashed();
    }

    /**
     * Get the user who invited this participant
     */
    public function invitedBy()
    {
        return $this->belongsTo(User::class, 'invited_by')->withTrashed();
    }

    /**
     * Scope: Filter only guest participants
     */
    public function scopeGuests($query)
    {
        return $query->where('is_guest', true);
    }

    /**
     * Scope: Filter guests guaranteed by a specific user
     */
    public function scopeGuaranteedBy($query, int $userId)
    {
        return $query->where('is_guest', true)->where('guarantor_user_id', $userId);
    }

    /**
     * Scope: Filter guests with pending payment status
     */
    public function scopeGuestPendingPayment($query)
    {
        return $query->where('is_guest', true)->where('payment_status', PaymentStatusEnum::PENDING);
    }

    /**
     * Scope: Filter guests pending confirmation (guaranteed by VDV, awaiting BTC approval)
     */
    public function scopePendingConfirmation($query)
    {
        return $query->where('is_guest', true)->where('is_pending_confirmation', true);
    }

    public function scopeWithFullRelations($query)
    {
        return $query->with('user.sports.scores', 'user.sports.sport', 'invitedBy');
    }

    public function scopeLoadFullRelations()
    {
        return $this->load('user.sports.scores', 'user.sports.sport', 'invitedBy');
    }

    /**
     * Get payments for this participant
     */
    public function payments()
    {
        return $this->hasMany(MiniParticipantPayment::class, 'participant_id');
    }

    /**
     * Get pending payment for this participant
     */
    public function pendingPayment()
    {
        return $this->hasOne(MiniParticipantPayment::class)->where('status', MiniParticipantPayment::STATUS_PENDING);
    }

    /**
     * Get paid payment for this participant
     */
    public function paidPayment()
    {
        return $this->hasOne(MiniParticipantPayment::class)->where('status', MiniParticipantPayment::STATUS_PAID);
    }

    /**
     * Get confirmed payment for this participant
     */
    public function confirmedPayment()
    {
        return $this->hasOne(MiniParticipantPayment::class)->where('status', MiniParticipantPayment::STATUS_CONFIRMED);
    }

    /**
     * Check if participant has pending payment status
     */
    public function isPendingPayment(): bool
    {
        return $this->payment_status === PaymentStatusEnum::PENDING;
    }

    /**
     * Check if participant has confirmed payment status
     */
    public function isConfirmedPayment(): bool
    {
        return $this->payment_status === PaymentStatusEnum::CONFIRMED;
    }

    /**
     * Check if participant has cancelled payment status
     */
    public function isCancelledPayment(): bool
    {
        return $this->payment_status === PaymentStatusEnum::CANCELLED;
    }

    /**
     * Set payment status to confirmed
     */
    public function confirmPayment(): void
    {
        $this->update(['payment_status' => PaymentStatusEnum::CONFIRMED]);
    }

    /**
     * Set payment status to cancelled
     */
    public function cancelPayment(): void
    {
        $this->update(['payment_status' => PaymentStatusEnum::CANCELLED]);
    }

    /**
     * Scope: Filter participants with confirmed payment
     */
    public function scopeWithConfirmedPayment($query)
    {
        return $query->where('payment_status', PaymentStatusEnum::CONFIRMED);
    }

    /**
     * Scope: Filter participants with pending payment
     */
    public function scopeWithPendingPayment($query)
    {
        return $query->where('payment_status', PaymentStatusEnum::PENDING);
    }

    /**
     * Scope: Filter participants with cancelled payment
     */
    public function scopeWithCancelledPayment($query)
    {
        return $query->where('payment_status', PaymentStatusEnum::CANCELLED);
    }

    public function scopeWherePlayerGroup($query, string $group)
    {
        return $query->where('player_group', $group);
    }

    public function scopeWhereGenderGroup($query)
    {
        return $query->whereIn('player_group', ['male', 'female']);
    }

    public function scopeWhereRankGroup($query)
    {
        return $query->whereIn('player_group', ['a', 'b']);
    }

    public function getEffectiveScoreAttribute(): ?float
    {
        if ($this->modified_score !== null) {
            return (float) $this->modified_score;
        }

        $user = $this->user;
        if (!$user) {
            return null;
        }

        $vnduprScore = $user->vnduprScores()->max('score_value');

        return $vnduprScore !== null ? (float) $vnduprScore : null;
    }
}
