<?php

namespace App\Http\Resources;

use App\Models\Sport;
use App\Models\User;
use App\Services\BadgeService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    private static ?Sport $_cachedPickleballSport = null;

    protected static function getPickleballSport(): ?Sport
    {
        if (self::$_cachedPickleballSport === null) {
            self::$_cachedPickleballSport = Sport::where('slug', 'pickleball')->first();
        }

        return self::$_cachedPickleballSport;
    }

    public function toArray(Request $request): array
    {
        if (!$this->resource) {
            return [];
        }

        $currentUser = $request->user();
        $isSelfOrAdmin = ($currentUser && (
            (int) $currentUser->id === (int) $this->id
            || User::isAppAdmin((int) $currentUser->id)
        )) || $request->is('api/auth/*');
        $isFollow = false;
        $isFriend = false;

        if ($currentUser) {
            if (isset($this->is_following_count)) {
                $isFollow = (bool) $this->is_following_count;
            }
            if (isset($this->is_followed_by_count) && isset($this->is_following_count)) {
                $isFriend = (bool) ($this->is_following_count && $this->is_followed_by_count);
            }
        }

        return [
            'id' => $this->id,
            'full_name' => $this->full_name,
            'phone' => $isSelfOrAdmin ? $this->phone : null,
            'email' => $isSelfOrAdmin ? $this->email : null,
            'visibility' => $this->visibility,
            'avatar_url' => $this->avatar_url,
            'thumbnail' => $this->thumbnail,
            'location_id' => $this->location_id,
            'latitude' => $isSelfOrAdmin ? $this->latitude : null,
            'longitude' => $isSelfOrAdmin ? $this->longitude : null,
            'address' => $isSelfOrAdmin ? $this->address : null,
            'about' => $this->about,
            'role' => $this->role,
            'email_verified_at' => $this->email_verified_at,
            'is_profile_completed' => $this->is_profile_completed,
            'trust_score' => (float) $this->trust_score,
            'gender' => $this->gender,
            'gender_text' => $this->gender_text,
            'date_of_birth' => $isSelfOrAdmin && $this->date_of_birth ? Carbon::parse($this->date_of_birth)->format('d-m-Y') : null,
            'age_years' => $this->age_years,
            'age_group' => $this->age_group,
            'play_times' => $this->relationLoaded('playTimes') ? UserPlayTimeResource::collection($this->playTimes) : [],
            'sports' => $this->relationLoaded('sports')
                ? UserSportResource::collection($this->sports->sortByDesc('id')->unique('sport_id')->values())
                : [],
            'clubs' => $this->relationLoaded('clubs') ? ClubResource::collection($this->clubs) : [],
            'is_follow' => $isFollow,
            'is_friend' => $isFriend,
            'vn_rank' => $this->vn_rank ?? null,
            'weekly_change' => $currentUser ? ($this->weekly_change ?? null) : null,
            'rank_percentile' => $this->rank_percentile !== null ? (float) $this->rank_percentile : null,
            'friends_count' => (int) ($this->friends_count ?? 0),
            'followers_count' => (int) ($this->followers_count ?? 0),
            'following_count' => (int) ($this->following_count ?? 0),
            'last_login' => $isSelfOrAdmin ? $this->last_login?->toISOString() : null,
            'is_online' => $this->isOnline(),
            'is_super_admin' => (bool) $this->is_super_admin,
            'primary_badge' => $this->getBatchBadge('primary_badge'),
            'is_banned' => (bool) $this->is_banned,
            'is_guest' => (bool) $this->is_guest,
            'has_advanced_mini_tournament' => (bool) ($this->has_advanced_mini_tournament ?? $this->hasAdvancedMiniTournament()),
            'latest_used_qr' => $isSelfOrAdmin ? $this->latest_used_qr : null,
            'created_at' => $this->created_at?->toISOString(),
            'spcn_request' => $this->spcn_request ?? null,
            'dupr_request' => $this->dupr_request ?? null,
            'badges' => $this->getBatchBadge('badges'),
            'featured_badges' => $this->getBatchBadge('featured_badges'),
            'platform' => $this->platform,
            'total_matches' => $this->preloaded_sport_stats['total_matches'] ?? 0,
            'theme_mode' => $this->theme_mode ?? 'system',
            'settings' => !empty($this->settings) ? (is_array($this->settings) && empty($this->settings) ? (object) [] : $this->settings) : (object) [],
        ];
    }

    /**
     * Get badge data from batch preload if available.
     */
    private function getBatchBadge(string $key): mixed
    {
        $batchBadges = request()->attributes->get('batch_badges', []);
        if (isset($batchBadges[$this->id])) {
            return $batchBadges[$this->id][$key] ?? null;
        }
        // Fallback to individual query if batch not available
        $badgeService = app(BadgeService::class);
        if ($key === 'primary_badge') {
            return $badgeService->getPrimaryBadge($this->id);
        }
        $badges = $badgeService->getUserBadges($this->id);

        return $badges[$key] ?? null;
    }
}
