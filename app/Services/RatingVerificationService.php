<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Single Source of Truth cho luật Verify & Tính điểm trình VN-DUPR (Luật anh Thắng chốt):
 *
 * 1. Người chơi được verify khi thỏa 1 trong 3 điều kiện:
 *    - Admin cấp mỏ neo (`is_anchor = true` hoặc huy hiệu `ANCHOR`)
 *    - Chơi đủ >= 10 trận được tính điểm trình (`total_matches_has_anchor >= 10` hoặc huy hiệu `VERIFIED`)
 *    - Vô địch giải có ít nhất 1 trận được tính điểm (huy hiệu `CHAMPION`)
 *
 * 2. Trận KHÔNG tính điểm trình khi gặp 1 trong 4 trường hợp:
 *    a) Người đang ở điểm <= 1.0 thua trận đó
 *    b) Trận được đánh dấu không tính điểm trình (`disable_scoring` / `casual`...)
 *    c) Trận có khách (bỏ cả trận)
 *    d) Mọi người trong trận đều chưa verify (`!hasAnyVerifiedUser($allUserIds)`)
 */
class RatingVerificationService
{
    public const VERIFY_MATCH_THRESHOLD = 10;

    /**
     * Kiểm tra 1 user đã được verify hay chưa (dùng chung cho cả `has_anchor` ở Resource lẫn 3 engine tính điểm).
     */
    public function isUserVerified(User|int|null $user): bool
    {
        if (!$user) {
            return false;
        }

        if (is_int($user)) {
            $user = User::find($user);
            if (!$user) {
                return false;
            }
        }

        if ($user->is_guest) {
            return false;
        }

        if ((bool) $user->is_anchor) {
            return true;
        }

        if ((int) ($user->total_matches_has_anchor ?? 0) >= self::VERIFY_MATCH_THRESHOLD) {
            return true;
        }

        return $user->hasAnyBadge(['ANCHOR', 'VERIFIED', 'CHAMPION']);
    }

    /**
     * Kiểm tra tập người chơi trong trận có ít nhất 1 người đã verify hay không (Luật d).
     *
     * @param  array<int>  $userIds
     */
    public function hasAnyVerifiedUser(array $userIds): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($ids)) {
            return false;
        }

        // Nhanh: check is_anchor hoặc total_matches_has_anchor >= 10 trong 1 query
        $directVerified = DB::table('users')
            ->whereIn('id', $ids)
            ->where('is_guest', false)
            ->where(function ($q) {
                $q->where('is_anchor', true)
                    ->orWhere('total_matches_has_anchor', '>=', self::VERIFY_MATCH_THRESHOLD);
            })
            ->exists();

        if ($directVerified) {
            return true;
        }

        // Check huy hiệu ANCHOR / VERIFIED / CHAMPION trong 1 query
        return DB::table('user_badges')
            ->join('badges', 'badges.id', '=', 'user_badges.badge_id')
            ->whereIn('user_badges.user_id', $ids)
            ->whereIn('badges.code', ['ANCHOR', 'VERIFIED', 'CHAMPION'])
            ->exists();
    }

    /**
     * Ghi nhận +1 trận được tính điểm trình cho tất cả user thật trong trận (Kèo, Giải, Trận nhanh),
     * và TỰ ĐỘNG cấp huy hiệu VERIFIED ngay khi đạt >= 10 trận (không bị chặn bởi các huy hiệu khác như MATCH_10,
     * và không phụ thuộc UserObserver::updated).
     *
     * @param  array<int>  $userIds
     */
    public function recordRatedMatchForUsers(array $userIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($ids)) {
            return;
        }

        $realUsers = User::whereIn('id', $ids)
            ->where('is_guest', false)
            ->get();

        if ($realUsers->isEmpty()) {
            return;
        }

        $badgeService = app(BadgeService::class);

        foreach ($realUsers as $user) {
            $newCount = ((int) ($user->total_matches_has_anchor ?? 0)) + 1;
            DB::table('users')
                ->where('id', $user->id)
                ->update(['total_matches_has_anchor' => $newCount]);

            if ($newCount >= self::VERIFY_MATCH_THRESHOLD && !$user->hasAnyBadge(['VERIFIED'])) {
                $badgeService->awardBadge($user->id, 'VERIFIED');
            }
        }
    }

    /**
     * Kiểm tra 1 Team trong giải đấu có khách (guest) hay không — query thẳng `team_members`
     * (KHÔNG dùng `Team::members()` vì `Team::members()` đã lọc bỏ `user_id IS NULL`).
     */
    public function teamHasGuest(?int $teamId): bool
    {
        if (!$teamId) {
            return false;
        }

        // 1. Guest không có user_id trong team_members
        $hasNullUserGuest = DB::table('team_members')
            ->where('team_id', $teamId)
            ->whereNull('user_id')
            ->exists();

        if ($hasNullUserGuest) {
            return true;
        }

        // 2. User có is_guest = 1 trong team_members
        $hasGuestUser = DB::table('team_members')
            ->join('users', 'users.id', '=', 'team_members.user_id')
            ->where('team_members.team_id', $teamId)
            ->where('users.is_guest', true)
            ->exists();

        if ($hasGuestUser) {
            return true;
        }

        // 3. Participant có is_guest = 1 gắn với team_members.participant_id
        return DB::table('team_members')
            ->join('participants', 'participants.id', '=', 'team_members.participant_id')
            ->where('team_members.team_id', $teamId)
            ->where('participants.is_guest', true)
            ->exists();
    }
}
