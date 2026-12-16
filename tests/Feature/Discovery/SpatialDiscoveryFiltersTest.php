<?php

declare(strict_types=1);

use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Discovery\Services\EventSearchFilterNormalizer;
use App\Features\Discovery\Services\EventSearchFilterRules;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\EntryPoints\Mcp\McpEventSearchService;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use App\Features\Places\Queries\VenueDirectoryQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

function spatialTestVenue(string $name, float $latitude, float $longitude): Venue
{
    $venue = Venue::factory()->create(['name' => $name, 'status' => 'verified']);

    syncPrimaryAddressForTest($venue, [
        'latitude' => $latitude,
        'longitude' => $longitude,
    ]);

    return $venue;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function spatialTestPublicEvent(Venue $venue, string $title, array $attributes = []): Event
{
    return Event::factory()->for($venue)->create(array_merge([
        'title' => $title,
        'delivery_mode' => EventFormat::InPerson->value,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ], $attributes));
}

it('filters the public institution directory to the requested bounding box', function (): void {
    $inside = Institution::factory()->create(['name' => 'Masjid Dalam Kotak', 'status' => 'verified']);
    syncPrimaryAddressForTest($inside, ['latitude' => 3.15, 'longitude' => 101.65]);

    $outside = Institution::factory()->create(['name' => 'Masjid Luar Kotak', 'status' => 'verified']);
    syncPrimaryAddressForTest($outside, ['latitude' => 4.5, 'longitude' => 103.0]);

    $response = $this->getJson('/api/v1/institutions?bbox=101.5,3.0,101.8,3.3');

    $response->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', (string) $inside->id);

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([(string) $inside->id]);
});

it('ignores malformed bounding boxes instead of constraining the institution directory', function (): void {
    Institution::factory()->create(['name' => 'Masjid Satu', 'status' => 'verified']);
    Institution::factory()->create(['name' => 'Masjid Dua', 'status' => 'verified']);

    $this->getJson('/api/v1/institutions?bbox=120,90,110,-90')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 2);
});

it('applies bounding box and nearby distance scope in the venue directory query', function (): void {
    $inside = spatialTestVenue('Dewan Dalam Kotak', 3.15, 101.65);
    spatialTestVenue('Dewan Luar Kotak', 4.5, 103.0);

    $directory = app(VenueDirectoryQuery::class);
    $paginationMeta = ['path' => '/tempat', 'query' => []];

    $bounded = $directory->paginate(
        search: null,
        countryId: null,
        stateId: null,
        page: 1,
        paginationMeta: $paginationMeta,
        perPage: 12,
        bounds: ['west' => 101.5, 'south' => 3.0, 'east' => 101.8, 'north' => 3.3],
    );

    $nearby = $directory->paginate(
        search: null,
        countryId: null,
        stateId: null,
        page: 1,
        paginationMeta: $paginationMeta,
        perPage: 12,
        latitude: 3.15,
        longitude: 101.65,
        radiusKm: 5,
    );

    expect($bounded->total())->toBe(1)
        ->and(collect($bounded->items())->pluck('id')->all())->toBe([(string) $inside->id])
        ->and($nearby->total())->toBe(1)
        ->and(collect($nearby->items())->pluck('id')->all())->toBe([(string) $inside->id])
        ->and((float) $nearby->items()[0]->distance_km)->toBe(0.0);
});

it('filters public search events by bounding box', function (): void {
    config()->set('scout.driver', 'database');

    $insideVenue = spatialTestVenue('Dewan Dalam Pencarian', 3.15, 101.65);
    spatialTestPublicEvent($insideVenue, 'Majlis Dalam Kotak');

    $outsideVenue = spatialTestVenue('Dewan Luar Pencarian', 4.5, 103.0);
    spatialTestPublicEvent($outsideVenue, 'Majlis Luar Kotak');

    $response = $this->getJson('/api/v1/search?bbox=101.5,3.0,101.8,3.3');

    $response->assertOk();

    $titles = collect($response->json('data.events.items'))->pluck('title')->all();

    expect($titles)->toContain('Majlis Dalam Kotak')
        ->not->toContain('Majlis Luar Kotak');
});

