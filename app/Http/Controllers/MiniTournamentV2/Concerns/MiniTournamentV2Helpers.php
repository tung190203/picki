<?php

namespace App\Http\Controllers\MiniTournamentV2\Concerns;

use App\Events\MiniTournamentUpdated;
use App\Models\MiniParticipant;
use App\Models\MiniParticipantPayment;
use App\Models\MiniTournament;
use App\Models\MiniTournamentRefund;
use App\Models\MiniTournamentStaff;
use App\Notifications\MiniTournamentV2EventNotification;
use Throwable;

trait MiniTournamentV2Helpers
{
    /**
     * Giữ nguyên RBAC hiện tại: Admin / BTC / Trọng tài (MiniTournamentStaff).
     * Bỏ vai Giữ tiền / Điều phối riêng và bỏ giao người ghi điểm (Màn 6).
     */
    protected function isOwnerOrAdmin(MiniTournament $tournament, int $userId): bool
    {
        if ((int) $tournament->created_by === $userId) {
            return true;
        }

        return $tournament->miniTournamentStaffs()
            ->where('user_id', $userId)
            ->where('role', MiniTournamentStaff::ROLE_ADMIN)
            ->exists();
    }

    protected function canManageMoney(MiniTournament $tournament, int $userId): bool
    {
        if ($this->isOwnerOrAdmin($tournament, $userId)) {
            return true;
        }

        if ($tournament->miniTournamentStaffs()
            ->where('user_id', $userId)
            ->where('role', MiniTournamentStaff::ROLE_STAFF)
            ->exists()) {
            return true;
        }

        return $tournament->treasurer_user_id !== null
            && (int) $tournament->treasurer_user_id === $userId;
    }

    protected function canCoordinate(MiniTournament $tournament, int $userId): bool
    {
        if ($this->isOwnerOrAdmin($tournament, $userId)) {
            return true;
        }

        return $tournament->miniTournamentStaffs()
            ->where('user_id', $userId)
            ->whereIn('role', [MiniTournamentStaff::ROLE_STAFF, MiniTournamentStaff::ROLE_REFEREE])
            ->exists();
    }

    protected function canScoreMatch(MiniTournament $tournament, int $userId): bool
    {
        return $this->canCoordinate($tournament, $userId);
    }

    protected function lifecycleToLegacyStatus(string $lifecycleStatus): int
    {
        return match ($lifecycleStatus) {
            MiniTournament::LIFECYCLE_DRAFT => MiniTournament::STATUS_DRAFT,
            MiniTournament::LIFECYCLE_PUBLISHED, MiniTournament::LIFECYCLE_PLAYING => MiniTournament::STATUS_OPEN,
            MiniTournament::LIFECYCLE_CLOSED => MiniTournament::STATUS_CLOSED,
            MiniTournament::LIFECYCLE_CANCELLED => MiniTournament::STATUS_CANCELLED,
            default => MiniTournament::STATUS_OPEN,
        };
    }

    protected function participantDisplayName(MiniParticipant $participant): string
    {
        if ($participant->is_guest) {
            return (string) ($participant->guest_name ?: $participant->user?->full_name ?: 'Khách');
        }

        return (string) ($participant->user?->full_name ?: 'Người chơi #' . $participant->id);
    }

    protected function createPendingRefundIfPaid(
        MiniTournament $tournament,
        MiniParticipant $participant,
        string $reason
    ): ?MiniTournamentRefund {
        $payments = MiniParticipantPayment::where('mini_tournament_id', $tournament->id)
            ->where('participant_id', $participant->id)
            ->where('status', MiniParticipantPayment::STATUS_CONFIRMED)
            ->where('payment_method', '!=', MiniParticipantPayment::METHOD_EXEMPT)
            ->get();

        $paidAmount = (int) $payments->sum(fn ($p) => (int) ($p->amount_paid > 0 ? $p->amount_paid : $p->amount));
        if ($paidAmount <= 0) {
            return null;
        }

        $firstPayment = $payments->first();
        $method = $firstPayment?->payment_method ?: MiniParticipantPayment::METHOD_TRANSFER;

        $existing = MiniTournamentRefund::where('mini_tournament_id', $tournament->id)
            ->where('participant_id', $participant->id)
            ->where('status', MiniTournamentRefund::STATUS_PENDING)
            ->first();

        if ($existing) {
            return $existing;
        }

        return MiniTournamentRefund::create([
            'mini_tournament_id' => $tournament->id,
            'participant_id' => $participant->id,
            'user_id' => $participant->user_id,
            'payment_id' => $firstPayment?->id,
            'participant_name' => $this->participantDisplayName($participant),
            'amount' => $paidAmount,
            'payment_method' => $method,
            'reason' => $reason,
            'status' => MiniTournamentRefund::STATUS_PENDING,
        ]);
    }

    protected function broadcastTournamentUpdated(int $tournamentId, array $parts, ?int $matchId = null): void
    {
        try {
            broadcast(new MiniTournamentUpdated($tournamentId, $parts, $matchId))->toOthers();
        } catch (Throwable $e) {
            // Broadcast errors must never break the HTTP response
        }
    }

    protected function notifyUsersExceptActor(
        iterable $users,
        ?int $actorId,
        string $type,
        string $title,
        string $body,
        array $meta = []
    ): void {
        $seen = [];
        foreach ($users as $user) {
            if (!$user || !isset($user->id)) {
                continue;
            }
            $uid = (int) $user->id;
            if ($actorId !== null && $uid === $actorId) {
                continue;
            }
            if (isset($seen[$uid])) {
                continue;
            }
            $seen[$uid] = true;

            try {
                $user->notify(new MiniTournamentV2EventNotification($type, $title, $body, $meta));
            } catch (Throwable $e) {
                // Notification failure must never break the main transaction
            }
        }
    }
}
