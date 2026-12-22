<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const VIETNAMESE_NAMES = [
        'FIRST_CHAMPION' => 'Vô Địch Đầu Tiên',
        'GIANT_SLAYER' => 'Khắc Tinh Cao Thủ',
        'SNIPER' => 'Xạ Thủ Bách Phát',
        'GHOST' => 'Bóng Ma Sân Đấu',
        'TOP_100' => '100 Tay Vợt Hàng Đầu',
        'TOP_50' => '50 Tay Vợt Hàng Đầu',
        'TOP_10' => '10 Tay Vợt Hàng Đầu',
        'TOP_3' => '3 Tay Vợt Hàng Đầu',
        'TOP_1' => 'Hạng Nhất BXH',
    ];

    private const ORIGINAL_NAMES = [
        'FIRST_CHAMPION' => 'First Champion',
        'GIANT_SLAYER' => 'Giant Slayer',
        'SNIPER' => 'Sniper',
        'GHOST' => 'Ghost',
        'TOP_100' => 'Top 100',
        'TOP_50' => 'Top 50',
        'TOP_10' => 'Top 10',
        'TOP_3' => 'TOP 3',
        'TOP_1' => 'Top 1',
    ];

    public function up(): void
    {
        foreach (self::VIETNAMESE_NAMES as $code => $name) {
            DB::table('badges')->where('code', $code)->update(['name' => $name]);
        }
    }

    public function down(): void
    {
        foreach (self::ORIGINAL_NAMES as $code => $name) {
            DB::table('badges')->where('code', $code)->update(['name' => $name]);
        }
    }
};
