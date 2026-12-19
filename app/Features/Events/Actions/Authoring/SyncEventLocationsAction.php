<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Venues\Actions\SyncEventLocationsAction as PackageWriter;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Platform\EventWriteGuard;
use App\Features\Events\Api\EventLocations;
use App\Features\Events\Models\Event;
use Illuminate\Database\Eloquent\Model;

/**
 * Owns event-level event_locations rows behind Event::syncLocation and the
 * default-venue selection observer. Listing invalidation for every scope
 * (event, occurrence, session) is owned by EventLocationObserver so the
 * generation bump commits or rolls back with the location write itself.
 */
final readonly class SyncEventLocationsAction implements EventLocations
{
    public function __construct(private PackageWriter $writer) {}

    /** @param list<string> $spaceIds */
    public function sync(string $eventId, ?string $venueId = null, array $spaceIds = []): void
    {
        (new Event)->getConnection()->transaction(function () use ($eventId, $venueId, $spaceIds): void {
            EventWriteGuard::findOrFail($eventId, lockForUpdate: true);

            $this->writer->sync($eventId, $venueId, $spaceIds);
        });
    }

    public function syncSelectedPrimaryLocation(Event $event): void
    {
        $changed = $this->syncPrimaryFromSelection(
            (string) $event->getKey(),
            venueChanged: $event->wasChanged('default_venue_id'),
        );

        if ($changed) {
            $event->unsetRelation('primaryLocation')->unsetRelation('publicPrimaryLocation')->unsetRelation('primaryLocationVenue');
        }
    }

    public function syncPrimaryFromSelection(
        string $eventId,
        bool $venueChanged,
    ): bool {
        return (new Event)->getConnection()->transaction(function () use ($eventId): bool {
            $event = Event::query()->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();

            return $this->syncLockedPrimaryFromSelection($event);
        });
    }

    private function syncLockedPrimaryFromSelection(Model $event): bool
    {
        $eventId = (string) $event->getKey();

        $venueId = $event->getAttribute('default_venue_id');
        $venueId = is_string($venueId) && $venueId !== '' ? $venueId : null;

        $primaryLocation = EventLocation::query()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->where('location_role', 'primary')
            ->orderBy('sort_order')
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if ($venueId === null) {
            // Only clear a stale venue-backed primary row. A null-venue row
            // can still carry an institution/space selection and must survive.
            if (
                $primaryLocation instanceof EventLocation
                && $primaryLocation->getAttribute('venue_id') !== null
            ) {
                $this->writer->sync($eventId, null, []);

                return true;
            }

            return false;
        }

        if (
            $primaryLocation instanceof EventLocation
            && (string) $primaryLocation->getAttribute('venue_id') === $venueId
        ) {
            return false;
        }

        $this->writer->sync($eventId, $venueId, []);

        return true;
    }
}
