<?php

namespace App\Notifications;

use App\Models\Club\Club;
use App\Models\Club\ClubNotification;

class ClubNotificationSentNotification extends ClubNotificationBase
{
    public function __construct(
        public Club $club,
        public ClubNotification $clubNotification
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * Suy ra type, entity_type, entity_id, id cụ thể và target_tab từ metadata của ClubNotification.
     *
     * @return array{type: string, entity_type: ?string, entity_id: ?int, target_tab: ?string, specific_id: array<string, int>}
     */
    private function resolveEntityRouting(): array
    {
        $metadata = is_array($this->clubNotification->metadata) ? $this->clubNotification->metadata : [];
        $entityType = $metadata['entity_type'] ?? null;
        $entityId = isset($metadata['entity_id']) && is_numeric($metadata['entity_id'])
            ? (int) $metadata['entity_id']
            : null;

        return match ($entityType) {
            'tournament' => [
                'type' => 'CLUB_TOURNAMENT_CREATED',
                'entity_type' => 'tournament',
                'entity_id' => $entityId,
                'target_tab' => null,
                'specific_id' => $entityId ? ['tournament_id' => $entityId] : [],
            ],
            'mini_tournament' => [
                'type' => 'CLUB_MINI_TOURNAMENT_CREATED',
                'entity_type' => 'mini_tournament',
                'entity_id' => $entityId,
                'target_tab' => null,
                'specific_id' => $entityId ? ['mini_tournament_id' => $entityId] : [],
            ],
            'activity' => [
                'type' => 'CLUB_ACTIVITY_CREATED',
                'entity_type' => 'activity',
                'entity_id' => $entityId,
                'target_tab' => null,
                'specific_id' => $entityId ? ['activity_id' => $entityId] : [],
            ],
            default => [
                'type' => 'CLUB_NOTIFICATION',
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'target_tab' => 'notifications',
                'specific_id' => [],
            ],
        };
    }

    public function toDatabase(object $notifiable): array
    {
        $title = $this->clubNotification->title ?: 'Thông báo từ CLB';
        $message = (string) ($this->clubNotification->content ?: $this->club->name);
        $routing = $this->resolveEntityRouting();

        return self::payload($title, $message, array_merge([
            'type' => $routing['type'],
            'club_id' => $this->club->id,
            'club_notification_id' => $this->clubNotification->id,
            'entity_type' => $routing['entity_type'],
            'entity_id' => $routing['entity_id'],
            'target_tab' => $routing['target_tab'],
            'attachment_url' => $this->clubNotification->attachment_url,
            'priority' => $this->clubNotification->priority?->value,
            'metadata' => $this->clubNotification->metadata,
            'created_by' => $this->clubNotification->created_by,
        ], $routing['specific_id']));
    }

    public function toFcm(object $notifiable): array
    {
        $title = $this->clubNotification->title ?: 'Thông báo từ CLB';
        $body = (string) ($this->clubNotification->content ?: $this->club->name);
        $routing = $this->resolveEntityRouting();

        $data = [
            'type' => $routing['type'],
            'club_id' => (string) $this->club->id,
            'club_notification_id' => (string) $this->clubNotification->id,
        ];

        if ($routing['entity_type'] !== null) {
            $data['entity_type'] = (string) $routing['entity_type'];
        }
        if ($routing['entity_id'] !== null) {
            $data['entity_id'] = (string) $routing['entity_id'];
        }
        if ($routing['target_tab'] !== null) {
            $data['target_tab'] = $routing['target_tab'];
        }
        foreach ($routing['specific_id'] as $key => $val) {
            $data[$key] = (string) $val;
        }

        return [
            'title' => $title,
            'body' => $body,
            'data' => $data,
        ];
    }
}
