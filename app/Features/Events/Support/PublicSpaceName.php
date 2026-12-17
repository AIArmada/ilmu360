<?php

declare(strict_types=1);

namespace App\Features\Events\Support;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpace;
use App\Features\Places\Api\SpaceLocation;

final class PublicSpaceName
{
    public static function forLocation(?EventLocation $location): ?string
    {
        if (! $location instanceof EventLocation || $location->status !== 'active' || $location->visibility !== 'public') {
            return null;
        }

        $space = $location->relationLoaded('venueSpace')
            ? $location->getRelation('venueSpace')
            : null;

        if (! $space instanceof VenueSpace) {
            return null;
        }

        return app(SpaceLocation::class)->publicName(
            (string) ($location->getAttribute('space_name_snapshot') ?? ''),
            $space->name,
            (string) $space->getAttribute('status'),
            (string) $space->getAttribute('visibility'),
        );
    }
}
