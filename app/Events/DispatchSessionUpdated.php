<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Sự kiện realtime cho hệ thống Điều phối giải (Desktop/Tablet/Mobile BTC, Mobile Trọng tài & 1-3 Màn TV).
 * Kênh public: `dispatch.{sessionId}` và `dispatch.code.{code}`.
 */
class DispatchSessionUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $sessionId,
        public string $sessionCode,
        public string $action,
        public array $payload = [],
        public ?int $version = null,
    ) {
        $this->version ??= (int) round(microtime(true) * 1000);
    }

    public function broadcastOn(): array
    {
        return [
            new Channel("dispatch.{$this->sessionId}"),
            new Channel("dispatch.code.{$this->sessionCode}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'dispatch.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'session_id' => $this->sessionId,
            'session_code' => $this->sessionCode,
            'action' => $this->action,
            'payload' => $this->payload,
            'version' => $this->version,
            'updated_at' => now()->toIso8601String(),
        ];
    }
}
