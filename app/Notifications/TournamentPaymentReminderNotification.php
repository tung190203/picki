<?php

namespace App\Notifications;

use App\Models\Tournament;

class TournamentPaymentReminderNotification extends ClubNotificationBase
{
    public function __construct(
        public Tournament $tournament,
        public ?float $amountDue = null
    ) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $message = "Bạn được nhắc nhở đóng phí tham gia giải đấu \"{$this->tournament->name}\".";
        if ($this->amountDue) {
            $message .= ' Số tiền: ' . number_format($this->amountDue, 0, ',', '.') . ' VNĐ.';
        }

        return self::payload('Nhắc nhở đóng phí giải đấu', $message, [
            'tournament_id' => $this->tournament->id,
            'amount_due' => $this->amountDue,
        ]);
    }

    public function toFcm(object $notifiable): array
    {
        $body = "Bạn được nhắc nhở đóng phí tham gia giải đấu \"{$this->tournament->name}\".";
        if ($this->amountDue) {
            $body .= ' Số tiền: ' . number_format($this->amountDue, 0, ',', '.') . ' VNĐ.';
        }

        return [
            'title' => 'Nhắc nhở đóng phí giải đấu',
            'body' => $body,
            'data' => [
                'type' => 'TOURNAMENT_PAYMENT_REMINDER',
                'tournament_id' => (string) $this->tournament->id,
                'amount_due' => $this->amountDue ? (string) $this->amountDue : null,
                'action' => 'open_tournament_payment',
            ],
        ];
    }
}
