<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use AIArmada\Events\Features\Venues\Models\VenueSpaceType;
use App\Features\Events\Api\EventLocations;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\EventModel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Owns event-level event_locations rows behind Event::syncLocation and the
 * default-venue selection observer.
 */
final readonly class SyncEventLocationsAction implements EventLocations
{
    /**
     * @param  list<string>  $spaceIds
     */
    public function sync(string $eventId, ?string $venueId = null, array $spaceIds = []): void
    {
        if ($venueId !== null && ! Str::isUuid($venueId)) {
            throw ValidationException::withMessages(['venue_id' => 'Select a valid venue.']);
        }

        foreach ($spaceIds as $spaceId) {
            if (! is_string($spaceId) || ! Str::isUuid($spaceId)) {
                throw ValidationException::withMessages(['space_ids' => 'Select valid spaces.']);
            }
        }

        $spaceIds = array_values(array_unique($spaceIds));

        DB::transaction(function () use ($eventId, $venueId, $spaceIds): void {
            EventModel::query('event')->withoutOwnerScope()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $this->replaceLocations($eventId, $venueId, $spaceIds);
        });
    }

    /** @param list<string> $spaceIds */
    private function replaceLocations(string $eventId, ?string $venueId, array $spaceIds): void
    {
        $existingSnapshots = EventLocation::query()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->whereNotNull('venue_space_id')
            ->pluck('space_name_snapshot', 'venue_space_id')
            ->all();

        $spaces = EventModel::query('space')
            ->whereKey($spaceIds)
            ->get(['id', 'name', 'space_type'])
            ->keyBy(fn (Model $space): string => (string) $space->getKey());

        if ($spaces->count() !== count($spaceIds)) {
            throw ValidationException::withMessages(['space_ids' => 'One or more selected spaces are unavailable.']);
        }

        if ($venueId !== null && ! EventModel::query('venue')->whereKey($venueId)->exists()) {
            throw ValidationException::withMessages(['venue_id' => 'The selected venue is unavailable.']);
        }

        $spaceTypeIds = VenueSpaceType::query()
            ->whereIn('code', $spaces->pluck('space_type')->filter()->unique()->values())
            ->pluck('id', 'code')
            ->all();

        EventLocation::query()
            ->where('event_id', $eventId)
            ->whereNull('event_occurrence_id')
            ->whereNull('event_session_id')
            ->delete();

        if (($venueId !== null && $venueId !== '') || $spaceIds !== []) {
            $first = true;

            foreach ($spaceIds as $i => $spaceId) {
                $location = EventLocation::query()->create([
                    'event_id' => $eventId,
                    'event_occurrence_id' => null,
                    'event_session_id' => null,
                    'location_role' => $first ? 'primary' : 'additional',
                    'venue_id' => $first ? $venueId : null,
                    'venue_space_id' => $spaceId,
                    'venue_space_type_id' => isset($spaces[$spaceId])
                        ? ($spaceTypeIds[(string) $spaces[$spaceId]->getAttribute('space_type')] ?? null)
                        : null,
                    'space_name_snapshot' => array_key_exists($spaceId, $existingSnapshots)
                        ? $existingSnapshots[$spaceId]
                        : ($spaces[$spaceId] ?? null)?->getAttribute('name'),
                    'visibility' => 'public',
                    'status' => 'active',
                    'sort_order' => $i,
                ]);

                if (array_key_exists($spaceId, $existingSnapshots)) {
                    $location->updateQuietly([
                        'space_name_snapshot' => $existingSnapshots[$spaceId],
                    ]);
                }

                $first = false;
            }

            if ($first && $venueId !== null && $venueId !== '') {
                EventLocation::query()->create([
                    'event_id' => $eventId,
                    'event_occurrence_id' => null,
                    'event_session_id' => null,
                    'location_role' => 'primary',
                    'venue_id' => $venueId,
                    'venue_space_id' => null,
                    'visibility' => 'public',
                    'status' => 'active',
                    'sort_order' => 0,
                ]);
            }
        }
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
                $this->replaceLocations($eventId, null, []);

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

        $this->replaceLocations($eventId, $venueId, []);

        return true;
    }
}
