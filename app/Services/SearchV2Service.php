<?php

namespace App\Services;

use App\Http\Resources\Map\MapClubResource;
use App\Http\Resources\Map\MapCourtResource;
use App\Http\Resources\Map\MapMiniTournamentResource;
use App\Http\Resources\Map\MapTournamentResource;
use App\Http\Resources\Map\MapUserResource;
use App\Models\Club\Club;
use App\Models\MiniTournament;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use App\Http\Resources\Search\SearchClubResource;
use App\Http\Resources\Search\SearchCourtResource;
use App\Http\Resources\Search\SearchMatchResource;
use App\Http\Resources\Search\SearchPlayerResource;
use App\Http\Resources\Search\SearchTournamentResource;
use InvalidArgumentException;

class SearchV2Service
{
    public function resolveResourceClass(string $tab): string
    {
        return match ($tab) {
            SearchFilterConfig::TAB_MATCH      => MapMiniTournamentResource::class,
            SearchFilterConfig::TAB_TOURNAMENT => MapTournamentResource::class,
            SearchFilterConfig::TAB_CLUB       => MapClubResource::class,
            SearchFilterConfig::TAB_USER       => MapUserResource::class,
            SearchFilterConfig::TAB_COURT      => MapCourtResource::class,
            default => throw new InvalidArgumentException("Unknown tab: {$tab}"),
        };
    }

    public function resolveListResourceClass(string $tab): string
    {
        return match ($tab) {
            SearchFilterConfig::TAB_MATCH      => SearchMatchResource::class,
            SearchFilterConfig::TAB_TOURNAMENT => SearchTournamentResource::class,
            SearchFilterConfig::TAB_CLUB       => SearchClubResource::class,
            SearchFilterConfig::TAB_USER       => SearchPlayerResource::class,
            SearchFilterConfig::TAB_COURT     => SearchCourtResource::class,
            default => throw new InvalidArgumentException("Unknown tab: {$tab}"),
        };
    }

    public function resolveModel(string $tab): string
    {
        return match ($tab) {
            SearchFilterConfig::TAB_MATCH      => MiniTournament::class,
            SearchFilterConfig::TAB_TOURNAMENT => Tournament::class,
            SearchFilterConfig::TAB_CLUB       => Club::class,
            SearchFilterConfig::TAB_USER       => User::class,
            default => throw new InvalidArgumentException("Unknown tab: {$tab}"),
        };
    }

    public function resolveGeoMethod(string $tab): ?string
    {
        return match ($tab) {
            SearchFilterConfig::TAB_USER,
            SearchFilterConfig::TAB_CLUB => 'nearBy',
            SearchFilterConfig::TAB_MATCH,
            SearchFilterConfig::TAB_TOURNAMENT => 'nearBy',
            default => null,
        };
    }

    public function computeBounds(Collection $items, string $tab): ?array
    {
        if ($items->isEmpty()) {
            return null;
        }

        $lats = [];
        $lngs = [];

        foreach ($items as $item) {
            if ($tab === SearchFilterConfig::TAB_COURT) {
                $lat = $item->latitude ?? null;
                $lng = $item->longitude ?? null;
            } else {
                $lat = $item->latitude ?? $item->competitionLocation?->latitude ?? null;
                $lng = $item->longitude ?? $item->competitionLocation?->longitude ?? null;
            }
            if ($lat !== null && $lng !== null) {
                $lats[] = $lat;
                $lngs[] = $lng;
            }
        }

        if (empty($lats)) {
            return null;
        }

        return [
            'minLat' => min($lats),
            'maxLat' => max($lats),
            'minLng' => min($lngs),
            'maxLng' => max($lngs),
        ];
    }
}
