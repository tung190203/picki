<?php

namespace Tests\Unit;

use App\Models\DispatchSession;
use App\Services\Dispatch\DispatchScoreValidator;
use App\Services\Dispatch\DispatchSimulatorService;
use Carbon\Carbon;
use PHPUnit\Framework\TestCase;

class DispatchSimulatorAndScoreTest extends TestCase
{
    /**
     * SPEC Mục 10: thử đủ các ca 10-8, 11-10, 11-9, 13-11, 14-11, 11-11.
     */
    public function test_score_validator_all_spec_cases(): void
    {
        $v = new DispatchScoreValidator;

        $this->assertFalse($v->validate(10, 8, 11, 2)['valid']);
        $this->assertSame('Chưa đủ 11 điểm', $v->validate(10, 8, 11, 2)['error']);

        $this->assertFalse($v->validate(11, 10, 11, 2)['valid']);
        $this->assertSame('Chưa cách 2 điểm', $v->validate(11, 10, 11, 2)['error']);

        $ok1 = $v->validate(11, 9, 11, 2, 'Tuấn / Long', 'Đức / Minh');
        $this->assertTrue($ok1['valid']);
        $this->assertSame('Tuấn / Long thắng Đức / Minh 11-9', $ok1['confirmation_text']);

        $ok2 = $v->validate(13, 11, 11, 2);
        $this->assertTrue($ok2['valid']);

        $this->assertFalse($v->validate(14, 11, 11, 2)['valid']);
        $this->assertSame('Quá 11 thì thắng đúng cách 2', $v->validate(14, 11, 11, 2)['error']);

        $this->assertFalse($v->validate(11, 11, 11, 2)['valid']);
        $this->assertSame('Hai đội không thể bằng điểm', $v->validate(11, 11, 11, 2)['error']);

        // Thể lệ 15 điểm
        $this->assertFalse($v->validate(14, 10, 15, 2)['valid']);
        $this->assertTrue($v->validate(15, 13, 15, 2)['valid']);
    }

    /**
     * SPEC Mục 3 & 10: Giải thử 3 hạng mục x 4 bảng x 4 đội, 15'/trận, 4 sân -> Gối đầu được gắn nhãn Gợi ý.
     */
    public function test_simulator_three_categories_recommends_overlap(): void
    {
        $sim = new DispatchSimulatorService;
        $matches = [];
        $id = 1;
        // Thứ tự bảng 4 đội: 1-2, 3-4, 1-3, 2-4, 1-4, 2-3 (mỗi đội nghỉ đúng 1 trận)
        $pairs = [[1, 2], [3, 4], [1, 3], [2, 4], [1, 4], [2, 3]];

        for ($cat = 0; $cat < 3; $cat++) {
            for ($g = 0; $g < 4; $g++) {
                foreach ($pairs as $ord => [$a, $b]) {
                    $matches[] = [
                        'id' => $id++,
                        'category_index' => $cat,
                        'category_name' => ['Đôi nam', 'Đôi nữ', 'Đôi nam nữ'][$cat],
                        'category_is_mix' => $cat === 2,
                        'stage_rank' => 0,
                        'group_index' => $g,
                        'order_in_group' => $ord + 1,
                        'team_a_key' => "c{$cat}_g{$g}_t{$a}",
                        'team_b_key' => "c{$cat}_g{$g}_t{$b}",
                    ];
                }
            }
            // Vòng loại trực tiếp: 4 TK, 2 BK, 1 CK
            foreach ([1 => 4, 2 => 2, 3 => 1] as $stg => $cnt) {
                for ($i = 1; $i <= $cnt; $i++) {
                    $matches[] = [
                        'id' => $id++,
                        'category_index' => $cat,
                        'category_name' => ['Đôi nam', 'Đôi nữ', 'Đôi nam nữ'][$cat],
                        'category_is_mix' => $cat === 2,
                        'stage_rank' => $stg,
                        'group_index' => 0,
                        'order_in_group' => $i,
                        'team_a_key' => null,
                        'team_b_key' => null,
                    ];
                }
            }
        }

        $res = $sim->simulateAll($matches, 4, 15, Carbon::parse('2026-12-15 08:00:00'), 3);

        $this->assertCount(4, $res['scenarios']);
        $this->assertSame(DispatchSession::SCENARIO_OVERLAP, $res['recommended_scenario']);

        $overlap = collect($res['scenarios'])->firstWhere('scenario', DispatchSession::SCENARIO_OVERLAP);
        $alternate = collect($res['scenarios'])->firstWhere('scenario', DispatchSession::SCENARIO_ALTERNATE);

        $this->assertTrue($overlap['recommended']);
        $this->assertLessThanOrEqual(20, $overlap['avg_wait_minutes']);
        $this->assertGreaterThan($overlap['avg_wait_minutes'], $alternate['avg_wait_minutes']);
    }

    /**
     * SPEC Mục 3 & 10: Giải 1 hạng mục chỉ hiện "Bảng theo sân"; số sân < số hạng mục ẩn "Sân riêng cố định".
     */
    public function test_single_category_and_dedicated_hidden_when_few_courts(): void
    {
        $sim = new DispatchSimulatorService;
        $sample = [[
            'id' => 1, 'category_index' => 0, 'category_name' => 'Đôi nam',
            'category_is_mix' => false, 'stage_rank' => 0, 'group_index' => 0,
            'order_in_group' => 1, 'team_a_key' => 't1', 'team_b_key' => 't2',
        ]];

        $single = $sim->simulateAll($sample, 4, 15, Carbon::parse('2026-12-15 08:00:00'), 1);
        $this->assertCount(1, $single['scenarios']);
        $this->assertSame(DispatchSession::SCENARIO_GROUP_PER_COURT, $single['scenarios'][0]['scenario']);

        // 3 hạng mục nhưng chỉ có 2 sân -> ẩn dedicated (còn 3 kịch bản)
        $fewCourts = $sim->simulateAll($sample, 2, 15, Carbon::parse('2026-12-15 08:00:00'), 3);
        $this->assertCount(3, $fewCourts['scenarios']);
        $this->assertNull(collect($fewCourts['scenarios'])->firstWhere('scenario', DispatchSession::SCENARIO_DEDICATED));
    }
}
