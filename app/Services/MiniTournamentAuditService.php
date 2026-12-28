<?php

namespace App\Services;

use App\Models\MiniTournamentAuditLog;
use Illuminate\Support\Facades\Schema;

class MiniTournamentAuditService
{
    public function record(
        int $miniTournamentId,
        ?int $actorId,
        string $action,
        ?string $targetType = null,
        ?int $targetId = null,
        ?array $before = null,
        ?array $after = null
    ): void {
        if (!Schema::hasTable('mini_tournament_audit_logs')) {
            return;
        }

        MiniTournamentAuditLog::create([
            'mini_tournament_id' => $miniTournamentId,
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'before_data' => $before,
            'after_data' => $after,
            'created_at' => now(),
        ]);
    }
}