it('filters MCP event search by bounding box and reports the normalized filter', function (): void {
    config()->set('scout.driver', 'database');

    $insideVenue = spatialTestVenue('Dewan Dalam MCP', 3.15, 101.65);
    spatialTestPublicEvent($insideVenue, 'Majlis MCP Dalam Kotak');

    $outsideVenue = spatialTestVenue('Dewan Luar MCP', 4.5, 103.0);
    spatialTestPublicEvent($outsideVenue, 'Majlis MCP Luar Kotak');

    $result = app(McpEventSearchService::class)->search(['bbox' => '101.5,3.0,101.8,3.3']);

    expect(collect($result['data'])->pluck('title')->all())
        ->toContain('Majlis MCP Dalam Kotak')
        ->not->toContain('Majlis MCP Luar Kotak')
        ->and($result['meta']['search']['filters']['bbox'])->toBe([
            'west' => 101.5,
            'south' => 3.0,
            'east' => 101.8,
            'north' => 3.3,
        ]);
});

it('validates bbox and polygon arguments for MCP event search', function (): void {
    $rules = array_intersect_key(
        app(McpEventSearchService::class)->validationRules(),
        array_flip(['bbox', 'polygon']),
    );

    $valid = Validator::make([
        'bbox' => '101.5,3.0,101.8,3.3',
        'polygon' => 'POLYGON((101.5 3.0, 101.8 3.0, 101.8 3.3, 101.5 3.3, 101.5 3.0))',
    ], $rules);

    $invalid = Validator::make([
        'bbox' => '101.8,3.0,101.5,3.3',
        'polygon' => 'POINT(101.5 3.0)',
    ], $rules);

    expect($valid->passes())->toBeTrue()
        ->and($invalid->fails())->toBeTrue()
        ->and($invalid->errors()->keys())->toBe(['bbox', 'polygon']);
});

it('normalizes stored spatial filters and rejects invalid values through the filter rules', function (): void {
    $normalizer = app(EventSearchFilterNormalizer::class);
    $polygon = 'POLYGON((101.5 3.0, 101.8 3.0, 101.8 3.3, 101.5 3.3, 101.5 3.0))';

    expect($normalizer->normalizeForStorage([
        'bbox' => ['west' => '101.5', 'south' => 3.0, 'east' => 101.8, 'north' => 3.3],
        'polygon' => '  '.$polygon.'  ',
    ]))->toBe([
        'bbox' => ['west' => 101.5, 'south' => 3.0, 'east' => 101.8, 'north' => 3.3],
        'polygon' => $polygon,
    ])
        ->and($normalizer->normalizeForStorage([
            'bbox' => '120,90,110,-90',
            'polygon' => 'not-a-polygon',
        ]))->toBeNull();

    $rules = array_intersect_key(
        app(EventSearchFilterRules::class)->rules([]),
        array_flip(['filters.bbox', 'filters.polygon']),
    );

    expect(Validator::make([
        'filters' => ['bbox' => '101.5,3.0,101.8,3.3', 'polygon' => $polygon],
    ], $rules)->passes())->toBeTrue()
        ->and(Validator::make([
            'filters' => ['bbox' => 'nope', 'polygon' => 'POINT(101.5 3.0)'],
        ], $rules)->fails())->toBeTrue();
});

