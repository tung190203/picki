<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Đẩy cập nhật BXH các bảng (điểm + hiệu số) và BXH chung cuộc lên kênh public `tournament.{id}`.
 *
 * Payload được giữ gọn (< 8KB để luôn an toàn với giới hạn 10KB của Pusher):
 * - Chỉ chứa id + số liệu (điểm, hiệu số, số trận, thứ hạng), không gửi avatar/members.
 * - Với giải cực lớn vượt ngưỡng 8KB: `truncated = true`, mảng rankings rỗng -> client
 *   tự gọi lại GET /api/tournament-types/{tournamentId}/rank.
 */
class TournamentStandingsUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $tournamentId,
        public int $tournamentTypeId,
        public int $format,
        public bool $isCompleted,
        public string $reason,
        public ?int $triggerMatchId = null,
        public array $groupRankings = [],
        public array $overallRankings = [],
        public bool $truncated = false,
        public ?int $version = null,
    ) {
        $this->version ??= (int) round(microtime(true) * 1000);
    }

    public function broadcastOn(): array
    {
        return [new Channel('tournament.' . $this->tournamentId)];
    }

    public function broadcastAs(): string
    {
        return 'tournament.standings_updated';
    }

    public function broadcastWith(): array
    {
        return [
            'tournament_id' => $this->tournamentId,
            'tournament_type_id' => $this->tournamentTypeId,
            'format' => $this->format,
            'is_completed' => $this->isCompleted,
            'reason' => $this->reason,
            'trigger_match_id' => $this->triggerMatchId,
            'truncated' => $this->truncated,
            'group_rankings' => $this->groupRankings,
            'overall_rankings' => $this->overallRankings,
            'updated_at' => now()->toIso8601String(),
            'version' => $this->version,
        ];
    }
}
