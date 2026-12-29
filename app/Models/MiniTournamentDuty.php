<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Giao việc trong 1 kèo đấu (chỉ áp dụng cho kèo hiện tại, không clone chuỗi).
 * 1 người có thể giữ tối đa cả 3 việc cùng lúc:
 * - treasurer   (Giữ tiền): quyền tài chính kèo (vẫn phải đóng tiền kèo bình thường).
 * - coordinator (Điều phối): quản lý người chơi, ảnh bìa, thể thức, tạo trận, xác nhận trận.
 * - referee     (Trọng tài): chỉ được chấm điểm tạm (draft), KHÔNG được xác nhận trận.
 */
class MiniTournamentDuty extends Model
{
    public const DUTY_TREASURER = 'treasurer';

    public const DUTY_COORDINATOR = 'coordinator';

    public const DUTY_REFEREE = 'referee';

    public const ALL_DUTIES = [
        self::DUTY_TREASURER,
        self::DUTY_COORDINATOR,
        self::DUTY_REFEREE,
    ];

    protected $fillable = [
        'mini_tournament_id',
        'user_id',
        'duty',
    ];

    public function miniTournament(): BelongsTo
    {
        return $this->belongsTo(MiniTournament::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
