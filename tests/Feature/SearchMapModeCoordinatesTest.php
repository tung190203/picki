<?php

namespace Tests\Feature;

use App\Models\CompetitionLocation;
use App\Models\MiniTournament;
use App\Models\Sport;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchMapModeCoordinatesTest extends TestCase
{
    use RefreshDatabase;

    private function ensureSport(): Sport
    {
        return Sport::firstOrCreate(
            ['slug' => 'pickleball'],
            ['name' => 'Pickleball']
        );
    }

    public function test_search_mini_tournament_map_mode_excludes_missing_lat_lng_from_list_and_total(): void
    {
        $sport = $this->ensureSport();
        $user = User::factory()->create();

        $courtWithCoords = CompetitionLocation::create([
            'name' => 'Sân Có Tọa Độ',
            'latitude' => 21.0285,
            'longitude' => 105.8542,
        ]);
        $courtNoLat = CompetitionLocation::create([
            'name' => 'Sân Thiếu Lat',
            'latitude' => null,
            'longitude' => 105.8542,
        ]);
        $courtNoLng = CompetitionLocation::create([
            'name' => 'Sân Thiếu Lng',
            'latitude' => 21.0285,
            'longitude' => null,
        ]);
        $courtNoBoth = CompetitionLocation::create([
            'name' => 'Sân Không Tọa Độ',
            'latitude' => null,
            'longitude' => null,
        ]);

        $base = [
            'sport_id' => $sport->id,
            'status' => MiniTournament::STATUS_OPEN,
            'is_private' => false,
            'start_time' => now()->addDay(),
            'end_time' => now()->addDay()->addHours(2),
            'max_players' => 8,
            'created_by' => $user->id,
        ];

        $valid = MiniTournament::create(array_merge($base, [
            'name' => 'Kèo Có Tọa Độ',
            'competition_location_id' => $courtWithCoords->id,
        ]));
        MiniTournament::create(array_merge($base, [
            'name' => 'Kèo Thiếu Lat',
            'competition_location_id' => $courtNoLat->id,
        ]));
        MiniTournament::create(array_merge($base, [
            'name' => 'Kèo Thiếu Lng',
            'competition_location_id' => $courtNoLng->id,
        ]));
        MiniTournament::create(array_merge($base, [
            'name' => 'Kèo Không Tọa Độ',
            'competition_location_id' => $courtNoBoth->id,
        ]));
        MiniTournament::create(array_merge($base, [
            'name' => 'Kèo Không Có Sân',
            'competition_location_id' => null,
        ]));

        // map_mode = true → chỉ trả về kèo có sân đấu đủ lat & lng, và total = 1
        $mapRes = $this->actingAs($user, 'api')
            ->getJson('/api/search?tab=mini-tournament&map_mode=true');

        $mapRes->assertStatus(200);
        $data = $mapRes->json('data.data');
        $meta = $mapRes->json('data.meta');

        $this->assertCount(1, $data);
        $this->assertSame($valid->id, $data[0]['id']);
        $this->assertSame(1, $meta['total']);
        $this->assertTrue($meta['map_mode']);

        // map_mode = false → list bình thường vẫn trả về đủ 5 kèo
        $listRes = $this->actingAs($user, 'api')
            ->getJson('/api/search?tab=mini-tournament&map_mode=false');

        $listRes->assertStatus(200);
        $this->assertSame(5, $listRes->json('data.meta.total'));
    }

    public function test_search_tournament_map_mode_excludes_missing_lat_lng_from_list_and_total(): void
    {
        $sport = $this->ensureSport();
        $user = User::factory()->create();

        $courtWithCoords = CompetitionLocation::create([
            'name' => 'Sân Giải Có Tọa Độ',
            'latitude' => 10.7769,
            'longitude' => 106.7009,
        ]);
        $courtNoLat = CompetitionLocation::create([
            'name' => 'Sân Giải Thiếu Lat',
            'latitude' => null,
            'longitude' => 106.7009,
        ]);
        $courtNoLng = CompetitionLocation::create([
            'name' => 'Sân Giải Thiếu Lng',
            'latitude' => 10.7769,
            'longitude' => null,
        ]);

        $base = [
            'sport_id' => $sport->id,
            'status' => Tournament::OPEN,
            'is_private' => false,
            'start_date' => now()->addDays(2),
            'end_date' => now()->addDays(3),
            'duration' => 1440,
            'participant' => 'team',
            'created_by' => $user->id,
        ];

        $valid = Tournament::create(array_merge($base, [
            'name' => 'Giải Có Tọa Độ',
            'competition_location_id' => $courtWithCoords->id,
        ]));
        Tournament::create(array_merge($base, [
            'name' => 'Giải Thiếu Lat',
            'competition_location_id' => $courtNoLat->id,
        ]));
        Tournament::create(array_merge($base, [
            'name' => 'Giải Thiếu Lng',
            'competition_location_id' => $courtNoLng->id,
        ]));
        Tournament::create(array_merge($base, [
            'name' => 'Giải Không Có Sân',
            'competition_location_id' => null,
        ]));

        // map_mode = true → chỉ trả về giải có sân đấu đủ lat & lng, và total = 1
        $mapRes = $this->actingAs($user, 'api')
            ->getJson('/api/search?tab=tournament&map_mode=true');

        $mapRes->assertStatus(200);
        $data = $mapRes->json('data.data');
        $meta = $mapRes->json('data.meta');

        $this->assertCount(1, $data);
        $this->assertSame($valid->id, $data[0]['id']);
        $this->assertSame(1, $meta['total']);
        $this->assertTrue($meta['map_mode']);

        // map_mode = false → list bình thường vẫn trả về đủ 4 giải
        $listRes = $this->actingAs($user, 'api')
            ->getJson('/api/search?tab=tournament&map_mode=false');

        $listRes->assertStatus(200);
        $this->assertSame(4, $listRes->json('data.meta.total'));
    }
}
