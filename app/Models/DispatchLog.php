<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nhật ký điều phối (SPEC Mục 9) — bất biến (append-only, không sửa, không xóa).
 */
class DispatchLog extends Model
{
    use HasFactory;

    public $timestamps = false;

    public const EVENT_SCENARIO_APPLIED = 'scenario_applied';

    public const EVENT_MATCH_CALLED = 'match_called';

    public const EVENT_ANNOUNCED = 'announced';

    public const EVENT_MOVED_UP = 'moved_up';

    public const EVENT_COURT_TRANSFERRED = 'court_transferred';

    public const EVENT_MATCH_PAUSED = 'match_paused';

    public const EVENT_MATCH_RESUMED = 'match_resumed';

    public const EVENT_RESULT_SUBMITTED = 'result_submitted';

    public const EVENT_RESULT_CONFIRMED = 'result_confirmed';

    public const ALL_EVENTS = [
        self::EVENT_SCENARIO_APPLIED,
        self::EVENT_MATCH_CALLED,
        self::EVENT_ANNOUNCED,
        self::EVENT_MOVED_UP,
        self::EVENT_COURT_TRANSFERRED,
        self::EVENT_MATCH_PAUSED,
        self::EVENT_MATCH_RESUMED,
        self::EVENT_RESULT_SUBMITTED,
        self::EVENT_RESULT_CONFIRMED,
    ];

    protected $fillable = [
        'dispatch_session_id',
        'actor_user_id',
        'actor_name',
        'event_type',
        'match_id',
        'court_no',
        'message',
        'meta',
        'created_at',
    ];

    protected $casts = [
        'dispatch_session_id' => 'integer',
        'actor_user_id' => 'integer',
        'match_id' => 'integer',
        'court_no' => 'integer',
        'meta' => 'array',
        'created_at' => 'datetime',
    ];

    public function session(): BelongsTo
    {
        return $this->belongsTo(DispatchSession::class, 'dispatch_session_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }
}
