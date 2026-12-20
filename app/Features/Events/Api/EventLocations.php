<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface EventLocations
{
    /**
     * @param  list<string>  $spaceIds
     */
    public function sync(string $eventId, ?string $venueId = null, array $spaceIds = []): void;

    public function syncPrimaryFromSelection(
        string $eventId,
        bool $venueChanged,
    ): bool;
}
