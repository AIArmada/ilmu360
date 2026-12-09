<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Places\Models\Venue;
use App\Features\Places\Persistence\VenueWriter;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Support\Facades\DB;

/**
 * Delete a venue through the owning feature.
 *
 * The Venue model keeps its package hooks and deleted-event institution link
 * cleanup; the Places writer owns the transactional row delete.
 */
final readonly class DeleteVenueAction
{
    public function __construct(
        private VenueWriter $venueWriter,
        private DiscoveryProjectionSync $projections,
    ) {}

    public function handle(Venue $venue): void
    {
        MorphModelResolver::assert($venue, 'venue');

        $linkedEventIds = DB::table((string) config('events.database.tables.events', 'events'))
            ->where('default_venue_id', (string) $venue->getKey())
            ->pluck('id')
            ->merge(DB::table((string) config('events.database.tables.event_locations', 'event_locations'))
                ->where('venue_id', (string) $venue->getKey())
                ->pluck('event_id'))
            ->unique();

        foreach ($linkedEventIds as $linkedEventId) {
            $this->projections->enqueueEvent((string) $linkedEventId);
        }

        $this->venueWriter->delete($venue);
    }
}
