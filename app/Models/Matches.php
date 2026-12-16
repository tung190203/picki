<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Matches extends Model
{
    use HasFactory;

    protected $table = 'matches';

    protected $fillable = [
        'group_id',
        'tournament_type_id',
        'round',
        'next_match_id',
        'next_position',
        'loser_next_match_id',
        'loser_next_position',
        'home_team_id',
        'away_team_id',
        'leg',
        'referee_id',
        'leg_referee_id',
        'submitted_by',
        'submitted_at',
        'confirmed_by',
        'confirmed_at',
        'dispatch_code',
        'dispatch_note',
        'status',
        'is_bye',
        'is_loser_bracket',
        'is_third_place',
        'bracket_type',
        'scheduled_at',
        'priority_at',
        'court',
        'court_id',
        'winner_id',
        'name_of_match',
        'best_loser_source_round',
        'best_loser_rank',
        'match_version',
        'live_status',
        'started_at',
        'paused_at',
        'finished_at',
        'current_set',
        'serving_team_id',
        'team1_timeout_used',
        'team2_timeout_used',
        'qualified_for_ranking',
        // Cờ xác nhận của 2 đội — phải nằm trong fillable, nếu không
        // `$match->update([...])` sẽ bị Laravel drop im lặng.
        'home_team_confirm',
        'away_team_confirm',
        'decided_by',
        'mlp_home_games_won',
        'mlp_away_games_won',
    ];

    protected $casts = [
        'court_id' => 'integer',
        'mlp_home_games_won' => 'integer',
        'mlp_away_games_won' => 'integer',
        'started_at' => 'datetime',
        'paused_at' => 'datetime',
        'finished_at' => 'datetime',
        'submitted_at' => 'datetime',
        'confirmed_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'priority_at' => 'datetime',
        'qualified_for_ranking' => 'boolean',
    ];

    protected ?bool $isFinalOverride = null;

    public function setIsFinalOverride(?bool $value): static
    {
        $this->isFinalOverride = $value;

        return $this;
    }

    public function isMlp(): bool
    {
        $tournament = $this->tournamentType?->tournament ?? $this->group?->tournamentType?->tournament;

        return $tournament ? $tournament->isMlp() : false;
    }

    public function mlpGames(): HasMany
    {
        return $this->hasMany(MatchMlpGame::class, 'parent_match_id')->orderBy('game_no');
    }

    public function getIsFinalAttribute(): bool
    {
        return $this->isFinal();
    }

    /**
     * Xác định trận hiện tại có phải trận chung kết / trận cuối của giải không.
     * Đồng bộ logic với TournamentTypeController::getRoundRobinBracket / getEliminationBracket / getMixedBracket:
     * - Round Robin: chỉ true cho cặp đấu duy nhất còn lại chưa hoàn thành.
     * - Elimination: true khi là vòng cao nhất của nhánh (main/sub) và không phải tranh hạng 3 / bye.
     * - Mixed: vòng bảng (group_id != null) luôn false; vòng loại trực tiếp (group_id == null)
     *          true khi là vòng cao nhất của nhánh (main/sub) và không phải tranh hạng 3 / bye.
     */
    public function isFinal(): bool
    {
        if ($this->isFinalOverride !== null) {
            return $this->isFinalOverride;
        }

        if ($this->is_bye || $this->is_third_place) {
            return false;
        }

        $tournamentType = $this->tournamentType;
        if (!$tournamentType) {
            return false;
        }

        switch ((int) $tournamentType->format) {
            case TournamentType::FORMAT_ROUND_ROBIN:
                $allMatches = static::where('tournament_type_id', $this->tournament_type_id)
                    ->where('is_bye', false)
                    ->get(['round', 'home_team_id', 'away_team_id', 'status']);

                $pairKeyOf = static function ($round, $homeId, $awayId): string {
                    $teams = [(int) $homeId, (int) $awayId];
                    sort($teams);

                    return $round . ':' . implode('_', $teams);
                };

                $pendingPairKeys = $allMatches
                    ->groupBy(fn ($m) => $pairKeyOf($m->round, $m->home_team_id, $m->away_team_id))
                    ->filter(fn ($legs) => $legs->contains(fn ($l) => $l->status !== self::STATUS_COMPLETED))
                    ->keys()
                    ->values();

                if ($pendingPairKeys->count() !== 1) {
                    return false;
                }

                return $pendingPairKeys->first() === $pairKeyOf($this->round, $this->home_team_id, $this->away_team_id);

            case TournamentType::FORMAT_ELIMINATION:
                $branch = $this->bracket_type ?: 'main';
                $branchFinalRound = static::where('tournament_type_id', $this->tournament_type_id)
                    ->where(function ($q) use ($branch) {
                        if ($branch === 'main') {
                            $q->whereNull('bracket_type')->orWhere('bracket_type', 'main');
                        } else {
                            $q->where('bracket_type', $branch);
                        }
                    })
                    ->max('round');

                return $branchFinalRound !== null && (int) $this->round === (int) $branchFinalRound;

            case TournamentType::FORMAT_MIXED:
                if ($this->group_id !== null) {
                    return false;
                }

                $branch = $this->bracket_type ?: 'main';
                $branchFinalRound = static::where('tournament_type_id', $this->tournament_type_id)
                    ->whereNull('group_id')
                    ->where(function ($q) use ($branch) {
                        if ($branch === 'main') {
                            $q->whereNull('bracket_type')->orWhere('bracket_type', 'main');
                        } else {
                            $q->where('bracket_type', $branch);
                        }
                    })
                    ->max('round');

                return $branchFinalRound !== null && (int) $this->round === (int) $branchFinalRound;

            default:
                return false;
        }
    }

    /**
     * Precompute `is_final` cho một collection các trận đấu để tránh N+1 query (vd: MatchesController::index).
     */
    public static function preloadIsFinal(iterable $matches): void
    {
        $collection = collect($matches)->filter(fn ($m) => $m instanceof self);
        if ($collection->isEmpty()) {
            return;
        }

        $pairKeyOf = static function ($round, $homeId, $awayId): string {
            $teams = [(int) $homeId, (int) $awayId];
            sort($teams);

            return $round . ':' . implode('_', $teams);
        };

        foreach ($collection->groupBy('tournament_type_id') as $typeId => $typeMatches) {
            $tournamentType = $typeMatches->first()->tournamentType;
            if (!$tournamentType) {
                foreach ($typeMatches as $m) {
                    $m->setIsFinalOverride(false);
                }

                continue;
            }

            $format = (int) $tournamentType->format;

            if ($format === TournamentType::FORMAT_ROUND_ROBIN) {
                $allReal = static::where('tournament_type_id', $typeId)
                    ->where('is_bye', false)
                    ->get(['round', 'home_team_id', 'away_team_id', 'status']);

                $pendingPairKeys = $allReal
                    ->groupBy(fn ($m) => $pairKeyOf($m->round, $m->home_team_id, $m->away_team_id))
                    ->filter(fn ($legs) => $legs->contains(fn ($l) => $l->status !== self::STATUS_COMPLETED))
                    ->keys()
                    ->values();

                $lastRemainingPairKey = $pendingPairKeys->count() === 1 ? $pendingPairKeys->first() : null;

                foreach ($typeMatches as $m) {
                    $isFinal = !$m->is_bye
                        && !$m->is_third_place
                        && $lastRemainingPairKey !== null
                        && $pairKeyOf($m->round, $m->home_team_id, $m->away_team_id) === $lastRemainingPairKey;
                    $m->setIsFinalOverride($isFinal);
                }
            } elseif ($format === TournamentType::FORMAT_ELIMINATION || $format === TournamentType::FORMAT_MIXED) {
                $q = static::where('tournament_type_id', $typeId);
                if ($format === TournamentType::FORMAT_MIXED) {
                    $q->whereNull('group_id');
                }
                $branchMaxRounds = $q->get(['bracket_type', 'round'])
                    ->groupBy(fn ($m) => $m->bracket_type ?: 'main')
                    ->map(fn ($rows) => (int) $rows->max('round'));

                foreach ($typeMatches as $m) {
                    if ($m->is_bye || $m->is_third_place || ($format === TournamentType::FORMAT_MIXED && $m->group_id !== null)) {
                        $m->setIsFinalOverride(false);

                        continue;
                    }
                    $branch = $m->bracket_type ?: 'main';
                    $maxRound = $branchMaxRounds->get($branch);
                    $m->setIsFinalOverride($maxRound !== null && (int) $m->round === $maxRound);
                }
            } else {
                foreach ($typeMatches as $m) {
                    $m->setIsFinalOverride(false);
                }
            }
        }
    }

    const PER_PAGE = 15;

    const STATUS_PENDING = 'pending';

    const STATUS_PENDING_CONFIRMATION = 'pending_confirmation';

    const STATUS_COMPLETED = 'completed';

    const STATUS_DISPUTED = 'disputed';

    const LIVE_STATUS_WAITING = 'waiting';

    const LIVE_STATUS_PLAYING = 'playing';

    const LIVE_STATUS_PAUSED = 'paused';

    const LIVE_STATUS_TIMEOUT = 'timeout';

    const LIVE_STATUS_BETWEEN_SETS = 'between_sets';

    const LIVE_STATUS_FINISHED = 'finish';

    const LIVE_STATUS_CANCELLED = 'cancelled';

    public function tournamentType()
    {
        return $this->belongsTo(TournamentType::class);
    }

    public function group()
    {
        return $this->belongsTo(Group::class);
    }

    public function results()
    {
        return $this->hasMany(MatchResult::class, 'match_id');
    }

    public function stages()
    {
        return $this->hasMany(MatchStage::class, 'match_id')->orderBy('stage_no');
    }

    public function poolAdvancementRules()
    {
        return $this->hasMany(PoolAdvancementRule::class, 'next_match_id');
    }

    public function vnduprHistory()
    {
        return $this->hasMany(VnduprHistory::class, 'match_id');
    }

    public function homeTeam()
    {
        return $this->belongsTo(Team::class, 'home_team_id');
    }

    public function awayTeam()
    {
        return $this->belongsTo(Team::class, 'away_team_id');
    }

    public function referee()
    {
        return $this->belongsTo(User::class, 'referee_id');
    }

    public function legReferee()
    {
        return $this->belongsTo(User::class, 'leg_referee_id');
    }

    public function submittedBy()
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function confirmedBy()
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function tournamentCourt()
    {
        return $this->belongsTo(TournamentCourt::class, 'court_id')->withTrashed();
    }

    public function tournament()
    {
        return $this->tournamentType?->tournament();
    }

    public function hasScoringPermission(int $userId): bool
    {
        if ($userId === $this->referee_id) {
            return true;
        }

        $tournament = $this->tournament;
        if ($tournament && method_exists($tournament, 'hasScoringPermission')) {
            if ($tournament->hasScoringPermission($userId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Trận đang đấu đã có trọng tài khác đang bắt (khóa gửi điểm cho người khác).
     */
    public function isClaimedByAnotherReferee(int $userId): bool
    {
        if (User::isAppAdmin($userId)) {
            return false;
        }

        if (!in_array($this->live_status, [
            self::LIVE_STATUS_PLAYING,
            self::LIVE_STATUS_TIMEOUT,
            self::LIVE_STATUS_BETWEEN_SETS,
        ], true)) {
            return false;
        }

        return $this->referee_id !== null && (int) $this->referee_id !== $userId;
    }

    protected static function boot()
    {
        parent::boot();

        static::deleting(function ($match) {
            $match->results()->delete();
            $match->stages()->each(function ($stage) {
                $stage->delete();
            });
            $match->poolAdvancementRules()->delete();
            $match->vnduprHistory()->delete();
        });
    }

    public function scopeMainBracket($query)
    {
        return $query->where('bracket_type', 'main');
    }

    public function scopeSubBracket($query)
    {
        return $query->where('bracket_type', 'sub');
    }

    public function scopeWithFullRelations($query)
    {
        return $query->with([
            'group',
            'referee',
            'tournamentCourt',
            'homeTeam.members.sports.scores',
            'homeTeam.members.sports.sport',
            'homeTeam.guestMembers.participant',
            'homeTeam.guestMembers.participant.user',
            'homeTeam.guestMembers.participant.guarantor',
            'awayTeam.members.sports.scores',
            'awayTeam.members.sports.sport',
            'awayTeam.guestMembers.participant',
            'awayTeam.guestMembers.participant.user',
            'awayTeam.guestMembers.participant.guarantor',
            'results',
            'tournamentType.tournament',
        ]);
    }
}
