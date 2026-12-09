<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Venues\Actions\SyncEventLocationsAction as PackageWriter;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Api\EventLocations;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\EventModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Owns event-level event_locations rows behind Event::syncLocation and the
 * default-venue selection observer.
 */
final readonly class SyncEventLocationsAction implements EventLocations
{
    public function __construct(
        private PackageWriter $writer,
        private PublicListingsCacheInvalidator $listings,
        private DiscoveryProjectionSync $projections,
    ) {}

    /** @param list<string> $spaceIds */
    public function sync(string $eventId, ?string $venueId = null, array $spaceIds = []): void
    {
        DB::transaction(function () use ($eventId, $venueId, $spaceIds): void {
            $before = $this->locationSnapshot($eventId);

            $this->writer->sync($eventId, $venueId, $spaceIds);

            if ($this->locationSnapshot($eventId) !== $before) {
                $this->listings->bustMajlisListing();
                $this->projections->enqueueEvent($eventId);
            }
        });
    }

    public function syncSelectedPrimaryLocation(Event $event): void
    {
        $changed = $this->syncPrimaryFromSelection(
            (string) $event->getKey(),
            venueChanged: $event->wasChanged('default_venue_id'),
        );

        if ($changed) {
            $event->unsetRelation('primaryLocation');
        }
    }

    public function syncPrimaryFromSelection(
        string $eventId,
        bool $venueChanged,
    ): bool {
        return DB::transaction(function () use ($eventId): bool {
            $event = EventModel::query('event')->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();

            $changed = $this->syncLockedPrimaryFromSelection($event);

            if ($changed) {
                $this->listings->bustMajlisListing();
                $this->projections->enqueueEvent($eventId);
            }

            return $changed;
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

    /**
     * @return list<array{role: string, venue_id: string, venue_space_id: string, venue_space_type_id: string, status: string, visibility: string, sort_order: int}>
     */
    private function locationSnapshot(string $eventId): array
    {
        return array_values(EventLocation::query()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->orderBy('location_role')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['location_role', 'venue_id', 'venue_space_id', 'venue_space_type_id', 'status', 'visibility', 'sort_order'])
            ->map(static fn (EventLocation $location): array => [
                'role' => (string) $location->getAttribute('location_role'),
                'venue_id' => (string) ($location->getAttribute('venue_id') ?? ''),
                'venue_space_id' => (string) ($location->getAttribute('venue_space_id') ?? ''),
                'venue_space_type_id' => (string) ($location->getAttribute('venue_space_type_id') ?? ''),
                'status' => (string) ($location->getAttribute('status') ?? ''),
                'visibility' => (string) ($location->getAttribute('visibility') ?? ''),
                'sort_order' => (int) ($location->getAttribute('sort_order') ?? 0),
            ])
            ->all());
    }
}