it('ranks nearby events by exact distance without replacing an explicit venue with its institution', function (): void {
    expect(Schema::hasColumn(AddressingTableResolver::resolve('addresses'), 'location'))->toBeTrue();

    config()->set('addressing.features.spatial.postgis', true);
    config()->set('scout.driver', 'database');

    $institution = Institution::factory()->create(['status' => 'verified']);
    syncPrimaryAddressForTest($institution, ['latitude' => 3.15, 'longitude' => 101.65]);

    $near = spatialTestVenue('Nearby venue', 3.16, 101.65);
    $far = spatialTestVenue('Distant venue', 4.5, 103.0);
    $venueEvent = spatialTestPublicEvent($near, 'Nearby venue event', ['institution_id' => $institution->id]);
    spatialTestPublicEvent($far, 'Distant explicit venue event', ['institution_id' => $institution->id]);

    $institutionEvent = Event::factory()->create([
        'title' => 'Institution location event',
        'institution_id' => $institution->id,
        'default_venue_id' => null,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $orphanVenueEvent = spatialTestPublicEvent($near, 'Orphan explicit venue event', ['institution_id' => $institution->id]);
    DB::table('events')->where('id', $orphanVenueEvent->getKey())->update(['default_venue_id' => (string) Str::uuid7()]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $hits = app(EventSearchService::class)->searchNearbyIds(
            lat: 3.15,
            lng: 101.65,
            radiusKm: 5,
            filters: ['time_scope' => 'all'],
            perPage: 10,
        );
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
    }

    expect($queries->contains(static fn (string $sql): bool => str_contains($sql, 'join lateral')
        && str_contains($sql, '"nearby_addressables"."addressable_id" = "nearby_effective_owner"."owner_id"')
        && str_contains($sql, '"nearby_addressables"."addressable_type" = "nearby_effective_owner"."owner_type"')))->toBeTrue()
        ->and($hits->eventIds)->toBe([(string) $institutionEvent->id, (string) $venueEvent->id])
        ->and($hits->total)->toBe(2)
        ->and($hits->distances[(string) $institutionEvent->id])->toBe(0.0)
        ->and($hits->distances[(string) $venueEvent->id])->toBeGreaterThan(1.0);
});

it('paginates only eligible nearby occurrences using public occurrence venue precedence', function (): void {
    $near = spatialTestVenue('Occurrence near', 3.15, 101.65);
    $far = spatialTestVenue('Occurrence far', 4.5, 103.0);
    $event = spatialTestPublicEvent($far, 'Occurrence distance fixture', ['delivery_mode' => EventFormat::InPerson->value]);
    $nearOccurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Occurrence near fixture',
        'starts_at' => now()->addDays(3),
        'status' => 'published',
        'visibility' => 'public',
        'delivery_mode' => EventFormat::InPerson->value,
    ]);
    $onlineOccurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Occurrence online fixture',
        'starts_at' => now()->addDays(4),
        'status' => 'published',
        'visibility' => 'public',
        'delivery_mode' => EventFormat::Online->value,
    ]);
    $privateLocationOccurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Occurrence private venue fixture',
        'starts_at' => now()->addDays(5),
        'status' => 'published',
        'visibility' => 'public',
    ]);

    foreach ([$nearOccurrence, $onlineOccurrence, $privateLocationOccurrence] as $occurrence) {
        EventLocation::query()->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $occurrence->getKey(),
            'event_session_id' => null,
            'location_role' => 'primary',
            'venue_id' => $near->getKey(),
            'visibility' => $occurrence->is($privateLocationOccurrence) ? 'private' : 'public',
            'status' => 'active',
            'sort_order' => 0,
        ]);
    }

    $reader = app(EventScheduleReads::class);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $result = $reader->paginatePublicScheduleOccurrences(null, ['time_scope' => 'upcoming'], 1, 1, 'distance', 3.15, 101.65, 5);
        $spatialQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'nearby_effective_owner') && str_contains($sql, 'ST_DWithin'));
    } finally {
        DB::disableQueryLog();
    }

    expect($spatialQueries)->toHaveCount(1)
        ->and($spatialQueries->first())->toContain('count(*) as matching_total')
        ->and($spatialQueries->first())->not->toContain('count(*) over ()');

    $empty = $reader->paginatePublicScheduleOccurrences(null, ['time_scope' => 'upcoming'], 2, 1, 'distance', 3.15, 101.65, 5);

    expect($result['total'])->toBe(1)
        ->and(array_column($result['rows'], 'occurrence_id'))->toBe([(string) $nearOccurrence->getKey()])
        ->and($result['rows'][0]['distance_km'])->toBeLessThan(0.001)
        ->and($empty['total'])->toBe(1)
        ->and($empty['rows'])->toBeEmpty();

    $page = app(PublicScheduleDiscoveryService::class)->search(
        filters: ['time_scope' => 'upcoming'],
        perPage: 1,
        sort: 'distance',
        latitude: 3.15,
        longitude: 101.65,
        radiusKm: 5,
    );

    expect($page->total())->toBe(1)
        ->and($page->items()[0]->id())->toBe((string) $nearOccurrence->getKey())
        ->and($page->items()[0]->distanceKm)->toBeLessThan(0.001);
});

