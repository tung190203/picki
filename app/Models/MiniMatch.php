<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Notifications\Notifiable;

class MiniMatch extends Model
{
    use HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'mini_tournament_id',
        'team1_id',
        'team2_id',
        'participant1_id',
        'participant2_id',
        'status',
        'qualified_for_ranking',
        'participant_win_id',
        'team_win_id',
        'team1_confirm',
        'team2_confirm',
        'name',
        'note',
        'court_number',
        'round_number',
        'is_bye',
        'disable_scoring',
        'team_1_score',
        'team_2_score',
        'match_version',
        'score_reported_by',
        'score_reported_at',
        'score_report_note',
    ];

    const PER_PAGE = 10;

    // 4 statuses: pending -> going_on -> waiting_confirm -> completed
    const STATUS_PENDING = 'pending';

    const STATUS_GOING_ON = 'going_on';

    const STATUS_WAITING_CONFIRM = 'waiting_confirm';

    const STATUS_COMPLETED = 'completed';

    protected $casts = [
        'is_bye' => 'boolean',
        'disable_scoring' => 'boolean',
        'team_1_score' => 'integer',
        'team_2_score' => 'integer',
        'match_version' => 'integer',
        'score_reported_at' => 'datetime',
        'qualified_for_ranking' => 'boolean',
    ];

    public function participant1()
    {
        return $this->belongsTo(MiniParticipant::class, 'participant1_id');
    }

    public function participant2()
    {
        return $this->belongsTo(MiniParticipant::class, 'participant2_id');
    }

    public function team1()
    {
        return $this->belongsTo(MiniTeam::class, 'team1_id');
    }

    public function team2()
    {
        return $this->belongsTo(MiniTeam::class, 'team2_id');
    }

    public function teamWin()
    {
        return $this->belongsTo(MiniTeam::class, 'team_win_id');
    }

    public function participantWin()
    {
        return $this->belongsTo(MiniParticipant::class, 'participant_win_id');
    }

    public function results()
    {
        return $this->hasMany(MiniMatchResult::class, 'mini_match_id');
    }

    public function miniTournament()
    {
        return $this->belongsTo(MiniTournament::class, 'mini_tournament_id');
    }

    public function vnduprHistory()
    {
        return $this->hasMany(VnduprHistory::class, 'mini_match_id');
    }

    public function isEditable(): bool
    {
        // BYEE matches luôn xóa được (không có kết quả thực sự)
        if ($this->is_bye) {
            return true;
        }

        return $this->status !== self::STATUS_COMPLETED;
    }

    public function scopeWithFullRelations($query)
    {
        return $query->with([
            'participant1',
            'participant2',
            'team1.members.user',
            'team2.members.user',
            'team1.members.user.sports.scores',
            'team2.members.user.sports.scores',
            'team1.members.user.sports.sport',
            'team2.members.user.sports.sport',
            // miniTeam needed by MiniTeamMember::miniTournamentParticipant() to find tournament id
            'team1.members.miniTeam',
            'team2.members.miniTeam',
            'results.team.members.user',
            'miniTournament.competitionLocation',
            'miniTournament.sport',
            'miniTournament.club',
        ]);
    }

    public function scopeLoadFullRelations()
    {
        return $this->load([
            'team1.members.user.sports.scores',
            'team2.members.user.sports.scores',
            'team1.members.user.sports.sport',
            'team2.members.user.sports.sport',
            'results.team.members.user',
            'miniTournament.competitionLocation',
            'miniTournament.sport',
            'miniTournament.club',
        ]);
    }

    public function scopeInBounds($query, $minLat, $maxLat, $minLng, $maxLng)
    {
        return $query->whereHas('miniTournament.competitionLocation', function ($q) use ($minLat, $maxLat, $minLng, $maxLng) {
            $q->whereBetween('latitude', [$minLat, $maxLat])
                ->whereBetween('longitude', [$minLng, $maxLng]);
        });
    }

    public function scopeFilter($query, $filters)
    {
        return $query
            ->when(
                !empty($filters['sport_id']),
                fn ($q) => $q->whereHas(
                    'miniTournament.sport',
                    fn ($sq) => $sq->where('sports.id', $filters['sport_id'])
                )
            )
            ->when(
                !empty($filters['location_id']),
                fn ($q) => $q->whereHas(
                    'miniTournament.competitionLocation',
                    fn ($lq) => $lq->where('location_id', $filters['location_id'])
                )
            )
            ->when(
                !empty($filters['keyword']),
                fn ($q) => $q->where('name', 'like', '%' . $filters['keyword'] . '%')
                    ->orWhereHas('miniTournament', function ($sub) use ($filters) {
                        $sub->where('name', 'like', '%' . $filters['keyword'] . '%')
                            ->orWhereHas('competitionLocation', function ($locSub) use ($filters) {
                                $locSub->where('name', 'like', '%' . $filters['keyword'] . '%')
                                    ->orWhere('address', 'like', '%' . $filters['keyword'] . '%')
                                    ->orWhereHas(
                                        'location',
                                        fn ($lq) => $lq->where('name', 'like', '%' . $filters['keyword'] . '%')
                                    );
                            });
                    })
            )
            ->when(
                !empty($filters['type']) && is_array($filters['type']),
                function ($q) use ($filters) {
                    $q->where(function ($subQuery) use ($filters) {
                        foreach ($filters['type'] as $type) {
                            if ($type === 'single') {
                                $subQuery->orWhere(function ($sub) {
                                    $sub->whereHas('participant1', fn ($p1) => $p1->whereNotNull('user_id')->whereNull('team_id'))
                                        ->orWhereHas('participant2', fn ($p2) => $p2->whereNotNull('user_id')->whereNull('team_id'));
                                });
                            } elseif ($type === 'double') {
                                $subQuery->orWhere(function ($sub) {
                                    $sub->whereHas('participant1', fn ($p1) => $p1->whereNotNull('team_id')->whereNull('user_id'))
                                        ->orWhereHas('participant2', fn ($p2) => $p2->whereNotNull('team_id')->whereNull('user_id'));
                                });
                            }
                        }
                    });
                }
            )
            ->when(
                !empty($filters['rating']),
                function ($q) use ($filters) {
                    $ratings = is_array($filters['rating']) ? $filters['rating'] : [$filters['rating']];
                    $q->whereHas('miniTournament', function ($tq) use ($ratings) {
                        foreach ($ratings as $rating) {
                            $rating = (float) $rating;
                            $tq->orWhere(function ($subQuery) use ($rating) {
                                $subQuery->where('min_rating', '<=', $rating)
                                    ->where('max_rating', '>=', $rating);
                            });
                        }
                    });
                }
            )
            ->when(
                !empty($filters['fee']) && is_array($filters['fee']),
                function ($q) use ($filters) {
                    $q->where(function ($subQuery) use ($filters) {
                        foreach ($filters['fee'] as $feeType) {
                            if ($feeType === 'free') {
                                $subQuery->orWhereHas('miniTournament', fn ($tq) => $tq->where('fee_amount', 0));
                            } elseif ($feeType === 'paid') {
                                $subQuery->orWhereHas('miniTournament', function ($tq) use ($filters) {
                                    $tq->whereBetween('fee_amount', [$filters['min_price'], $filters['max_price']]);
                                });
                            }
                        }
                    });
                }
            )
            ->when(
                !empty($filters['slot_status']) && is_array($filters['slot_status']),
                function ($q) use ($filters) {
                    $q->where(function ($subQuery) use ($filters) {
                        foreach ($filters['slot_status'] as $slotStatus) {
                            if ($slotStatus === 'con_trong') {
                                $subQuery->orWhere(function ($sub) {
                                    $sub->whereNull('participant1_id')
                                        ->whereNull('participant2_id');
                                });
                            } elseif ($slotStatus === 'da_day') {
                                $subQuery->orWhere(function ($sub) {
                                    $sub->whereNotNull('participant1_id')
                                        ->whereNotNull('participant2_id');
                                });
                            }
                        }
                    });
                }
            );
    }

    public function scopeNearBy($query, float $lat, float $lng, float $radiusKm = 5)
    {
        $haversine = "(6371 * acos(cos(radians($lat)) 
                * cos(radians(latitude)) 
                * cos(radians(longitude) - radians($lng)) 
                + sin(radians($lat)) 
                * sin(radians(latitude))))";

        return $query->whereHas('miniTournament.competitionLocation', function ($q) use ($haversine, $radiusKm) {
            $q->select('*')
                ->whereRaw("$haversine < ?", [$radiusKm]);
        });
    }

    public function scopeWhereRound($query, int $round)
    {
        return $query->where('round_number', $round);
    }

    public function scopeWhereRoundNotNull($query)
    {
        return $query->whereNotNull('round_number');
    }

    public function scopeWhereRoundNotCompleted($query)
    {
        return $query->whereNotNull('round_number')
            ->where('status', '!=', self::STATUS_COMPLETED);
    }
}
