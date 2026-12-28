<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MiniTournamentRefund extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_REFUNDED = 'refunded';

    public const STATUS_KEPT = 'kept';

    public const REASON_REMOVED_BY_HOST = 'removed_by_host';

    public const REASON_PLAYER_LEFT = 'player_left';

    public const REASON_EVENT_CANCELLED = 'event_cancelled';

    public const REASON_OVERPAYMENT = 'overpayment';

    protected $fillable = [
        'mini_tournament_id',
        'participant_id',
        'user_id',
        'payment_id',
        'participant_name',
        'amount',
        'payment_method',
        'reason',
        'status',
        'resolved_by',
        'resolved_at',
        'note',
    ];

    protected $casts = [
        'amount' => 'integer',
        'resolved_at' => 'datetime',
    ];

    public function miniTournament(): BelongsTo
    {
        return $this->belongsTo(MiniTournament::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(MiniParticipant::class, 'participant_id')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
