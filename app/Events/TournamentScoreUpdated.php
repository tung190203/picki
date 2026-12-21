<?php

namespace App\Events;

use App\Models\Matches;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Đẩy tỉ số mọi trận của một giải lên kênh public `tournament.{id}`.
 *
 * Màn picker đứng ở giải A thì chỉ subscribe kênh này — không phải nghe từng trận,
 * và không nhận nhiễu từ giải khác.
 */
class TournamentScoreUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    private const MAX_PAYLOAD_BYTES = 8500;

    public function __construct(public int $tournamentId, public Matches $match) {}

    public function broadcastOn(): array
    {
        return [new Channel('tournament.' . $this->tournamentId)];
    }

    public function broadcastAs(): string
    {
        return 'tournament.score_updated';
    }

    public function broadcastWith(): array
    {
        $matches = self::snapshot($this->tournamentId, $this->match->id);
        $payload = [
            'tournament_id' => $this->tournamentId,
            'trigger_match_id' => $this->match->id,
            'version' => (int) $this->match->match_version,
            'matches' => $matches,
        ];

        while (count($matches) > 1 && strlen((string) json_encode($payload, JSON_UNESCAPED_UNICODE)) > self::MAX_PAYLOAD_BYTES) {
            array_pop($matches);
            $payload['matches'] = $matches;
        }

        return $payload;
    }

    /**
     * Snapshot các trận đang diễn ra của giải (+ trận vừa trigger để FE nhận
     * trạng thái finish/completed ngay khi chốt trận).
     *
     * Chỉ lấy trận đang đá + trigger_match để payload luôn nhỏ hơn giới hạn 10KB của Pusher,
     * kể cả với các giải đông đội (50-200+ trận).
     */
    public static function snapshot(int $tournamentId, ?int $triggerMatchId = null): array
    {
        $query = static::buildQuery($tournamentId)
            ->where(function (Builder $q) use ($triggerMatchId) {
                $q->where(function (Builder $live) {
                    $live->whereNotNull('started_at')
                        ->where(function (Builder $st) {
                            $st->whereNull('status')
                                ->orWhere('status', '!=', Matches::STATUS_COMPLETED);
                        })
                        ->where(function (Builder $ls) {
                            $ls->whereNull('live_status')
                                ->orWhere('live_status', '!=', Matches::LIVE_STATUS_FINISHED);
                        })
                        ->where(function (Builder $confirm) {
                            $confirm->whereNull('home_team_confirm')
                                ->orWhere('home_team_confirm', '!=', 1)
                                ->orWhereNull('away_team_confirm')
                                ->orWhere('away_team_confirm', '!=', 1);
                        });
                });

                if ($triggerMatchId !== null) {
                    $q->orWhere('matches.id', $triggerMatchId);
                }
            })
            ->with('results');

        $rows = $query->get();

        // Đảm bảo trận trigger luôn đứng đầu và giới hạn tối đa 40 trận (~7.6KB < 10240B Pusher)
        if ($triggerMatchId !== null) {
            $rows = $rows->sortByDesc(fn (Matches $m) => (int) $m->id === $triggerMatchId ? 1 : 0)->values();
        }
        $rows = $rows->take(40);

        return $rows
            ->map(function (Matches $m) {
                $currentSet = (int) ($m->current_set ?: 1);
                // Phải lấy dòng của ĐỘI NHÀ: `team_score` là điểm của chính đội đó,
                // lấy nhầm dòng đội khách sẽ đảo ngược tỉ số team1/team2.
                $result = $m->results->firstWhere(
                    fn ($r) => (int) $r->set_number === $currentSet
                        && (int) $r->team_id === (int) $m->home_team_id
                );

                return [
                    'match_id' => $m->id,
                    'current_set' => $currentSet,
                    'live_status' => $m->live_status,
                    'team1_score' => (int) ($result?->team_score ?? 0),
                    'team2_score' => (int) ($result?->opponent_score ?? 0),
                    'version' => (int) $m->match_version,
                    'is_going_on' => static::isGoingOn($m),
                    // `status`/`is_finished` để FE không phải gọi lại API sau khi confirm.
                    'status' => $m->status,
                    'is_finished' => $m->status === Matches::STATUS_COMPLETED
                        || $m->live_status === Matches::LIVE_STATUS_FINISHED,
                ];
            })
            ->values()
            ->toArray();
    }

    /**
     * Truy vấn các trận thuộc giải (qua tournament_types.tournament_id).
     */
    public static function buildQuery(int $tournamentId): Builder
    {
        return Matches::query()
            ->whereHas('tournamentType', fn (Builder $q) => $q->where('tournament_id', $tournamentId))
            ->where('is_bye', 0)
            ->whereNotNull('home_team_id')
            ->whereNotNull('away_team_id');
    }

    public static function isGoingOn(Matches $match): bool
    {
        if (!$match->started_at) {
            return false;
        }
        if ($match->status === 'completed') {
            return false;
        }
        // Trận đã kết thúc (trọng tài bấm "finish") -> không còn "đang đá".
        if ($match->live_status === Matches::LIVE_STATUS_FINISHED) {
            return false;
        }

        // Hai đội đã xác nhận => kết quả chốt, không còn "đang đá".
        return !($match->home_team_confirm && $match->away_team_confirm);
    }
}
