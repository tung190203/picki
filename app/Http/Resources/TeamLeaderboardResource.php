<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeamLeaderboardResource extends JsonResource
{
    private int $rank;
    private int $totalMatches;
    private float $winRate;
    private string|int|null $lastRound;
    private string|null $rankLabel;

    public function __construct(array $data, int $rank, int $totalMatches, float $winRate, string|int|null $lastRound = null, ?string $rankLabel = null)
    {
        parent::__construct($data);
        $this->rank = $rank;
        $this->totalMatches = $totalMatches;
        $this->winRate = $winRate;
        $this->lastRound = $lastRound;
        $this->rankLabel = $rankLabel;
    }

    private function formatLastRound(string|int|null $round): string|null
    {
        if ($round === null) {
            return null;
        }

        if (is_string($round)) {
            return $round;
        }

        return match (true) {
            $round === 1  => 'Vòng bảng',
            $round === 2  => 'Tứ kết',
            $round === 3  => 'Bán kết',
            $round >= 4   => 'Chung kết',
            default       => null,
        };
    }

    public function toArray(Request $request): array
    {
        $team = $this->resource;

        return [
            'id'               => $team['id'],
            'name'             => $team['name'],
            'avatar_url'       => $team['avatar'],
            'total_vndupr'     => $team['total_vndupr'],
            'members'          => $team['members'],
            'tournament_types' => $team['tournament_types'] ?? [],
            'is_my_team'       => $team['is_my_team'] ?? false,
            'rank'             => $this->rank,
            'rank_label'       => $this->rankLabel,
            'total_matches'    => $this->totalMatches,
            'win_rate'         => round($this->winRate, 2),
            'last_round'       => $this->formatLastRound($this->lastRound),
        ];
    }

    public function __get($key)
    {
        if (in_array($key, ['rank', 'totalMatches', 'winRate', 'lastRound', 'rankLabel'])) {
            return $this->$key;
        }
        return $this->resource[$key] ?? null;
    }
}
