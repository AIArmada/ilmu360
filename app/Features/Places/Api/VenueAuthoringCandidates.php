<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

interface VenueAuthoringCandidates
{
    /**
     * @return array<string, string>
     */
    public function options(?string $countryId = null): array;

    public function canUse(string $venueId): bool;

    public function belongsToCountry(string $venueId, string $countryId): bool;
}
