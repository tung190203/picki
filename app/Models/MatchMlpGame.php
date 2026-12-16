<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MatchMlpGame extends Model
{
    protected $table = 'match_mlp_games';

    public const TYPE_WOMEN = 'women';

    public const TYPE_MEN = 'men';

    public const TYPE_MIXED = 'mixed';

    public const TYPE_DREAMBREAKER = 'dreambreaker';

    public const GAME_TYPES = [
        self::TYPE_WOMEN,
        self::TYPE_MEN,
        self::TYPE_MIXED,
    ];

    public const TYPE_LABELS = [
        self::TYPE_WOMEN => 'Đôi nữ',
        self::TYPE_MEN => 'Đôi nam',
        self::TYPE_MIXED => 'Đôi nam nữ',
        self::TYPE_DREAMBREAKER => 'DreamBreaker',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_PLAYING = 'playing';

    public const STATUS_DONE = 'done';

    public const STATUS_SKIPPED = 'skipped';

    protected $fillable = [
        'parent_match_id',
        'game_no',
        'game_type',
        'home_player_ids',
        'away_player_ids',
        'score_a',
        'score_b',
        'winner_team_id',
        'status',
        'referee_id',
        'completed_at',
    ];

    protected $casts = [
        'game_no' => 'integer',
        'home_player_ids' => 'array',
        'away_player_ids' => 'array',
        'score_a' => 'integer',
        'score_b' => 'integer',
        'completed_at' => 'datetime',
    ];

    public function parentMatch(): BelongsTo
    {
        return $this->belongsTo(Matches::class, 'parent_match_id');
    }

    public function winnerTeam(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'winner_team_id');
    }

    public function referee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referee_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(MatchMlpGameEvent::class, 'match_mlp_game_id')->orderBy('seq');
    }

    public function isDreamBreaker(): bool
    {
        return $this->game_type === self::TYPE_DREAMBREAKER;
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPE_LABELS[$this->game_type] ?? $this->game_type;
    }
}
