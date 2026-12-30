<?php

namespace App\Services\Club;

use App\Enums\ClubMemberRole;
use App\Enums\ClubMembershipStatus;
use App\Enums\ClubMemberStatus;
use App\Enums\ClubStatus;
use App\Exceptions\BusinessException;
use App\Jobs\SendPushJob;
use App\Models\Club\Club;
use App\Models\Club\ClubMember;
use App\Models\Club\ClubProfile;
use App\Models\Follow;
use App\Models\User;
use App\Notifications\ClubDissolvedNotification;
use App\Notifications\ClubRenamedNotification;
use App\Services\ImageOptimizationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ClubService
{
    public function __construct(
        protected ImageOptimizationService $imageService,
        protected ClubMemberService $memberService,
        protected ClubWalletService $walletService
    ) {}

    public function createClub(array $data, int $userId): Club
    {
        return DB::transaction(function () use ($data, $userId) {
            $logoPath = null;
            if (isset($data['logo_url']) && $data['logo_url'] instanceof UploadedFile) {
                $logoPath = $this->imageService->optimize($data['logo_url'], 'logos');
            }

            $coverPath = null;
            if (isset($data['cover_image_url']) && $data['cover_image_url'] instanceof UploadedFile) {
                $coverPath = $this->imageService->optimize($data['cover_image_url'], 'covers');
            }

            $status = $data['status'] ?? ClubStatus::Active->value;
            $isPublic = $data['is_public'] ?? true;

            $club = Club::create([
                'name' => $data['name'],
                'address' => $data['address'] ?? null,
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
                'logo_url' => $logoPath,
                'status' => $status,
                'is_public' => $isPublic,
                'created_by' => $userId,
            ]);

            ClubProfile::create([
                'club_id' => $club->id,
                'cover_image_url' => $coverPath,
                'description' => $data['description'] ?? null,
            ]);

            ClubMember::create([
                'club_id' => $club->id,
                'user_id' => $userId,
                'role' => ClubMemberRole::Admin,
                'membership_status' => ClubMembershipStatus::Joined,
                'status' => ClubMemberStatus::Active,
                'joined_at' => now(),
            ]);

            $this->walletService->createWallet($club, [
                'currency' => 'VND',
            ]);

            $club->load([
                'members.user' => function ($q) {
                    $q->select(['id', 'full_name', 'avatar_url', 'email', 'gender']);
                },
                'profile',
                'creator',
            ]);

            return $club;
        });
    }

    /**
     * Sync danh sách sân nhà cho CLB.
     * Input: mảng [{ competition_location_id, position?, distance_km?, events_hosted_count? }, ...]
     * Hành vi: xoá hết dòng pivot cũ của club_id rồi insert lại (idempotent).
     * Nếu input rỗng → xoá hết, CLB không còn sân nhà.
     *
     * ponytail: sync-all-then-insert đơn giản, OK cho ≤ 5 sân / CLB.
     * Nâng cấp thành upsert diff khi frontend cần PATCH từng dòng.
     */
    public function setHomeCourts(Club $club, array $locations): Club
    {
        return DB::transaction(function () use ($club, $locations) {
            DB::table('club_competition_locations')
                ->where('club_id', $club->id)
                ->delete();

            foreach (array_values($locations) as $idx => $row) {
                DB::table('club_competition_locations')->insert([
                    'club_id' => $club->id,
                    'competition_location_id' => (int) $row['competition_location_id'],
                    'position' => (int) ($row['position'] ?? $idx),
                    // distance_km & events_hosted_count được tính lúc GET (xem ClubHomeCourtService)
                    'distance_km' => null,
                    'events_hosted_count' => 0,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $club->fresh('homeCourts');
        });
    }

    public function updateClub(Club $club, array $data, int $userId): Club
    {
        if (!$club->canManage($userId)) {
            throw new BusinessException('Chỉ admin/manager/secretary mới có quyền cập nhật CLB');
        }

        if (array_key_exists('footer', $data) && !$club->canEditFooter($userId)) {
            throw new BusinessException('Chỉ admin và thư ký mới có quyền sửa thông tin footer');
        }

        if (isset($data['qr_code_enabled']) && $data['qr_code_enabled']) {
            $hasNewImage = isset($data['qr_code_image_url']) && $data['qr_code_image_url'] instanceof UploadedFile;
            $hasExistingImage = $club->profile && $club->profile->qr_code_image_url;

            if (!$hasNewImage && !$hasExistingImage) {
                throw new BusinessException('Vui lòng tải lên ảnh QR code khi bật tính năng này');
            }
        }

        return DB::transaction(function () use ($club, $data) {
            $oldName = $club->name;

            $logoPath = $club->getRawOriginal('logo_url');
            if (isset($data['logo_url']) && $data['logo_url'] instanceof UploadedFile) {
                if ($logoPath) {
                    $this->deleteImages($logoPath);
                }
                $logoPath = $this->imageService->optimize($data['logo_url'], 'logos');
            }

            $club->update([
                'name' => $data['name'] ?? $club->name,
                'address' => $data['address'] ?? $club->address,
                'latitude' => $data['latitude'] ?? $club->latitude,
                'longitude' => $data['longitude'] ?? $club->longitude,
                'logo_url' => $logoPath,
                'status' => $data['status'] ?? $club->status,
                'is_public' => $data['is_public'] ?? $club->is_public,
                'rules' => $data['rules'] ?? $club->rules,
                'recurring_schedule_text' => $data['recurring_schedule_text'] ?? $club->recurring_schedule_text,
            ]);

            $profile = $club->profile;

            if (isset($data['cover_image_url']) && $data['cover_image_url'] instanceof UploadedFile) {
                if ($profile && $profile->getRawCoverImagePath()) {
                    $this->deleteImages($profile->getRawCoverImagePath());
                }
                $coverPath = $this->imageService->optimize($data['cover_image_url'], 'covers');

                if ($profile) {
                    $profile->update(['cover_image_url' => $coverPath]);
                } else {
                    $profile = ClubProfile::create([
                        'club_id' => $club->id,
                        'cover_image_url' => $coverPath,
                    ]);
                }
            }

            if (isset($data['qr_code_image_url']) && $data['qr_code_image_url'] instanceof UploadedFile) {
                if (!$profile) {
                    $profile = $club->profile;
                }

                if ($profile && $profile->getRawQrCodeImagePath()) {
                    $this->deleteImages($profile->getRawQrCodeImagePath());
                }

                $qrCodePath = $this->imageService->optimizeThumbnail($data['qr_code_image_url'], 'qr_codes', 90);

                if ($profile) {
                    $profile->update(['qr_code_image_url' => $qrCodePath]);
                } else {
                    $profile = ClubProfile::create([
                        'club_id' => $club->id,
                        'qr_code_image_url' => $qrCodePath,
                    ]);
                }
            }

            if (isset($data['qr_zalo']) && $data['qr_zalo'] instanceof UploadedFile) {
                if (!$profile) {
                    $profile = $club->profile;
                }

                if ($profile && $profile->getRawQrZaloPath()) {
                    $this->deleteImages($profile->getRawQrZaloPath());
                }

                $qrZaloPath = $this->imageService->optimizeThumbnail($data['qr_zalo'], 'zalo_qr', 90);

                if ($profile) {
                    $profile->update(['qr_zalo' => $qrZaloPath]);
                } else {
                    $profile = ClubProfile::create([
                        'club_id' => $club->id,
                        'qr_zalo' => $qrZaloPath,
                    ]);
                }
            }

            if (!empty($data['remove_qr_zalo'])) {
                if (!$profile) {
                    $profile = $club->profile;
                }

                if ($profile && $profile->getRawQrZaloPath()) {
                    $this->deleteImages($profile->getRawQrZaloPath());
                }

                if ($profile) {
                    $settings = $profile->settings;
                    $settings = is_array($settings) ? $settings : [];
                    $settings['qr_zalo_enabled'] = false;

                    $profile->update([
                        'qr_zalo' => null,
                        'settings' => $settings,
                    ]);
                }
            }

            $profileFields = ['description', 'phone', 'email', 'website', 'city', 'province', 'country', 'footer', 'zalo_link', 'zalo_link_enabled', 'qr_zalo_enabled', 'qr_code_enabled'];
            if (collect($profileFields)->some(fn ($field) => isset($data[$field]))) {
                if (!$profile) {
                    $profile = $club->profile;
                }

                $socialLinks = $profile && is_array($profile->social_links) ? $profile->social_links : [];
                $settings = $profile && is_array($profile->settings) ? $profile->settings : [];

                if (isset($data['qr_code_enabled'])) {
                    $settings['qr_code_enabled'] = (bool) $data['qr_code_enabled'];
                }
                if (isset($data['zalo_link_enabled'])) {
                    $settings['zalo_link_enabled'] = (bool) $data['zalo_link_enabled'];
                }
                if (isset($data['qr_zalo_enabled'])) {
                    $settings['qr_zalo_enabled'] = (bool) $data['qr_zalo_enabled'];
                }

                if (empty($socialLinks)) {
                    $socialLinks = (object) [];
                }
                if (empty($settings)) {
                    $settings = (object) [];
                }

                $profileUpdate = [
                    'description' => $data['description'] ?? $profile?->description ?? null,
                    'phone' => $data['phone'] ?? $profile?->phone ?? null,
                    'email' => $data['email'] ?? $profile?->email ?? null,
                    'website' => $data['website'] ?? $profile?->website ?? null,
                    'city' => $data['city'] ?? $profile?->city ?? null,
                    'province' => $data['province'] ?? $profile?->province ?? null,
                    'country' => $data['country'] ?? $profile?->country ?? null,
                    'footer' => array_key_exists('footer', $data) ? ($data['footer'] ?: null) : ($profile?->footer ?? null),
                    'social_links' => $socialLinks,
                    'settings' => $settings,
                ];

                if (array_key_exists('zalo_link', $data)) {
                    $profileUpdate['zalo_link'] = $data['zalo_link'] ?: null;
                }

                if ($profile) {
                    $profile->update($profileUpdate);
                } else {
                    $profileUpdate['club_id'] = $club->id;
                    $profileUpdate['zalo_link'] = array_key_exists('zalo_link', $data) ? ($data['zalo_link'] ?: null) : null;
                    $profile = ClubProfile::create($profileUpdate);
                }
            }

            $newName = $club->name;
            if (isset($data['name']) && $oldName !== $newName) {
                $message = "CLB {$oldName} đã được quản trị viên đổi tên thành {$newName}";
                // Eager-load user to avoid N+1: activeMembers()->with('user') vs lazy-load in loop
                $club->activeMembers()->with('user')->each(function (ClubMember $member) use ($club, $oldName, $newName, $message) {
                    $user = $member->user;
                    if ($user) {
                        $user->notify(new ClubRenamedNotification($club, $oldName, $newName));
                        SendPushJob::dispatch($user->id, 'CLB đã đổi tên', $message, [
                            'type' => 'CLUB_RENAMED',
                            'club_id' => (string) $club->id,
                        ]);
                    }
                });
            }

            $club->refresh()->load([
                'members.user' => function ($q) {
                    $q->select(['id', 'full_name', 'avatar_url', 'email', 'gender']);
                },
                'profile',
                'creator',
            ]);

            return $club;
        });
    }

    public function deleteClub(Club $club, int $userId): void
    {
        if (!User::isAppAdmin($userId)) {
            throw new BusinessException(
                'Chỉ quản trị viên hệ thống mới có thể xoá CLB. Vui lòng gửi đề nghị xoá CLB.',
                403
            );
        }

        DB::transaction(function () use ($club, $userId) {
            $club->activeMembers()->with('user')->each(function (ClubMember $member) use ($club, $userId) {
                if ($member->user_id === $userId) {
                    return;
                }
                $user = $member->user;
                if ($user) {
                    $user->notify(new ClubDissolvedNotification($club));
                    SendPushJob::dispatch($user->id, 'CLB đã giải tán', "CLB {$club->name} đã bị giải tán", [
                        'type' => 'CLUB_DISSOLVED',
                        'club_id' => (string) $club->id,
                    ]);
                }
            });

            $logoPath = $club->getRawOriginal('logo_url');
            if ($logoPath) {
                $this->deleteImages($logoPath);
            }

            if ($club->profile) {
                $coverPath = $club->profile->getRawCoverImagePath();
                if ($coverPath) {
                    $this->deleteImages($coverPath);
                }
            }

            $club->delete();
        });
    }

    public function restoreClub(Club $club, int $userId): Club
    {
        $isCreator = $club->created_by === $userId;
        $isSystemAdmin = User::isAdmin($userId);

        if (!$isCreator && !$isSystemAdmin) {
            throw new BusinessException('Chỉ người tạo CLB hoặc admin hệ thống mới có quyền khôi phục CLB');
        }

        $club->restore();
        $club->refresh()->load([
            'members.user' => function ($q) {
                $q->select(['id', 'full_name', 'avatar_url', 'email', 'gender']);
            },
            'profile',
            'creator',
        ]);

        return $club;
    }

    /**
     * Get club detail — access control + membership flags.
     *
     * Does NOT load members list. Member loading is done by ClubDetailAssembler
     * which calls this method first, then adds members based on $club->is_member.
     */
    public function getClubDetail(Club $club, ?int $userId): Club
    {
        // Check banned + private club access using cached is_super_admin
        $isSuperAdmin = $userId && User::isSuperAdmin($userId);

        if ($club->status === ClubStatus::Suspended) {
            if (!$isSuperAdmin) {
                throw new BusinessException('CLB này đang bị đình chỉ và không thể truy cập');
            }
        }

        // Pre-load membership status FIRST (1 query) — this sets $club->is_member
        if ($userId) {
            $this->attachMembershipStatus([$club], $userId);
        }

        if (!$club->is_public) {
            if (!$userId) {
                throw new BusinessException('CLB này là riêng tư. Bạn cần đăng nhập để xem');
            }
            // Cho phép thành viên đang tham gia, super admin, HOẶC người đang có lời mời (Pending + invited_by != null) xem CLB riêng tư
            $hasPendingInvite = ClubMember::where('club_id', $club->id)
                ->where('user_id', $userId)
                ->where('membership_status', ClubMembershipStatus::Pending)
                ->whereNotNull('invited_by')
                ->exists();
            if (!$club->is_member && !$isSuperAdmin && !$hasPendingInvite) {
                throw new BusinessException('Bạn không có quyền xem CLB riêng tư này');
            }
        }

        // NOTE: Members list loading moved to ClubDetailAssembler.
        // Do NOT load members here — Assembler decides based on include options.

        return $club;
    }

    public function searchClubs(array $filters, ?int $userId): LengthAwarePaginator
    {
        $query = Club::select([
            'id', 'name', 'address', 'latitude', 'longitude', 'logo_url',
            'status', 'is_public', 'is_verified', 'is_banned', 'created_by', 'created_at',
        ])
            ->with(['profile:id,club_id,cover_image_url,description'])
            ->withCount('activeMembers')
            ->withCount('guestProfiles')
            ->orderBy('created_at', 'desc');

        if ($userId) {
            $isSuperAdmin = User::isSuperAdmin($userId);
            $query->where(function ($q) use ($userId, $isSuperAdmin) {
                $q->where('is_public', true);
                if ($isSuperAdmin) {
                    $q->orWhere('is_public', false);
                } else {
                    $q->orWhereHas('members', function ($memberQuery) use ($userId) {
                        $memberQuery->where('user_id', $userId)
                            ->where('membership_status', ClubMembershipStatus::Joined)
                            ->where('status', ClubMemberStatus::Active);
                    });
                }
            });
        } else {
            $query->where('is_public', true);
        }

        if (!empty($filters['name'])) {
            $query->search(['name'], $filters['name']);
        }

        if (!empty($filters['address'])) {
            $query->search(['address'], $filters['address']);
        }

        $hasFilter = !empty($filters['name']) || !empty($filters['address']);

        if (
            !$hasFilter &&
            (!empty($filters['minLat']) ||
                !empty($filters['maxLat']) ||
                !empty($filters['minLng']) ||
                !empty($filters['maxLng']))
        ) {
            $query->inBounds(
                $filters['minLat'],
                $filters['maxLat'],
                $filters['minLng'],
                $filters['maxLng']
            );
        }

        if (!empty($filters['lat']) && !empty($filters['lng'])) {
            $query->orderByDistance($filters['lat'], $filters['lng']);
        }

        if (!empty($filters['lat']) && !empty($filters['lng']) && !empty($filters['radius'])) {
            $query->nearBy($filters['lat'], $filters['lng'], $filters['radius']);
        }

        if (!empty($filters['sub_tab']) && $filters['sub_tab'] !== 'all') {
            $query->applyTimeline($filters['sub_tab'], $userId);
        }

        $perPage = $filters['per_page'] ?? $filters['perPage'] ?? Club::PER_PAGE;
        $clubs = $query->paginate($perPage);

        if ($userId && $clubs->isNotEmpty()) {
            $this->attachMembershipStatus($clubs->items(), $userId);
        } else {
            foreach ($clubs->items() as $club) {
                $club->is_admin = false;
            }
        }

        return $clubs;
    }

    public function searchClubsForMap(array $filters, ?int $userId): Collection
    {
        $isSuperAdmin = $userId && User::isSuperAdmin($userId);
        $query = Club::select([
            'id', 'name', 'address', 'latitude', 'longitude', 'logo_url',
            'status', 'is_public', 'is_verified', 'is_banned', 'created_by', 'created_at',
        ])
            ->with(['profile:id,club_id,cover_image_url,description'])
            ->withCount('activeMembers')
            ->withCount('guestProfiles')
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->where(function ($q) use ($isSuperAdmin) {
                $q->where('is_public', true);
                if ($isSuperAdmin) {
                    $q->orWhere('is_public', false);
                }
            });

        if (!empty($filters['name'])) {
            $query->search(['name'], $filters['name']);
        }

        if (!empty($filters['address'])) {
            $query->search(['address'], $filters['address']);
        }

        $hasFilter = !empty($filters['name']) || !empty($filters['address']);

        if (
            !$hasFilter &&
            (!empty($filters['minLat']) ||
                !empty($filters['maxLat']) ||
                !empty($filters['minLng']) ||
                !empty($filters['maxLng']))
        ) {
            $query->inBounds(
                $filters['minLat'],
                $filters['maxLat'],
                $filters['minLng'],
                $filters['maxLng']
            );
        }

        if (!empty($filters['lat']) && !empty($filters['lng'])) {
            $query->orderByDistance($filters['lat'], $filters['lng']);
        }

        if (!empty($filters['lat']) && !empty($filters['lng']) && !empty($filters['radius'])) {
            $query->nearBy($filters['lat'], $filters['lng'], $filters['radius']);
        }

        $clubs = $query->get();

        if ($userId) {
            $this->attachMembershipStatus($clubs->all(), $userId);
        } else {
            foreach ($clubs as $club) {
                $club->is_admin = false;
            }
        }

        return $clubs;
    }

    public function attachUnreadNotificationCount(Collection|array $clubs, int $userId): Collection|array
    {
        if (empty($clubs)) {
            return $clubs;
        }

        $clubIds = collect($clubs)->pluck('id')->toArray();
        if (empty($clubIds)) {
            return $clubs;
        }

        // ===== 1. Per-user unread (recipient rõ ràng, chưa đọc) =====
        $unreadCounts = DB::table('club_notifications as cn')
            ->join('club_notification_recipients as cnr', 'cnr.club_notification_id', '=', 'cn.id')
            ->whereIn('cn.club_id', $clubIds)
            ->where('cnr.user_id', $userId)
            ->where('cnr.is_read', false)
            ->where('cn.status', 'sent')
            ->groupBy('cn.club_id')
            ->select('cn.club_id', DB::raw('COUNT(*) as unread_count'))
            ->pluck('unread_count', 'club_id');

        // ===== 2. Broadcast unread (không có recipient row) — cleaned up with bindings =====
        $defaultCutoff = now()->subYear()->toDateTimeString();
        $placeholders = implode(',', array_fill(0, count($clubIds), '?'));

        $broadcastUnreadRows = DB::select(
            "SELECT cn.club_id, COUNT(*) AS broadcast_unread_count
             FROM club_notifications cn
             LEFT JOIN (
                 SELECT club_id, MAX(joined_at) AS joined_at
                 FROM club_members
                 WHERE user_id = ? AND membership_status = ? AND status = ?
                 GROUP BY club_id
             ) cm ON cm.club_id = cn.club_id
             WHERE cn.club_id IN ({$placeholders})
               AND cn.status = 'sent'
               AND NOT EXISTS (
                   SELECT 1 FROM club_notification_recipients cnr2
                   WHERE cnr2.club_notification_id = cn.id
               )
               AND cn.sent_at >= COALESCE(cm.joined_at, ?)
             GROUP BY cn.club_id",
            array_merge(
                [$userId, ClubMembershipStatus::Joined->value, ClubMemberStatus::Active->value],
                $clubIds,
                [$defaultCutoff]
            )
        );
        $broadcastMap = collect($broadcastUnreadRows)->keyBy('club_id');

        foreach ($clubs as $club) {
            $club->unread_notification_count = (int) (
                ($unreadCounts[$club->id] ?? 0)
                + ($broadcastMap[$club->id]->broadcast_unread_count ?? 0)
            );
        }

        return $clubs;
    }

    public function attachMembershipStatus(Collection|array $clubs, int $userId): Collection|array
    {
        if (empty($clubs)) {
            return $clubs;
        }

        $clubIds = collect($clubs)->pluck('id')->toArray();
        if (empty($clubIds)) {
            return $clubs;
        }

        $memberships = ClubMember::whereIn('club_id', $clubIds)
            ->where('user_id', $userId)
            ->with('invitedBy')
            ->get()
            ->groupBy('club_id');

        foreach ($clubs as $club) {
            $members = $memberships->get($club->id, collect());
            $activeMember = $members->first(fn ($m) => $m->membership_status === ClubMembershipStatus::Joined && $m->status === ClubMemberStatus::Active
            );
            $club->is_member = $activeMember !== null;
            $club->is_admin = $activeMember && $activeMember->role === ClubMemberRole::Admin;
            $club->has_pending_request = $members->contains(fn ($m) => $m->membership_status === ClubMembershipStatus::Pending && $m->invited_by === null
            );
            $club->has_invitation = $members->contains(fn ($m) => $m->membership_status === ClubMembershipStatus::Pending && $m->invited_by !== null
            );

            // Pre-load inviter info for getInvitedByInfo()
            $pendingInvite = $members->first(fn ($m) => $m->membership_status === ClubMembershipStatus::Pending && $m->invited_by !== null
            );
            if ($pendingInvite && $pendingInvite->relationLoaded('invitedBy') && $pendingInvite->invitedBy) {
                $inviter = $pendingInvite->invitedBy;
                $club->_invited_by_user = [
                    'id' => $inviter->id,
                    'full_name' => $inviter->full_name,
                    'avatar_url' => $inviter->avatar_url,
                ];
            } else {
                $club->_invited_by_user = null;
            }
        }

        return $clubs;
    }

    public function leaveClub(Club $club, int $userId, ?int $transferToUserId = null): array
    {
        $member = $club->activeMembers()->where('user_id', $userId)->first();

        if (!$member) {
            throw new BusinessException('Bạn không phải thành viên active của CLB này');
        }

        if ($member->role === ClubMemberRole::Admin) {
            $adminCount = $this->memberService->countActiveAdmins($club);

            if ($adminCount === 1) {
                if (!$transferToUserId) {
                    throw new BusinessException('Bạn là admin duy nhất của CLB. Vui lòng nhượng lại quyền quản lý cho thành viên khác trước khi rời.');
                }

                $newAdmin = $club->activeMembers()
                    ->where('user_id', $transferToUserId)
                    ->where('id', '!=', $member->id)
                    ->with('user')
                    ->first();

                if (!$newAdmin) {
                    throw new BusinessException('Người được nhượng quyền phải là thành viên active của CLB và không phải chính bạn');
                }

                return DB::transaction(function () use ($member, $newAdmin, $userId, $club) {
                    $newAdmin->update([
                        'role' => ClubMemberRole::Admin,
                    ]);

                    $member->update([
                        'role' => ClubMemberRole::Member,
                        'membership_status' => ClubMembershipStatus::Left,
                        'status' => ClubMemberStatus::Inactive,
                        'left_at' => now(),
                    ]);

                    // Tự động bỏ theo dõi CLB khi rời CLB
                    Follow::where('user_id', $userId)
                        ->where('followable_id', $club->id)
                        ->where('followable_type', Club::class)
                        ->delete();

                    return [
                        'transferred_to' => [
                            'user_id' => $newAdmin->user_id,
                            'user_name' => $newAdmin->user->full_name ?? 'N/A',
                        ],
                    ];
                });
            }
        }

        $member->update([
            'role' => ClubMemberRole::Member,
            'membership_status' => ClubMembershipStatus::Left,
            'status' => ClubMemberStatus::Inactive,
            'left_at' => now(),
        ]);

        // Tự động bỏ theo dõi CLB khi rời CLB
        Follow::where('user_id', $userId)
            ->where('followable_id', $club->id)
            ->where('followable_type', Club::class)
            ->delete();

        return [];
    }

    public function verifyClub(Club $club, bool $isVerified): Club
    {
        $club->update(['is_verified' => $isVerified]);

        return $club->refresh();
    }

    public function updateFund(Club $club, string $qrCodeUrl, int $userId): array
    {
        if (!$club->canManageFinance($userId)) {
            throw new BusinessException('Chỉ admin/manager/secretary/treasurer mới có quyền cập nhật quỹ');
        }

        $mainWallet = $club->mainWallet;
        if (!$mainWallet) {
            throw new BusinessException('CLB chưa có ví chính');
        }

        $mainWallet->update(['qr_code_url' => $qrCodeUrl]);

        return [
            'club_id' => $club->id,
            'main_wallet_id' => $mainWallet->id,
            'qr_code_url' => $mainWallet->qr_code_url,
        ];
    }

    private function deleteImages(string ...$paths): void
    {
        foreach ($paths as $path) {
            if ($path) {
                $this->imageService->deleteOldImage($path);
            }
        }
    }

    /**
     * Aggregate MIN/MAX vndupr_score for active club members in a single query.
     * Avoids N+1 when ClubResource renders skill_level for multiple clubs.
     * Pre-sets $club->skill_level on each club so ClubResource reads it directly.
     */
    public function attachSkillLevel(Collection|array $clubs): Collection|array
    {
        if (empty($clubs)) {
            return $clubs;
        }

        $clubIds = collect($clubs)->pluck('id')->toArray();
        if (empty($clubIds)) {
            return $clubs;
        }

        // Single aggregate query: MIN/MAX vndupr_score per club
        $placeholders = implode(',', array_fill(0, count($clubIds), '?'));
        $rows = DB::select(
            "SELECT cm.club_id,
                    MIN(uss.score_value) as min_score,
                    MAX(uss.score_value) as max_score
             FROM club_members cm
             JOIN user_sport us ON us.user_id = cm.user_id
             JOIN user_sport_scores uss ON uss.user_sport_id = us.id
                 AND uss.score_type = 'vndupr_score'
             WHERE cm.club_id IN ({$placeholders})
                 AND cm.membership_status = 'joined'
                 AND cm.status = 'active'
                 AND uss.score_value IS NOT NULL
             GROUP BY cm.club_id",
            $clubIds
        );

        $skillMap = collect($rows)->keyBy('club_id');
        foreach ($clubs as $club) {
            $row = $skillMap->get($club->id);
            $club->skill_level = ($row && $row->min_score !== null)
                ? ['min' => round((float) $row->min_score, 1), 'max' => round((float) $row->max_score, 1)]
                : null;
        }

        return $clubs;
    }
}
