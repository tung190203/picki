<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Sự kiện realtime nhẹ cho kèo đấu v2.
 * Chỉ báo phần nào thay đổi (tournament | participants | matches | money),
 * máy nhận tự gọi lại API theo quyền của mình. Phát bằng toOthers().
 */
class MiniTournamentUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $miniTournamentId,
        public array $parts = ['tournament'],
        public ?int $matchId = null
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('mini-tournament.' . $this->miniTournamentId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'mini_tournament.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'mini_tournament_id' => $this->miniTournamentId,
            'parts' => array_values(array_unique($this->parts)),
            'match_id' => $this->matchId,
        ];
    }
}
