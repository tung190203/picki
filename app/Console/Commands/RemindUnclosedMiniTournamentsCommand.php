<?php

namespace App\Console\Commands;

use App\Models\MiniTournament;
use App\Models\MiniTournamentStaff;
use App\Notifications\MiniTournamentV2EventNotification;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cron chạy mỗi 15 phút: tìm kèo đang chơi (lifecycle_status = playing)
 * đã quá giờ kết thúc >= 2 tiếng và chưa gửi nhắc chốt buổi -> gửi 1 thông báo nhắc chủ kèo.
 * KHÔNG BAO GIỜ tự chốt buổi.
 */
class RemindUnclosedMiniTournamentsCommand extends Command
{
    protected $signature = 'mini-tournaments:remind-unclosed';

    protected $description = 'Gửi thông báo nhắc chủ kèo chốt buổi sau 2 tiếng quá giờ kết thúc (chỉ nhắc 1 lần, không tự chốt)';

    public function handle(): int
    {
        $threshold = now()->subHours(2);

        $tournaments = MiniTournament::with(['creator', 'miniTournamentStaffs.user'])
            ->where('lifecycle_status', MiniTournament::LIFECYCLE_PLAYING)
            ->whereNotNull('end_time')
            ->where('end_time', '<=', $threshold)
            ->whereNull('close_reminder_sent_at')
            ->get();

        $remindedCount = 0;

        foreach ($tournaments as $tournament) {
            $recipients = collect();
            if ($tournament->creator) {
                $recipients->push($tournament->creator);
            }
            foreach ($tournament->miniTournamentStaffs as $staff) {
                if ((int) $staff->role === MiniTournamentStaff::ROLE_ADMIN && $staff->user) {
                    $recipients->push($staff->user);
                }
            }

            $notifiedIds = [];
            foreach ($recipients as $user) {
                if (isset($notifiedIds[$user->id])) {
                    continue;
                }
                $notifiedIds[$user->id] = true;
                try {
                    $user->notify(new MiniTournamentV2EventNotification(
                        'mini_tournament_close_reminder',
                        'Nhắc chốt buổi chơi',
                        "Kèo {$tournament->name} đã quá giờ kết thúc 2 tiếng. Bạn nhớ vào chốt buổi để gửi BXH nhé!",
                        ['mini_tournament_id' => $tournament->id]
                    ));
                } catch (Throwable $e) {
                    // Continue notifying others even if one channel fails
                }
            }

            // Đánh dấu đã nhắc 1 lần — tuyệt đối không đổi lifecycle_status
            $tournament->update(['close_reminder_sent_at' => now()]);
            $remindedCount++;
        }

        $this->info("Đã gửi nhắc chốt buổi cho {$remindedCount} kèo đấu.");

        return self::SUCCESS;
    }
}