it('orders nearby occurrence results across effective owner and exact radius boundaries without orphan fallback', function (): void {
    config()->set('addressing.features.spatial.postgis', true);

    $institution = Institution::factory()->create(['status' => 'verified']);
    syncPrimaryAddressForTest($institution, ['latitude' => 3.15, 'longitude' => 101.65]);
    $inside = spatialTestVenue('Inside radius', 3.194, 101.65);
    $outside = spatialTestVenue('Outside radius', 3.196, 101.65);

    $base = [
        'institution_id' => $institution->getKey(),
        'delivery_mode' => EventFormat::InPerson->value,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ];

    $fallback = Event::factory()->create([...$base, 'default_venue_id' => null]);
    $insideEvent = spatialTestPublicEvent($inside, 'Inside explicit venue', $base);
    $outsideEvent = spatialTestPublicEvent($outside, 'Outside explicit venue', $base);
    $orphan = spatialTestPublicEvent($inside, 'Orphan explicit venue', $base);
    DB::table('events')->where('id', $orphan->getKey())->update(['default_venue_id' => (string) Str::uuid7()]);

    $reader = app(EventScheduleReads::class);
    $result = $reader->paginatePublicScheduleOccurrences(null, ['time_scope' => 'upcoming'], 1, 12, 'distance', 3.15, 101.65, 5);
    $eventIds = array_column($result['rows'], 'event_id');
    $distances = array_column($result['rows'], 'distance_km');

    expect($eventIds)->toContain((string) $fallback->getKey(), (string) $insideEvent->getKey())
        ->not->toContain((string) $outsideEvent->getKey(), (string) $orphan->getKey())
        ->and($distances[0])->toBeLessThan(0.001)
        ->and($distances[count($distances) - 1])->toBeGreaterThan(4.8)
        ->and($distances[count($distances) - 1])->toBeLessThan(5.0);
});

it('uses the actual public occurrence venue for state, country, spatial, venue and delivery filters and card location', function (): void {
    config()->set('addressing.features.spatial.postgis', true);
    $selangor = createTestPackageGeography('Selangor', 'Petaling', 'Subang');
    $pahang = createTestPackageGeography('Pahang', 'Kuantan');
    $near = spatialTestVenue('Actual occurrence venue', 3.15, 101.65);
    $far = spatialTestVenue('Parent venue elsewhere', 4.5, 103.0);
    syncPrimaryAddressForTest($near, [...$selangor['address'], 'country_code' => 'MY', 'latitude' => 3.15, 'longitude' => 101.65]);
    syncPrimaryAddressForTest($far, [...$pahang['address'], 'country_code' => 'MY', 'latitude' => 4.5, 'longitude' => 103.0]);
    $event = spatialTestPublicEvent($far, 'Geography override fixture', ['delivery_mode' => EventFormat::InPerson->value]);
    $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'Public override fixture',
        'starts_at' => now()->addDays(3),
        'status' => 'published',
        'visibility' => 'public',
        'delivery_mode' => EventFormat::Hybrid->value,
    ]);

    foreach ([
        [$far, 'additional', 'public', 0],
        [$far, 'primary', 'private', 0],
        [$near, 'primary', 'public', 1],
    ] as [$venue, $role, $visibility, $order]) {
        EventLocation::query()->create([
            'event_id' => $event->getKey(),
            'event_occurrence_id' => $occurrence->getKey(),
            'location_role' => $role,
            'venue_id' => $venue->getKey(),
            'visibility' => $visibility,
            'status' => 'active',
            'sort_order' => $order,
        ]);
    }

    $session = app(CreateEventSessionAction::class)->handle($occurrence, [
        'title' => 'Session at a different venue',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addMinutes(30),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'event_session_id' => $session->getKey(),
        'location_role' => 'primary',
        'venue_id' => $far->getKey(),
        'visibility' => 'public',
        'status' => 'active',
        'sort_order' => 0,
    ]);

    $reader = app(EventScheduleReads::class);
    $filters = ['time_scope' => 'upcoming', 'state_id' => (string) $selangor['state']->getKey()];
    $expected = [(string) $occurrence->getKey()];

    foreach ([
        $filters,
        [...$filters, 'venue_id' => (string) $near->getKey()],
        [...$filters, 'event_format' => 'hybrid'],
        [...$filters, 'bbox' => '101.5,3.0,101.8,3.3'],
        [...$filters, 'polygon' => 'POLYGON((101.5 3,101.8 3,101.8 3.3,101.5 3.3,101.5 3))'],
    ] as $criteria) {
        $result = $reader->paginatePublicScheduleOccurrences(null, $criteria, 1, 12);
        expect(array_column($result['rows'], 'occurrence_id'))->toBe($expected);
    }

    $nearby = $reader->paginatePublicScheduleOccurrences(null, $filters, 1, 12, 'distance', 3.15, 101.65, 5);
    expect(array_column($nearby['rows'], 'occurrence_id'))->toBe($expected);

    $page = app(PublicScheduleDiscoveryService::class)->search(filters: $filters, perPage: 12);
    $leaf = $page->items()[0];
    expect($leaf->id())->toBe($expected[0])
        ->and($leaf->effectiveVenueId())->toBe((string) $near->getKey())
        ->and($leaf->locationName())->toBe('Actual occurrence venue');
    $html = view('components.events.schedule-card', ['scheduleLeaf' => $leaf])->render();
    expect($html)->toContain('Actual occurrence venue');
});

