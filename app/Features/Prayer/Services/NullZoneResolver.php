<?php

declare(strict_types=1);

namespace App\Features\Prayer\Services;

use App\Features\Prayer\Api\PrayerZoneResolver;

final class NullZoneResolver implements PrayerZoneResolver
{
    /**
     * @param  list<string>  $districtCandidates
     * @return array{zone: null, lat: float|null, lng: float|null, source: string}
     */
    public function resolve(
        ?float $latitude,
        ?float $longitude,
        ?string $stateCode = null,
        array $districtCandidates = [],
    ): array {
        return [
            'zone' => null,
            'lat' => $latitude,
            'lng' => $longitude,
            'source' => 'no-zone',
        ];
    }

    public function queueGpsResolution(float $latitude, float $longitude): void {}

    public function isKnownZone(string $zone): bool
    {
        return false;
    }

    public function zoneCodes(): array
    {
        return [];
    }

    public function coordsForZone(string $zone): ?array
    {
        return null;
    }
}
