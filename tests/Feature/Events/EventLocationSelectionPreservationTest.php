<?php

use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Events\EntryPoints\Http\Data\EventPayloadData;
use App\Features\Events\Models\Event;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

it('keeps venue-change replace semantics for event-level spaces', function (): void {
    $institution = Institution::factory()->create();
    $oldVenue = Venue::factory()->create();
    $newVenue = Venue::factory()->create();
    $space = Space::factory()->create(['venue_id' => $oldVenue->getKey()]);

    $event = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'default_venue_id' => $oldVenue->getKey(),
    ]);

    $event->syncLocation((string) $oldVenue->getKey(), [(string) $space->getKey()]);

    $event->update(['default_venue_id' => $newVenue->getKey()]);

    $locations = EventLocation::query()
        ->where('event_id', $event->getKey())
        ->whereNull('event_occurrence_id')
        ->whereNull('event_session_id')
        ->get();

    expect($locations->pluck('venue_space_id')->filter()->all())->toBeEmpty()
        ->and($locations->firstWhere('location_role', 'primary')?->venue_id)->toBe((string) $newVenue->getKey());
});

it('rejects unavailable space and venue replacements before removing current locations', function (): void {
    $venue = Venue::factory()->create();
    $space = Space::factory()->create(['venue_id' => $venue->getKey()]);
    $event = Event::factory()->create(['default_venue_id' => $venue->getKey()]);
    $event->syncLocation((string) $venue->getKey(), [(string) $space->getKey()]);

    expect(fn () => $event->syncLocation((string) $venue->getKey(), ['invalid']))
        ->toThrow(ValidationException::class)
        ->and(fn () => $event->syncLocation((string) $venue->getKey(), [(string) Str::uuid()]))
        ->toThrow(ValidationException::class)
        ->and(fn () => $event->syncLocation((string) Str::uuid()))
        ->toThrow(ValidationException::class)
        ->and(EventLocation::query()->where('event_id', $event->getKey())->where('venue_space_id', $space->getKey())->exists())->toBeTrue();
});

it('measures guarded event location replacement as the selected spaces grow', function (): void {
    $venue = Venue::factory()->create();
    $event = Event::factory()->create(['default_venue_id' => $venue->getKey()]);
    $spaces = Space::factory()->count(8)->create(['venue_id' => $venue->getKey()]);
    $ids = $spaces->modelKeys();

    $measure = static function (array $selection) use ($event, $venue): int {
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $event->syncLocation((string) $venue->getKey(), $selection);
            $reads = count(array_filter(DB::getQueryLog(), static fn (array $query): bool => str_starts_with(mb_strtolower(mb_ltrim($query['query'])), 'select')));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        expect(EventLocation::query()->where('event_id', $event->getKey())->whereNull('event_occurrence_id')->whereNull('event_session_id')->orderBy('sort_order')->pluck('venue_space_id')->all())->toBe($selection);

        return $reads;
    };

    $small = $measure(array_slice($ids, 0, 2));
    $large = $measure($ids);

    fwrite(STDOUT, sprintf("\nEvent location replacement SELECTs: 2 spaces=%d; 8 spaces replacing 2=%d\n", $small, $large));

    expect($small)->toBeGreaterThan(0)
        ->and($large)->toBeLessThanOrEqual(6 * $small);
});

it('locks the event before reading its location invalidation snapshot', function (): void {
    $venue = Venue::factory()->create();
    $event = Event::factory()->create();
    $connection = $event->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $event->syncLocation((string) $venue->getKey());
        $queries = collect($connection->getQueryLog())->pluck('query');
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $eventLock = $queries->search(static fn (string $sql): bool => str_contains($sql, '"events"') && str_contains($sql, 'for update'));
    $snapshot = $queries->search(static fn (string $sql): bool => str_contains($sql, '"event_locations"') && str_contains($sql, '"location_role"'));

    expect($eventLock)->not->toBeFalse()
        ->and($snapshot)->not->toBeFalse()
        ->and($eventLock)->toBeLessThan($snapshot);
});

it('preserves the owner-visible primary location while resolving the public primary venue', function (): void {
    $privateVenue = Venue::factory()->create();
    $publicVenue = Venue::factory()->create();
    $event = Event::factory()->create([
        'default_venue_id' => null,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
    ]);
    foreach ($event->locations()->get() as $location) {
        $location->delete();
    }
    $private = EventLocation::factory()->create([
        'event_id' => $event->getKey(),
        'venue_id' => $privateVenue->getKey(),
        'location_role' => 'primary',
        'visibility' => 'private',
        'status' => 'active',
        'sort_order' => 0,
    ]);
    EventLocation::factory()->create([
        'event_id' => $event->getKey(),
        'venue_id' => $publicVenue->getKey(),
        'location_role' => 'primary',
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 1,
    ]);

    $event->load(['institution', 'primaryLocation']);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->load('locations');
    $leaf = new PublicScheduleLeaf($event, $occurrence);

    expect($event->primaryLocation?->getKey())->toBe($private->getKey())
        ->and($leaf->effectiveVenueId())->toBe($publicVenue->getKey())
        ->and($event->primaryLocationVenueId())->toBe($publicVenue->getKey())
        ->and($event->primaryLocation?->getKey())->toBe($private->getKey())
        ->and($event->publicPrimaryLocation?->venue_id)->toBe($publicVenue->getKey());

    $payload = EventPayloadData::fromModel($event)->toArray();

    expect($payload)->not->toHaveKey('primary_location')
        ->and($payload)->not->toHaveKey('public_primary_location')
        ->and($event->primaryLocation?->getKey())->toBe($private->getKey());

    $event->syncLocation((string) $privateVenue->getKey());

    expect($event->relationLoaded('publicPrimaryLocation'))->toBeFalse()
        ->and($event->primaryLocationVenueId())->toBe($privateVenue->getKey());
});