it('uses the occurrence country rather than its parent country for international schedules', function (): void {
    config()->set('addressing.features.spatial.postgis', true);
    $malaysiaId = testMalaysiaCountryId();
    $singaporeId = (string) ensureTestAddressCountry('SG', 'Singapore', 'SGP', ['Asia/Singapore'], '65')->getKey();
    $malaysiaVenue = spatialTestVenue('Malaysian parent', 3.15, 101.65);
    $singaporeVenue = spatialTestVenue('Singapore occurrence', 1.3521, 103.8198);
    syncPrimaryAddressForTest($malaysiaVenue, ['country_id' => $malaysiaId, 'country_code' => 'MY', 'latitude' => 3.15, 'longitude' => 101.65]);
    syncPrimaryAddressForTest($singaporeVenue, ['country_id' => $singaporeId, 'country_code' => 'SG', 'latitude' => 1.3521, 'longitude' => 103.8198]);
    $event = spatialTestPublicEvent($malaysiaVenue, 'International programme', ['delivery_mode' => EventFormat::InPerson->value]);
    $occurrence = app(CreateEventOccurrenceAction::class)->handle($event, [
        'title' => 'مجليس Singapore',
        'starts_at' => now()->addDays(3),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    EventLocation::query()->create([
        'event_id' => $event->getKey(),
        'event_occurrence_id' => $occurrence->getKey(),
        'location_role' => 'primary',
        'venue_id' => $singaporeVenue->getKey(),
        'visibility' => 'public',
        'status' => 'active',
    ]);

    $reader = app(EventScheduleReads::class);
    $filters = ['time_scope' => 'upcoming', 'country_id' => $singaporeId, 'matching_event_id' => (string) $event->getKey()];
    $nearby = $reader->paginatePublicScheduleOccurrences(null, $filters, 1, 12, 'distance', 1.3521, 103.8198, 10);
    expect(array_column($nearby['rows'], 'occurrence_id'))->toBe([(string) $occurrence->getKey()])
        ->and($nearby['total'])->toBe(1);

    $malaysia = $reader->paginatePublicScheduleOccurrences(null, [...$filters, 'country_id' => $malaysiaId], 1, 12, 'distance', 3.15, 101.65, 10);
    expect(array_column($malaysia['rows'], 'occurrence_id'))->not->toContain((string) $occurrence->getKey());

    $page = app(PublicScheduleDiscoveryService::class)->search(filters: $filters, perPage: 12);
    expect($page->items()[0]->effectiveVenueId())->toBe((string) $singaporeVenue->getKey())
        ->and($page->items()[0]->locationName())->toBe('Singapore occurrence');
});

it('excludes nonpublic parent locations from occurrence discovery and selects the first public primary', function (): void {
    config()->set('addressing.features.spatial.postgis', true);
    $hidden = spatialTestVenue('Private parent location', 3.15, 101.65);
    $visible = spatialTestVenue('Public parent location', 4.5, 103.0);
    $event = spatialTestPublicEvent($hidden, 'Public parent location fallback', ['default_venue_id' => null]);
    foreach ([[$hidden, 'private', 0], [$visible, 'public', 1]] as [$venue, $visibility, $order]) {
        EventLocation::query()->create([
            'event_id' => $event->getKey(),
            'location_role' => 'primary',
            'venue_id' => $venue->getKey(),
            'visibility' => $visibility,
            'status' => 'active',
            'sort_order' => $order,
        ]);
    }
    $filters = ['time_scope' => 'upcoming', 'matching_event_id' => (string) $event->getKey()];
    $reader = app(EventScheduleReads::class);
    $hiddenResults = $reader->paginatePublicScheduleOccurrences(null, $filters, 1, 12, 'distance', 3.15, 101.65, 5);
    $visibleResults = $reader->paginatePublicScheduleOccurrences(null, $filters, 1, 12, 'distance', 4.5, 103.0, 5);
    expect($hiddenResults['total'])->toBe(0)
        ->and($visibleResults['total'])->toBe(1);
    $page = app(PublicScheduleDiscoveryService::class)->search(filters: $filters, perPage: 12);
    expect($page->items()[0]->effectiveVenueId())->toBe((string) $visible->getKey())
        ->and($page->items()[0]->locationName())->toBe('Public parent location');
});
