<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class CompetitionLocation extends Model
{
    use HasFactory;

    protected $table = 'competition_locations';

    protected $fillable = [
        'name',
        'location_id',
        'latitude',
        'longitude',
        'image',
        'address',
        'phone',
        'opening_time',
        'closing_time',
        'note_booking',
        'website',
        'avatar_url',
        'is_banned',
    ];

    protected $casts = [
        'is_banned' => 'boolean',
    ];

    const PER_PAGE = 15;

    public function location()
    {
        return $this->belongsTo(Location::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function sports()
    {
        return $this->belongsToMany(Sport::class, 'competition_location_sport', 'competition_location_id', 'sport_id');
    }

    public function follows()
    {
        return $this->morphMany(Follow::class, 'followable');
    }

    public function competitionLocationYards()
    {
        return $this->hasMany(CompetitionLocationYard::class, 'competition_location_id');
    }

    public function facilities()
    {
        return $this->belongsToMany(Facility::class, 'competition_location_facility', 'competition_location_id', 'facility_id');
    }

    public function tournaments()
    {
        return $this->hasMany(Tournament::class, 'competition_location_id');
    }

    public function miniTournaments()
    {
        return $this->hasMany(MiniTournament::class, 'competition_location_id');
    }

    public function quickMatches()
    {
        return $this->hasMany(QuickMatch::class, 'competition_location_id');
    }

    public static function activeTournamentsConstraint($query)
    {
        $now = now();

        return $query
            ->with('creator')
            ->where('status', Tournament::OPEN)
            ->where(function ($sub) use ($now) {
                $sub->where(function ($q1) use ($now) {
                    $q1->whereNotNull('end_date')->where('end_date', '>=', $now);
                })->orWhere(function ($q2) use ($now) {
                    $q2->whereNull('end_date')
                        ->where(function ($q3) use ($now) {
                            $q3->whereNull('start_date')
                                ->orWhere('start_date', '>=', $now->copy()->startOfDay());
                        });
                });
            })
            ->orderBy('start_date', 'asc');
    }

    public static function activeMiniTournamentsConstraint($query)
    {
        $now = now();

        return $query
            ->with('creator')
            ->where('status', MiniTournament::STATUS_OPEN)
            ->where(function ($sub) use ($now) {
                $sub->where(function ($q1) use ($now) {
                    $q1->whereNotNull('end_time')->where('end_time', '>=', $now);
                })->orWhere(function ($q2) use ($now) {
                    $q2->whereNull('end_time')
                        ->where(function ($q3) use ($now) {
                            $q3->whereNull('start_time')
                                ->orWhere('start_time', '>=', $now->copy()->startOfDay());
                        });
                });
            })
            ->orderBy('start_time', 'asc');
    }

    public static function scopeWithAdminRelations($query)
    {
        return $query->with([
            'location',
            'sports',
            'competitionLocationYards',
            'facilities',
            'creator',
            'tournaments' => fn ($q) => self::activeTournamentsConstraint($q),
            'miniTournaments' => fn ($q) => self::activeMiniTournamentsConstraint($q),
        ]);
    }

    public function scopeFilterForAdmin($query, array $filters)
    {
        return $query
            ->when(
                !empty($filters['keyword']),
                fn ($q) => $q->where(function ($sub) use ($filters) {
                    $sub->where('name', 'like', '%' . $filters['keyword'] . '%')
                        ->orWhere('address', 'like', '%' . $filters['keyword'] . '%');
                })
            )
            ->when(
                !empty($filters['sport_id']),
                fn ($q) => $q->whereHas('sports', fn ($sq) => $sq->where('sports.id', $filters['sport_id']))
            )
            ->when(
                isset($filters['status']),
                fn ($q) => $q->where('status', $filters['status'])
            );
    }

    public function scopeSortForAdmin($query, string $sortBy = 'created_at', string $sortDir = 'desc')
    {
        $sortDir = strtolower($sortDir) === 'asc' ? 'asc' : 'desc';

        return match ($sortBy) {
            'active_matches_count' => $query
                ->withCount([
                    'miniTournaments as active_matches_count' => fn ($q) => self::activeMiniTournamentsConstraint($q),
                ])
                ->orderBy('active_matches_count', $sortDir),
            'active_tournaments_count' => $query
                ->withCount([
                    'tournaments as active_tournaments_count' => fn ($q) => self::activeTournamentsConstraint($q),
                ])
                ->orderBy('active_tournaments_count', $sortDir),
            default => $query
                ->withCount([
                    'miniTournaments as active_matches_count' => fn ($q) => self::activeMiniTournamentsConstraint($q),
                ])
                ->withCount([
                    'tournaments as active_tournaments_count' => fn ($q) => self::activeTournamentsConstraint($q),
                ])
                ->orderByRaw('CASE WHEN active_matches_count > 0 OR active_tournaments_count > 0 THEN 0 ELSE 1 END ASC')
                ->orderBy('created_at', $sortDir),
        };
    }

    public static function scopeWithFullRelations($query)
    {
        return $query->with([
            'location',
            'sports',
            'follows',
            'competitionLocationYards',
            'facilities',
            'tournaments' => fn ($q) => self::activeTournamentsConstraint($q),
            'miniTournaments' => fn ($q) => self::activeMiniTournamentsConstraint($q),
        ]);
    }

    /**
     * Lightweight eager-load dành riêng cho API search sân đấu (SearchV2Controller),
     * tránh load thừa `location`, `follows`, `competitionLocationYards` và tránh N+1 ở `creator`.
     */
    public static function scopeWithSearchRelations($query)
    {
        $userId = auth()->id();

        return $query
            ->withCount('competitionLocationYards')
            ->when(
                $userId,
                fn ($q) => $q->withExists([
                    'follows as is_saved' => fn ($fq) => $fq->where('user_id', $userId),
                ])
            )
            ->with([
                'sports',
                'facilities',
                'tournaments' => fn ($q) => self::activeTournamentsConstraint($q)
                    ->select(['id', 'competition_location_id', 'club_id', 'name', 'status', 'start_date', 'end_date', 'max_team', 'created_by']),
                'tournaments.creator:id,full_name,avatar_url',
                'tournaments.club:id,name',
                'tournaments.teams' => fn ($q) => $q->select(['id', 'tournament_id'])->withCount(['members', 'guestMembers']),
                'miniTournaments' => fn ($q) => self::activeMiniTournamentsConstraint($q)
                    ->select(['id', 'competition_location_id', 'club_id', 'name', 'status', 'start_time', 'end_time', 'session_status', 'max_players', 'created_by'])
                    ->withCount(['participants as participants_count' => fn ($pq) => $pq->where('is_confirmed', true)]),
                'miniTournaments.creator:id,full_name,avatar_url',
                'miniTournaments.club:id,name',
            ]);
    }

    public function scopeInBounds($query, $minLat, $maxLat, $minLng, $maxLng)
    {
        return $query->whereBetween('latitude', [$minLat, $maxLat])
            ->whereBetween('longitude', [$minLng, $maxLng]);
    }

    public function scopeFilter($query, array $filters)
    {
        return $query
            ->when(
                !empty($filters['sport_id']),
                fn ($q) => $q->whereHas('sports', fn ($sq) => $sq->where('sports.id', $filters['sport_id']))
            )
            ->when(
                !empty($filters['location_id']),
                fn ($q) => $q->where('location_id', $filters['location_id'])
            )
            ->when(
                !empty($filters['keyword']),
                fn ($q) => $q->where(function ($sub) use ($filters) {
                    $sub->where('name', 'like', '%' . $filters['keyword'] . '%')
                        ->orWhere('address', 'like', '%' . $filters['keyword'] . '%')
                        ->orWhereHas(
                            'location',
                            fn ($lq) => $lq->where('name', 'like', '%' . $filters['keyword'] . '%')
                        );
                })
            )->when(
                isset($filters['is_followed']) && auth()->check(),
                fn ($q) => $filters['is_followed']
                ? $q->whereHas('follows', fn ($fq) => $fq->where('user_id', auth()->id()))
                : $q->whereDoesntHave('follows', fn ($fq) => $fq->where('user_id', auth()->id()))
            )
            ->when(
                !empty($filters['number_of_yards']),
                fn ($q) => $q->withCount('competitionLocationYards')
                    ->having('competition_location_yards_count', '>=', $filters['number_of_yards'])
            )
            ->when(
                !empty($filters['yard_type']) && is_array($filters['yard_type']),
                fn ($q) => $q->whereHas('competitionLocationYards', fn ($yq) => $yq->whereIn('yard_type', $filters['yard_type']))
            )
            ->when(
                !empty($filters['facility_id']) && is_array($filters['facility_id']),
                fn ($q) => $q->whereHas('facilities', fn ($fq) => $fq->whereIn('facilities.id', $filters['facility_id']))
            );
    }

    /**
     * Scope lọc các sân thi đấu đang hoạt động (không bị khoá).
     *
     * Sử dụng cho tất cả luồng user-facing: search dropdown chọn sân,
     * SearchV2, và các nơi cần ẩn sân bị admin khoá (`is_banned = true`).
     *
     * KHÔNG áp dụng cho admin management: admin cần thấy cả sân bị khoá
     * để quản lý/mở khoá.
     */
    public function scopeActive($query)
    {
        return $query->where('is_banned', false);
    }

    /**
     * Lọc sân đấu theo sub_tab của SearchV2 (all | nearby | has_matches_today | ongoing).
     */
    public function scopeApplyCourtSubTab($query, ?string $subTab)
    {
        $now = now();
        $dayStart = $now->copy()->startOfDay();
        $dayEnd = $now->copy()->endOfDay();

        return match ($subTab) {
            'nearby' => $query->whereNotNull('latitude')->whereNotNull('longitude'),

            'has_event_today' => $query->where(function ($q) use ($dayStart, $dayEnd) {
                $q->whereHas('miniTournaments', fn ($mq) => self::dateOverlapMiniConstraint($mq, $dayStart, $dayEnd))
                    ->orWhereHas('tournaments', fn ($tq) => self::dateOverlapTournamentConstraint($tq, $dayStart, $dayEnd));
            }),

            'ongoing' => $query->where(function ($q) use ($now, $dayStart) {
                $q->whereHas('miniTournaments', function ($mq) use ($now) {
                    $mq->where('status', MiniTournament::STATUS_OPEN)
                        ->where(fn ($s) => $s->whereNull('session_status')->orWhere('session_status', '!=', MiniTournament::SESSION_STATUS_FINISHED))
                        ->whereNotNull('start_time')
                        ->where('start_time', '<=', $now)
                        ->where(fn ($e) => $e->whereNull('end_time')->orWhere('end_time', '>=', $now))
                        ->where(function ($c) {
                            $c->whereDoesntHave('matches', fn ($m) => $m->where('is_bye', false))
                                ->orWhereHas('matches', fn ($m) => $m->where('is_bye', false)
                                    ->whereNull('team_win_id')
                                    ->whereNull('participant_win_id'));
                        });
                })->orWhereHas('tournaments', function ($tq) use ($now, $dayStart) {
                    $tq->where('status', Tournament::OPEN)
                        ->whereNotNull('start_date')
                        ->where('start_date', '<=', $now)
                        ->where(function ($e) use ($now, $dayStart) {
                            $e->whereNull('end_date')
                                ->orWhere('end_date', '>=', $now)
                                ->orWhere(fn ($d) => $d->whereTime('end_date', '00:00:00')->where('end_date', '>=', $dayStart));
                        })
                        ->where(function ($c) {
                            $c->whereDoesntHave('tournamentTypes.matches', fn ($m) => $m->where('is_bye', false))
                                ->orWhereHas('tournamentTypes.matches', fn ($m) => $m->where('is_bye', false)
                                    ->whereNull('winner_id'));
                        });
                });
            }),

            'saved' => auth()->check()
                ? $query->whereHas('follows', fn ($fq) => $fq->where('user_id', auth()->id()))
                : $query->whereRaw('1 = 0'),

            default => $query,
        };
    }

    /**
     * Constraint kèo đấu đang mở diễn ra trong khoảng [dayStart, dayEnd].
     */
    public static function dateOverlapMiniConstraint($query, CarbonInterface $dayStart, CarbonInterface $dayEnd)
    {
        return $query->where('status', MiniTournament::STATUS_OPEN)
            ->where('session_status', '!=', MiniTournament::SESSION_STATUS_FINISHED)
            ->where(function ($sub) use ($dayStart, $dayEnd) {
                $sub->where(function ($q1) use ($dayStart, $dayEnd) {
                    $q1->whereNotNull('start_time')
                        ->where('start_time', '<=', $dayEnd)
                        ->where(function ($q2) use ($dayStart) {
                            $q2->where('end_time', '>=', $dayStart)
                                ->orWhere(fn ($q3) => $q3->whereNull('end_time')->where('start_time', '>=', $dayStart));
                        });
                });
            })
            ->orderBy('start_time', 'asc');
    }

    /**
     * Constraint giải đấu đang mở diễn ra trong khoảng [dayStart, dayEnd].
     */
    public static function dateOverlapTournamentConstraint($query, CarbonInterface $dayStart, CarbonInterface $dayEnd)
    {
        return $query->where('status', Tournament::OPEN)
            ->where(function ($sub) use ($dayStart, $dayEnd) {
                $sub->whereNotNull('start_date')
                    ->where('start_date', '<=', $dayEnd)
                    ->where(function ($q2) use ($dayStart) {
                        $q2->where('end_date', '>=', $dayStart)
                            ->orWhere(fn ($q3) => $q3->whereNull('end_date')->where('start_date', '>=', $dayStart));
                    });
            })
            ->orderBy('start_date', 'asc');
    }

    public function scopeNearBy($query, float $lat, float $lng, float $radiusKm)
    {
        $haversine = "(6371 * acos(cos(radians($lat))
                * cos(radians(latitude))
                * cos(radians(longitude) - radians($lng))
                + sin(radians($lat))
                * sin(radians(latitude))))";

        return $query->select('*')
            ->selectRaw("$haversine AS distance")
            ->having('distance', '<=', $radiusKm)
            ->orderBy('distance');
    }

    public function scopeOrderByDistance($query, $lat, $lng)
    {
        if (empty($query->getQuery()->columns)) {
            $query->select('competition_locations.*');
        }

        return $query
            ->addSelect(DB::raw("
                (
                    6371 * acos(
                        cos(radians($lat))
                        * cos(radians(latitude))
                        * cos(radians(longitude) - radians($lng))
                        + sin(radians($lat))
                        * sin(radians(latitude))
                    )
                )
            AS distance"))
            ->orderByRaw('(latitude IS NULL OR longitude IS NULL)')
            ->orderBy('distance', 'asc');
    }
}
