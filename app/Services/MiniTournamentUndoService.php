<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Lưu snapshot hoàn tác (Undo) trong Cache với TTL 15 giây (dư biên cho 6 giây UI).
 */
class MiniTournamentUndoService
{
    public const TTL_SECONDS = 15;

    public function createToken(int $miniTournamentId, int $actorId, string $action, array $payload): string
    {
        $token = Str::uuid()->toString();
        Cache::put($this->cacheKey($miniTournamentId, $token), [
            'actor_id' => $actorId,
            'action' => $action,
            'payload' => $payload,
            'created_at' => now()->toIso8601String(),
        ], now()->addSeconds(self::TTL_SECONDS));

        return $token;
    }

    public function consumeToken(int $miniTournamentId, string $token): ?array
    {
        $data = Cache::pull($this->cacheKey($miniTournamentId, $token));

        return is_array($data) ? $data : null;
    }

    private function cacheKey(int $miniTournamentId, string $token): string
    {
        return "mini_undo:{$miniTournamentId}:{$token}";
    }
}
