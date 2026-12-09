<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Đẩy cập nhật trận đấu / lịch thi đấu lên kênh public `tournament.{id}`.
 *
 * Chỉ cần 1 socket này khi trận được lưu (`action = 'saved'`) hoặc xác nhận (`action = 'confirmed'`):
 * - `match`: data bản mới nhất của trận theo đúng format của API `getBracket`
 *   (gồm `match_id`, `home_team`, `away_team`, `legs`, `sets`, `aggregate_score`, `winner_team_id`, `status`, `is_final`, ...)
 *   để client (Mobile & Web) ghi đè thẳng vào bracket.
 * - `is_confirmed`: true khi trận đã xác nhận kết quả -> client gọi lại API BXH điểm + hiệu số.
 * - `is_final`: true khi là trận chung kết / trận cuối của giải -> nếu `is_confirmed && is_final` thì client lấy BXH chung cuộc.
 */
class TournamentScheduleUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $tournamentId,
        public ?int $tournamentTypeId,
        public string $reason,
        public string $scope = 'match',
        public ?int $matchId = null,
        public ?array $match = null,
        public string $action = 'updated',
        public bool $isConfirmed = false,
        public bool $isFinal = false,
        public bool $isTournamentCompleted = false,
        public ?int $triggerMatchId = null,
        public ?int $version = null,
    ) {
        $this->version ??= (int) round(microtime(true) * 1000);
        $this->triggerMatchId ??= $this->matchId;
    }

    public function broadcastOn(): array
    {
        return [new Channel('tournament.' . $this->tournamentId)];
    }

    public function broadcastAs(): string
    {
        return 'tournament.schedule_updated';
    }

    public function broadcastWith(): array
    {
        return [
            'tournament_id' => $this->tournamentId,
            'tournament_type_id' => $this->tournamentTypeId,
            'action' => $this->action,
            'reason' => $this->reason,
            'scope' => $this->scope,
            'is_confirmed' => $this->isConfirmed,
            'is_final' => $this->isFinal,
            'is_tournament_completed' => $this->isTournamentCompleted,
            'match_id' => $this->matchId,
            'trigger_match_id' => $this->triggerMatchId,
            'match' => $this->match,
            'updated_at' => now()->toIso8601String(),
            'version' => $this->version,
        ];
    }
}
