<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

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
    ];

    protected $casts = [
        'court_id' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'scheduled_at' => 'datetime',
        'priority_at' => 'datetime',
        'qualified_for_ranking' => 'boolean',
    ];

    const PER_PAGE = 15;

    const STATUS_PENDING = 'pending';
    const STATUS_COMPLETED = 'completed';
    const STATUS_DISPUTED = 'disputed';

    const LIVE_STATUS_WAITING = 'waiting';
    const LIVE_STATUS_PLAYING = 'playing';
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
        if ($userId === $this->referee_id) return true;

        $tournament = $this->tournament;
        if ($tournament && method_exists($tournament, 'hasScoringPermission')) {
            if ($tournament->hasScoringPermission($userId)) return true;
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
            'tournamentType.tournament'
        ]);
    }
}
