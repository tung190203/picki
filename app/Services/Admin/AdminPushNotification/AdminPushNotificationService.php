<?php

namespace App\Services\Admin\AdminPushNotification;

use App\Enums\AdminPushNotification\CampaignStatus;
use App\Enums\AdminPushNotification\RecipientType;
use App\Enums\AdminPushNotification\SendType;
use App\Jobs\SendAdminPushNotificationCampaignJob;
use App\Models\AdminPushNotificationCampaign;
use App\Models\DeviceToken;
use App\Models\User;
use App\Notifications\AdminPushTestNotification;
use App\Services\Admin\AdminPushNotification\PushNotificationRecipientResolver;
use App\Services\Admin\AuditLogService;
use App\Services\ImageOptimizationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Exceptions\BusinessException;
use Carbon\Carbon;

class AdminPushNotificationService
{
    public function __construct(
        protected AuditLogService $auditLogService,
        protected ImageOptimizationService $imageService
    ) {}

    /**
     * Estimate số lượng recipient đủ điều kiện cho một cấu hình.
     */
    public function estimateRecipients(string $recipientType, array $config): int
    {
        $campaign = $this->buildDraftCampaignForEstimate($recipientType, $config);
        return $this->countEligibleRecipients($campaign);
    }

    /**
     * Preview data để hiển thị confirm modal.
     */
    public function preview(string $recipientType, array $config, string $sendType, ?string $scheduledAt): array
    {
        $campaign = $this->buildDraftCampaignForEstimate($recipientType, $config);
        $resolverData = CampaignRecipientResolverFactory::makeWithConfig($campaign);
        /** @var PushNotificationRecipientResolver $resolver */
        $resolver = $resolverData['resolver'];

        return [
            'recipient_label' => $resolver->label($resolverData['config']),
            'estimated_recipient_count' => $this->countEligibleRecipients($campaign),
            'warnings' => $resolver->warnings($resolverData['config']),
            'send_type' => $sendType,
            'scheduled_at' => $scheduledAt,
        ];
    }

    /**
     * Tạo campaign + upload ảnh (nếu có) + dispatch job (nếu IMMEDIATE).
     */
    public function createCampaign(array $data, ?UploadedFile $image, User $admin): AdminPushNotificationCampaign
    {
        $imageUrl = null;
        if ($image) {
            $imageUrl = $this->uploadImage($image);
        }

        $sendType = SendType::from($data['send_type']);
        $initialStatus = $sendType === SendType::IMMEDIATE
            ? CampaignStatus::PROCESSING
            : CampaignStatus::SCHEDULED;

        $campaign = DB::transaction(function () use ($data, $imageUrl, $admin, $sendType, $initialStatus) {
            $campaign = AdminPushNotificationCampaign::create([
                'created_by' => $admin->id,
                'title' => $data['title'],
                'content' => $data['content'],
                'image_url' => $imageUrl,
                'action_type' => $data['action_type'],
                'action_id' => $data['action_id'] ?? null,
                'recipient_type' => $data['recipient_type'],
                'recipient_config' => $data['recipient_config'] ?? [],
                'estimated_recipient_count' => 0,
                'send_type' => $sendType->value,
                'scheduled_at' => isset($data['scheduled_at']) ? Carbon::parse($data['scheduled_at']) : null,
                'status' => $initialStatus->value,
            ]);

            $estimated = $this->countEligibleRecipients($campaign);
            $campaign->update(['estimated_recipient_count' => $estimated]);

            $this->auditLogService->log(
                $admin,
                'create_admin_push_notification',
                AdminPushNotificationCampaign::class,
                $campaign->id,
                null,
                [
                    'title' => $campaign->title,
                    'recipient_type' => $campaign->recipient_type->value,
                    'send_type' => $campaign->send_type->value,
                    'estimated_recipient_count' => $estimated,
                    'scheduled_at' => $campaign->scheduled_at?->toIsoString(),
                ],
                "Created push notification campaign: {$campaign->title}"
            );

            return $campaign;
        });

        if ($sendType === SendType::IMMEDIATE) {
            SendAdminPushNotificationCampaignJob::dispatch($campaign->id);
        }

        return $campaign;
    }

    /**
     * Gửi test notification cho admin hiện tại (qua Notification flow → listener → SendPushJob → FirebaseService::sendToUser).
     */
    public function sendTest(User $admin, string $title, string $content, ?UploadedFile $image = null, ?string $imageUrl = null, ?string $actionType = null, ?int $actionId = null): array
    {
        if ($image) {
            $imageUrl = $this->uploadImage($image);
        }

        // Check admin có ít nhất 1 thiết bị enabled để nhận push thử.
        $devicesCount = DeviceToken::where('user_id', $admin->id)
            ->where('is_enabled', true)
            ->count();

        if ($devicesCount === 0) {
            throw new BusinessException(
                'Tài khoản admin chưa đăng ký thiết bị để nhận thông báo thử.',
                422
            );
        }

        // Đẩy qua Notification flow để FCM được gửi duy nhất qua SendPushNotificationListener → SendPushJob.
        $admin->notify(new AdminPushTestNotification($title, $content, $imageUrl, $actionType, $actionId));

        $this->auditLogService->log(
            $admin,
            'send_admin_push_test',
            User::class,
            $admin->id,
            null,
            [
                'title' => $title,
                'content' => $content,
                'devices_count' => $devicesCount,
            ],
            "Sent test push notification"
        );

        return [
            'devices_count' => $devicesCount,
            'notified' => true,
        ];
    }

    /**
     * Upload image lên Storage::disk('public') sau khi resize/optimize về JPEG ≤ 1024px,
     * đảm bảo dung lượng ≤ 500KB để tương thích FCM iOS/Android.
     */
    public function uploadImage(UploadedFile $image): string
    {
        $relativePath = $this->imageService->processAndSaveImage(
            file: $image,
            folder: 'admin-push-notifications',
            prefix: '',
            maxWidth: 1024,
            quality: 75
        );

        return asset('storage/' . $relativePath);
    }

    /**
     * Đếm số user đủ điều kiện cho một campaign.
     */
    public function countEligibleRecipients(AdminPushNotificationCampaign $campaign): int
    {
        $resolverData = CampaignRecipientResolverFactory::makeWithConfig($campaign);
        /** @var PushNotificationRecipientResolver $resolver */
        $resolver = $resolverData['resolver'];

        return $resolver->buildQuery($resolverData['config'])->count();
    }

    /**
     * Tạo campaign instance tạm (chưa save) để dùng cho estimate/preview.
     */
    protected function buildDraftCampaignForEstimate(string $recipientType, array $config): AdminPushNotificationCampaign
    {
        $campaign = new AdminPushNotificationCampaign();
        $campaign->recipient_type = RecipientType::from($recipientType);
        $campaign->recipient_config = $config;
        return $campaign;
    }
}