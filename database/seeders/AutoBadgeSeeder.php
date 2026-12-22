<?php

namespace Database\Seeders;

use App\Models\Badge;
use App\Models\BadgeType;
use Illuminate\Database\Seeder;

class AutoBadgeSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $types = [
            0 => [
                'code' => 'contribute',
                'name' => 'Đóng góp',
                'description' => null,
            ],
            1 => [
                'code' => 'discover',
                'name' => 'Khám phá',
                'description' => null,
            ],
            2 => [
                'code' => 'competitive_record',
                'name' => 'Thành tích thi đấu',
                'description' => null,
            ],
            3 => [
                'code' => 'player_journey',
                'name' => 'Hành trình người chơi',
                'description' => null,
            ],
            4 => [
                'code' => 'scarce',
                'name' => 'Hiếm',
                'description' => null,
            ],
            5 => [
                'code' => 'milestone',
                'name' => 'Cột mốc hồ sơ',
                'description' => '',
            ],
        ];

        foreach ($types as $typeData) {
            BadgeType::updateOrCreate(
                ['code' => $typeData['code']],
                [
                    'name' => $typeData['name'],
                    'description' => $typeData['description'],
                ]
            );
        }

        $badges = [
            0 => [
                'code' => 'VERIFIED',
                'name' => 'Đã Xác Minh',
                'type' => 'milestone',
                'description' => 'Huy hiệu này có khi tài khoản đã được xác minh',
            ],
            1 => [
                'code' => 'ANCHOR',
                'name' => 'Mỏ Neo',
                'type' => 'scarce',
                'description' => 'Huy hiệu có thể được cấp phát khi người chơi xác minh điểm trình bằng cách nộp bằng chứng SPCN/DUPR',
            ],
            2 => [
                'code' => 'CHAMPION',
                'name' => 'Quán Quân',
                'type' => 'scarce',
                'description' => 'Danh hiệu này đạt được khi người chơi vô địch giải',
            ],
            3 => [
                'code' => 'PICKI',
                'name' => 'Picki',
                'type' => 'scarce',
                'description' => 'Vật phẩm giới hạn. Cách duy nhất để có là... chờ vũ trụ gọi tên',
            ],
            4 => [
                'code' => 'TOUR_BRONZE',
                'name' => 'Bước Chân Khởi Đầu',
                'type' => 'player_journey',
                'description' => 'Huy hiệu được cấp phát khi tham gia tối thiểu 5 giải',
            ],
            5 => [
                'code' => 'FIRST_CHAMPION',
                'name' => 'Vô Địch Đầu Tiên',
                'type' => 'scarce',
                'description' => 'Nhận được huy hiệu này khi lần đầu vô địch giải',
            ],
            6 => [
                'code' => 'GIANT_SLAYER',
                'name' => 'Khắc Tinh Cao Thủ',
                'type' => 'scarce',
                'description' => 'Lần đầu người chơi thắng người có điểm trình cao hơn 0.5',
            ],
            7 => [
                'code' => 'SNIPER',
                'name' => 'Xạ Thủ Bách Phát',
                'type' => 'scarce',
                'description' => 'Người chơi nhận được huy hiệu này khi đạt 90% thắng trong tháng',
            ],
            8 => [
                'code' => 'GHOST',
                'name' => 'Bóng Ma Sân Đấu',
                'type' => 'scarce',
                'description' => 'Thắng 20 trận mà không để đối thủ quá 5 điểm',
            ],
            9 => [
                'code' => 'TOUR_SILVER',
                'name' => 'Tấm Chiếu Từng Trải',
                'type' => 'player_journey',
                'description' => 'Huy hiệu được cấp phát khi tham gia tối thiểu 10 giải',
            ],
            10 => [
                'code' => 'TOUR_GOLD',
                'name' => 'Dấu Ấn Rực Rỡ',
                'type' => 'player_journey',
                'description' => 'Huy hiệu được cấp phát khi tham gia tối thiểu 15 giải',
            ],
            11 => [
                'code' => 'TOUR_DIAMOND',
                'name' => 'Huyền Thoại Sân Đấu',
                'type' => 'player_journey',
                'description' => 'Huy hiệu được cấp phát khi tham gia tối thiểu 20 giải',
            ],
            12 => [
                'code' => 'MATCH_10',
                'name' => 'Tân Binh',
                'type' => 'player_journey',
                'description' => 'Huy hiệu này được cấp khi người chơi chơi được 10 trận',
            ],
            13 => [
                'code' => 'MATCH_100',
                'name' => 'Chiến Binh',
                'type' => 'player_journey',
                'description' => 'Huy hiệu này được cấp khi người chơi chơi được 100 trận',
            ],
            14 => [
                'code' => 'MATCH_300',
                'name' => 'Chuyên Gia',
                'type' => 'player_journey',
                'description' => 'Huy hiệu này được cấp khi người chơi chơi được 300 trận',
            ],
            15 => [
                'code' => 'MATCH_500',
                'name' => 'Cao Thủ',
                'type' => 'player_journey',
                'description' => 'Huy hiệu này được cấp khi người chơi chơi được 500 trận',
            ],
            16 => [
                'code' => 'MATCH_1000',
                'name' => 'Lão Làng',
                'type' => 'player_journey',
                'description' => 'Huy hiệu này được cấp khi người chơi chơi được 1000 trận',
            ],
            17 => [
                'code' => 'MATCH_3000',
                'name' => 'Huyền Thoại',
                'type' => 'player_journey',
                'description' => 'Huy hiệu này được cấp khi người chơi chơi được 3000 trận',
            ],
            18 => [
                'code' => 'STREAK_5',
                'name' => 'Nóng Máy',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi người chơi đạt chuỗi thắng 5',
            ],
            19 => [
                'code' => 'STREAK_10',
                'name' => 'Bùng Nổ',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi người chơi đạt chuỗi thắng 10',
            ],
            20 => [
                'code' => 'STREAK_15',
                'name' => 'Bất Bại',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi người chơi đạt chuỗi thắng 15',
            ],
            21 => [
                'code' => 'STREAK_25',
                'name' => 'Thăng Hạng',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi người chơi đạt chuỗi thắng 20',
            ],
            22 => [
                'code' => 'RATING_25',
                'name' => 'Tân Binh Nhập Cuộc',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi trình độ người chơi đạt mốc 2.5',
            ],
            23 => [
                'code' => 'RATING_30',
                'name' => 'Người Chơi Phong Trào',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi trình độ người chơi đạt mốc 3.0',
            ],
            24 => [
                'code' => 'RATING_35',
                'name' => 'Tay Vợt Trung Cấp',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi trình độ người chơi đạt mốc 3.5',
            ],
            25 => [
                'code' => 'RATING_40',
                'name' => 'Chuyên Gia Đột Phá',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi trình độ người chơi đạt mốc 4.0',
            ],
            26 => [
                'code' => 'RATING_45',
                'name' => 'Cao Thủ Thực Thụ',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi trình độ người chơi đạt mốc 4.5',
            ],
            27 => [
                'code' => 'RATING_50',
                'name' => 'Đẳng Cấp Chuyên Nghiệp',
                'type' => 'competitive_record',
                'description' => 'Danh hiệu này đạt được khi trình độ người chơi đạt mốc 5.0',
            ],
            28 => [
                'code' => 'TOP_100',
                'name' => '100 Tay Vợt Hàng Đầu',
                'type' => 'competitive_record',
                'description' => 'Người chơi đạt được huy hiệu này khi vào top 100 trong BXH',
            ],
            29 => [
                'code' => 'TOP_50',
                'name' => '50 Tay Vợt Hàng Đầu',
                'type' => 'competitive_record',
                'description' => 'Người chơi đạt được huy hiệu này khi vào top 50 trong BXH',
            ],
            30 => [
                'code' => 'TOP_10',
                'name' => '10 Tay Vợt Hàng Đầu',
                'type' => 'competitive_record',
                'description' => 'Người chơi đạt được huy hiệu này khi vào top 10 trong BXH',
            ],
            31 => [
                'code' => 'TOP_3',
                'name' => '3 Tay Vợt Hàng Đầu',
                'type' => 'competitive_record',
                'description' => 'Người chơi đạt được huy hiệu này khi vào top 3 trong BXH',
            ],
            32 => [
                'code' => 'TOP_1',
                'name' => 'Hạng Nhất BXH',
                'type' => 'competitive_record',
                'description' => 'Người chơi đạt được huy hiệu này khi vào top 1 trong BXH',
            ],
            33 => [
                'code' => 'EXPLORER_10',
                'name' => 'Dấu Chân Đầu Tiên',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi trên 10 sân khác nhau',
            ],
            34 => [
                'code' => 'EXPLORER_30',
                'name' => 'Kẻ Lữ Hành',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi trên 30 sân khác nhau',
            ],
            35 => [
                'code' => 'EXPLORER_100',
                'name' => 'Bậc Thầy Chinh Phục',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi trên 100 sân khác nhau',
            ],
            36 => [
                'code' => 'EXPLORER_300',
                'name' => 'Huyền Thoại Viễn Chinh',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi trên 300 sân khác nhau',
            ],
            37 => [
                'code' => 'VN_EXPLORER_3',
                'name' => 'Tấm Chiếu Mới',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi ít nhất ở 3 tỉnh thành khác nhau',
            ],
            38 => [
                'code' => 'VN_EXPLORER_10',
                'name' => 'Tung Hoành Ngang Dọc',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi ít nhất ở 10 tỉnh thành khác nhau',
            ],
            39 => [
                'code' => 'VN_EXPLORER_40',
                'name' => 'Phá Đảo Việt Nam',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi chơi ít nhất ở 40 tỉnh thành khác nhau',
            ],
            40 => [
                'code' => 'TOURING_PLAYER_3',
                'name' => 'Bước Chân Du Đấu',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi tham gia đấu ít nhất tại 3 CLB khác nhau',
            ],
            41 => [
                'code' => 'TOURING_PLAYER_10',
                'name' => 'Lãng Khách Vô Danh',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi tham gia đấu ít nhất tại 10 CLB khác nhau',
            ],
            42 => [
                'code' => 'TOURING_PLAYER_30',
                'name' => 'Bóng Ma Sân Khách',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi tham gia đấu ít nhất tại 30 CLB khác nhau',
            ],
            43 => [
                'code' => 'TOURING_PLAYER_100',
                'name' => 'Huyền Thoại Du Đấu',
                'type' => 'discover',
                'description' => 'Người dùng nhận được huy hiệu này khi tham gia đấu ít nhất tại 100 CLB khác nhau',
            ],
            44 => [
                'code' => 'HOST_20',
                'name' => 'Chủ Kèo Năng Động',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 20 kèo đấu',
            ],
            45 => [
                'code' => 'HOST_50',
                'name' => 'Chủ Kèo Nhiệt Huyết',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 50 kèo đấu',
            ],
            46 => [
                'code' => 'HOST_100',
                'name' => 'Chủ Kèo Uy Tín',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 100 kèo đấu',
            ],
            47 => [
                'code' => 'HOST_500',
                'name' => 'Chủ Kèo Huyền Thoại',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 500 kèo đấu',
            ],
            48 => [
                'code' => 'ORGANIZER_1',
                'name' => 'Nhà Tổ Chức Tân Binh',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 1 giải đấu',
            ],
            49 => [
                'code' => 'ORGANIZER_5',
                'name' => 'Nhà Tổ Chức Tiềm Năng',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 5 giải đấu',
            ],
            50 => [
                'code' => 'ORGANIZER_20',
                'name' => 'Nhà Tổ Chức Uy Tín',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 20 giải đấu',
            ],
            51 => [
                'code' => 'ORGANIZER_50',
                'name' => 'Đại Sứ Giải Đấu',
                'type' => 'contribute',
                'description' => 'Huy hiệu được cấp khi người chơi tạo thành công từ 50 giải đấu',
            ],
        ];

        foreach ($badges as $b) {
            Badge::updateOrCreate(
                ['code' => $b['code']],
                [
                    'name' => $b['name'],
                    'description' => $b['description'] ?? null,
                    'type' => $b['type'],
                    'is_active' => true,
                ]
            );
        }

        $this->command->info('Successfully seeded ' . count($badges) . ' badges and ' . count($types) . ' badge types.');
    }
}
