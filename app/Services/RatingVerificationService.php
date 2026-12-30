<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Single Source of Truth cho luật Verify & Tính điểm trình VN-DUPR (Luật mới 30/12):
 *
 * 1. Người chơi được coi là "đã verify" khi thỏa:
 *    - Không phải khách (`is_guest = false`)
 *    - Có `is_anchor = true` (PICKI) HOẶC có 1 trong 3 huy hiệu: `ANCHOR`, `VERIFIED`, `PICKI`.
 *    (Không dùng `CHAMPION` làm điều kiện verify mặc định; không dùng `total_matches_has_anchor >= 10`
 *     làm nhánh tự thành mỏ neo — ai đã có huy hiệu VERIFIED thì giữ nguyên.)
 *
 * 2. Tính điểm trình:
 *    - Trận KHÔNG có ai verify VẪN tính điểm trình 100% (Kèo, Giải, Trận nhanh).
 *    - Chỉ KHÔNG tính điểm trình khi:
 *      (a) Người đang ở điểm <= 1.0 thua trận đó
 *      (b) Trận được đánh dấu không tính điểm trình (`disable_scoring` / `casual`)
 *      (c) Trận có khách (bỏ cả trận)
 *      (d) Kèo đấu không phải chế độ Thi đấu (`play_mode !== PLAY_MODE_COMPETITION`)
 *
 * 3. Đếm 10 trận để tự cấp VERIFIED:
 *    - CHỈ đếm trận có ít nhất 1 người đã verify (`hasAnyVerifiedUser($allUserIds)`).
 *    - Tối đa 3 trận được đếm / người / ngày.
 */
class RatingVerificationService
{
    public const VERIFY_MATCH_THRESHOLD = 10;

    public const MAX_DAILY_VERIFY_MATCHES = 3;

    /**
     * Chỉ 3 mã huy hiệu này (+ cờ is_anchor = PICKI) mới được coi là đã verify.
     */
    public const VERIFIED_BADGE_CODES = ['ANCHOR', 'VERIFIED', 'PICKI'];

    /**
     * Kiểm tra 1 user đã được verify hay chưa (dùng chung cho mọi màn & engine tính điểm).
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

        return $user->hasAnyBadge(self::VERIFIED_BADGE_CODES);
    }

    /**
     * Kiểm tra tập người chơi trong trận có ít nhất 1 người đã verify hay không.
     *
     * @param  array<int>  $userIds
     */
    public function hasAnyVerifiedUser(array $userIds): bool
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($ids)) {
            return false;
        }

        // Check is_anchor (PICKI) trong 1 query
        $directAnchor = DB::table('users')
            ->whereIn('id', $ids)
            ->where('is_guest', false)
            ->where('is_anchor', true)
            ->exists();

        if ($directAnchor) {
            return true;
        }

        // Check huy hiệu ANCHOR / VERIFIED / PICKI trong 1 query
        return DB::table('user_badges')
            ->join('badges', 'badges.id', '=', 'user_badges.badge_id')
            ->join('users', 'users.id', '=', 'user_badges.user_id')
            ->whereIn('user_badges.user_id', $ids)
            ->where('users.is_guest', false)
            ->whereIn('badges.code', self::VERIFIED_BADGE_CODES)
            ->exists();
    }

    /**
     * Ghi nhận +1 trận vào tiến độ verify (10 trận) cho tất cả user thật trong trận (Kèo, Giải, Trận nhanh):
     * - CHỈ đếm nếu trận có ít nhất 1 người đã verify (`hasAnyVerifiedUser`).
     * - Giới hạn tối đa 3 trận được đếm / người / ngày.
     * - Tự động cấp huy hiệu VERIFIED khi đạt >= 10 trận.
     *
     * @param  array<int>  $userIds
     */
    public function recordRatedMatchForUsers(array $userIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
        if (empty($ids)) {
            return;
        }

        // Chỉ đếm trận có ít nhất 1 người đã verify
        if (!$this->hasAnyVerifiedUser($ids)) {
            return;
        }

        $realUsers = User::whereIn('id', $ids)
            ->where('is_guest', false)
            ->get();

        if ($realUsers->isEmpty()) {
            return;
        }

        $badgeService = app(BadgeService::class);
        $today = now()->toDateString();
        $ttl = now()->endOfDay()->addHour();

        foreach ($realUsers as $user) {
            $cacheKey = "rating_verify_daily_count:{$user->id}:{$today}";
            $dailyCount = (int) Cache::get($cacheKey, 0);

            if ($dailyCount >= self::MAX_DAILY_VERIFY_MATCHES) {
                continue;
            }

            Cache::put($cacheKey, $dailyCount + 1, $ttl);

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
