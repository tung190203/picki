<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class DispatchSession extends Model
{
    use HasFactory;

    public const SCENARIO_OVERLAP = 'overlap'; // Gối đầu

    public const SCENARIO_ALTERNATE = 'alternate'; // Xen kẽ từng trận

    public const SCENARIO_TWO_THEN_MIX = 'two_then_mix'; // Hai hạng mục xen kẽ, Mix sau

    public const SCENARIO_DEDICATED = 'dedicated'; // Sân riêng cố định

    public const SCENARIO_GROUP_PER_COURT = 'group_per_court'; // Bảng theo sân (1 hạng mục)

    public const SCENARIO_LABELS = [
        self::SCENARIO_OVERLAP => 'Gối đầu',
        self::SCENARIO_ALTERNATE => 'Xen kẽ từng trận',
        self::SCENARIO_TWO_THEN_MIX => 'Hai hạng mục xen kẽ, Mix sau',
        self::SCENARIO_DEDICATED => 'Sân riêng cố định',
        self::SCENARIO_GROUP_PER_COURT => 'Bảng theo sân',
    ];

    protected $fillable = [
        'name',
        'code',
        'tournament_ids',
        'scenario',
        'match_duration_minutes',
        'court_count',
        'court_configs',
        'court_queues',
        'court_active_matches',
        'last_call_banner',
        'started_at',
        'is_started',
        'created_by',
    ];

    protected $casts = [
        'tournament_ids' => 'array',
        'match_duration_minutes' => 'integer',
        'court_count' => 'integer',
        'court_configs' => 'array',
        'court_queues' => 'array',
        'court_active_matches' => 'array',
        'last_call_banner' => 'array',
        'started_at' => 'datetime',
        'is_started' => 'boolean',
        'created_by' => 'integer',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $session) {
            if (empty($session->code)) {
                $session->code = strtolower(Str::random(8));
            }
        });
    }

    public function tvScreens(): HasMany
    {
        return $this->hasMany(DispatchTvScreen::class, 'dispatch_session_id')->orderBy('screen_no');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(DispatchLog::class, 'dispatch_session_id')->orderByDesc('id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isMultiCategory(): bool
    {
        return count($this->tournament_ids ?? []) >= 2;
    }

    public function getScenarioLabelAttribute(): ?string
    {
        return self::SCENARIO_LABELS[$this->scenario] ?? $this->scenario;
    }
}
