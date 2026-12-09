<?php

namespace App\Services;

use App\Services\Geocoding\GeocodingManager;

/**
 * @deprecated Use GeocodingManager directly or inject GeocodingProvider.
 *            This facade is kept for backward compatibility with existing
 *            controller callers (searchLocation, detailGooglePlace).
 */
class GeocodingService
{
    public function search(string $query): array
    {
        return app(GeocodingManager::class)->search($query);
    }

    /**
     * @deprecated Use placeDetail() instead. Kept for backward compat.
     */
    public function getGooglePlaceDetail(string $placeId): ?array
    {
        return app(GeocodingManager::class)->placeDetail($placeId);
    }
}
