<?php

use AIArmada\Events\Data\EventFormat;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\EventDiscoveryFilterSet;
use App\Features\Events\Queries\TypesenseEventDiscovery;
use App\Features\References\Api\ReferenceQueries;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\TypesenseEngine;

/**
 * @return array{0: EventDiscoveryFilterSet, 1: EventCategoryCatalog, 2: ReferenceQueries}
 */
function typesenseDiscoveryDependencies(): array
{
    return [
        new EventDiscoveryFilterSet,
        app(EventCategoryCatalog::class),
        app(ReferenceQueries::class),
    ];
}

/**
 * Create an anonymous class extending TypesenseEventDiscovery
 * that exposes protected methods for testing.
 */
function exposedTypesenseDiscovery(): TypesenseEventDiscovery
{
    return new class(...typesenseDiscoveryDependencies()) extends TypesenseEventDiscovery
    {
        /**
         * @param  array<string, mixed>  $filters
         * @return array<int, string>
         */
        public function exposedBuildTypesenseFilterParts(array $filters): array
        {
            return $this->buildTypesenseFilterParts($filters);
        }
    };
}

test('discovery criteria are normalized deterministically before search execution', function () {
    $factory = new EventDiscoveryCriteriaFactory;
    $countryId = (string) Str::uuid();
    $filters = [
        'country_id' => $countryId,
        'state_id' => 'not-a-uuid',
        'person_ids' => [$countryId, 'invalid'],
        'starts_after' => '2026-07-16',
        'starts_before' => '2026-07-20',
        'venue_id' => $countryId,
        'empty' => '   ',
    ];

    $first = $factory->fromSearch('  tafsir  ', $filters, 20, 'time');
    $second = $factory->fromSearch(' tafsir ', $filters, 20, 'time');

    expect($first)->toEqual($second)
        ->and($first->text)->toBe('tafsir')
        ->and($first->countryId)->toBe($countryId)
        ->and($first->stateId)->toBeNull()
        ->and($first->relationFilters['person_ids'])->toBe([$countryId])
        ->and($first->startsAfterUtc?->getTimezone()->getName())->toBe('UTC')
        ->and($first->requiresDatabaseFiltering)->toBeTrue()
        ->and($first->filters)->not->toHaveKey('empty');
});

test('typesense filters restrict discovery to public event statuses', function () {
    $discovery = exposedTypesenseDiscovery();

    $filters = $discovery->exposedBuildTypesenseFilterParts([]);

    expect($filters)->toContain('status:=[approved,pending,cancelled]');
});

test('typesense filters include role-keyed area constraint when provided', function () {
    $discovery = exposedTypesenseDiscovery();
    $areaId = (string) Str::uuid();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'area_assignments' => [
            'administrative_subdivision' => $areaId,
        ],
    ]);

    expect($filters)->toContain('administrative_subdivision:='.$areaId);
});

test('typesense filters include country constraint when provided', function () {
    $discovery = exposedTypesenseDiscovery();
    $countryId = (string) Str::uuid();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'country_id' => $countryId,
    ]);

    expect($filters)->toContain('country_id:='.$countryId);
});

test('country filter alone requires authoritative database filtering', function () {
    $factory = new EventDiscoveryCriteriaFactory;
    $countryId = (string) Str::uuid();

    expect($factory->fromSearch(null, ['country_id' => $countryId], 20, 'time')->requiresDatabaseFiltering)->toBeTrue();
});

test('reference author searches force database fallback', function () {
    $factory = new EventDiscoveryCriteriaFactory;

    expect($factory->fromSearch(null, ['reference_author_search' => 'Muhammad Abduh'], 20, 'time')->requiresDatabaseFiltering)
        ->toBeTrue()
        ->and($factory->fromSearch(null, ['reference_author_search' => ['Muhammad Abduh']], 20, 'time')->requiresDatabaseFiltering)
        ->toBeTrue();
});

test('typesense filters include domain tag ids constraint when provided', function () {
    $discovery = exposedTypesenseDiscovery();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'domain_tag_ids' => ['tag-1', 'tag-2'],
    ]);

    expect($filters)->toContain('domain_tag_ids:[tag-1,tag-2]');
});

test('typesense filters include source, issue, and reference constraints when provided', function () {
    $discovery = exposedTypesenseDiscovery();
    $referenceId = (string) Str::uuid();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'source_tag_ids' => ['source-1'],
        'issue_tag_ids' => ['issue-1'],
        'reference_ids' => [$referenceId],
    ]);

    expect($filters)
        ->toContain('source_tag_ids:[source-1]')
        ->toContain('issue_tag_ids:[issue-1]')
        ->toContain('reference_ids:['.$referenceId.']');
});

test('typesense filters include linked PIC profile ids', function () {
    $discovery = exposedTypesenseDiscovery();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'person_in_charge_ids' => ['person-1'],
    ]);

    expect($filters)->toContain('person_in_charge_ids:[person-1]');
});

test('typesense starts_after filter uses held-period overlap semantics', function () {
    $discovery = exposedTypesenseDiscovery();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'time_scope' => 'all',
        'starts_after' => '2026-03-20',
    ]);

    $overlapFilter = collect($filters)->first(
        static fn (string $filter): bool => str_starts_with($filter, 'ends_at:>='),
    );

    expect($overlapFilter)->not->toBeNull();
});

test('typesense past scope filters by the end instant', function () {
    $discovery = exposedTypesenseDiscovery();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'time_scope' => 'past',
    ]);

    expect(collect($filters)->contains(static fn (string $filter): bool => str_starts_with($filter, 'ends_at:<')))
        ->toBeTrue();
});

test('typesense rehydration revalidates current event visibility and publication', function () {
    config(['scout.driver' => 'database']);

    $stalePrivate = Event::factory()->create([
        'title' => 'Stale Rehydration Private Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $staleUnpublished = Event::factory()->create([
        'title' => 'Stale Rehydration Unpublished Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(3),
    ]);
    $fresh = Event::factory()->create([
        'title' => 'Stale Rehydration Current Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(4),
    ]);

    // Search-engine filters read indexed values; the current rows are now
    // non-public while the engine still matches the same query text.
    $stalePrivate->updateQuietly(['visibility' => 'private']);
    $staleUnpublished->updateQuietly(['published_at' => null]);

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);
    $expectedIds = [(string) $fresh->getKey()];

    $results = $discovery->search($factory->fromSearch('Stale Rehydration', [], 20, 'time'));
    $nearby = $discovery->nearby($factory->fromSearch(null, [], 20, 'distance', 3.139, 101.6869, 20));
    $nearbyQuery = $discovery->nearbyWithQuery($factory->fromSearch(
        'Stale Rehydration',
        [],
        20,
        'distance',
        3.139,
        101.6869,
        20,
    ));

    expect(collect($results->items())->pluck('id')->all())->toBe($expectedIds)
        ->and(collect($nearby->items())->pluck('id')->all())->toBe($expectedIds)
        ->and(collect($nearbyQuery->items())->pluck('id')->all())->toBe($expectedIds);
});

test('typesense rehydration drops stale ids returned by the index', function () {
    $fresh = Event::factory()->create([
        'title' => 'Fresh Indexed Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $stalePrivate = Event::factory()->create([
        'title' => 'Stale Indexed Private Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(3),
    ]);
    $staleUnpublished = Event::factory()->create([
        'title' => 'Stale Indexed Unpublished Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(4),
    ]);
    $stalePrivate->updateQuietly(['visibility' => 'private']);
    $staleUnpublished->updateQuietly(['published_at' => null]);

    $engine = Mockery::mock(TypesenseEngine::class)->makePartial();
    $engine->shouldReceive('paginate')
        ->once()
        ->with(Mockery::type(Laravel\Scout\Builder::class), 20, 1)
        ->andReturn([
            'found' => 3,
            'hits' => [
                ['document' => ['id' => (string) $stalePrivate->getKey()]],
                ['document' => ['id' => (string) $fresh->getKey()]],
                ['document' => ['id' => (string) $staleUnpublished->getKey()]],
            ],
        ]);

    app(EngineManager::class)->extend('stale-typesense', fn () => $engine);
    config(['scout.driver' => 'stale-typesense', 'scout.queue' => false]);

    $discovery = app(TypesenseEventDiscovery::class);
    request()->query->set('page', '2');
    $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch('Stale Index', [], 20, 'time', page: 1);
    $results = $discovery->search($criteria);

    // Scout recomputes the paginator total through the query callback, so both
    // the hydrated payload and the total exclude stale current-state rows.
    expect(collect($results->items())->pluck('id')->all())->toBe([(string) $fresh->getKey()])
        ->and($results->total())->toBe(1);
});

test('event searchable array includes boolean facets matching postgres predicates', function () {
    $eventWithAll = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'is_muslim_only' => true,
        'event_url' => 'https://example.com/register',
        'live_url' => 'https://youtube.com/live/abc',
    ]);

    $eventWithoutLinks = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => null,
        'delivery_mode' => EventFormat::InPerson,
        'is_muslim_only' => false,
        'event_url' => null,
        'live_url' => null,
    ]);

    $withAllPayload = $eventWithAll->fresh()->toSearchableArray();
    $withoutLinksPayload = $eventWithoutLinks->fresh()->toSearchableArray();

    expect($withAllPayload)
        ->toHaveKey('is_muslim_only', true)
        ->toHaveKey('has_event_url', true)
        ->toHaveKey('has_live_url', true)
        ->toHaveKey('has_end_time', true)
        ->and($withoutLinksPayload)
        ->toHaveKey('is_muslim_only', false)
        ->toHaveKey('has_event_url', false)
        ->toHaveKey('has_live_url', false)
        ->toHaveKey('has_end_time', false);
});

test('typesense filters include timing_mode and expanded boolean facets', function () {
    $discovery = exposedTypesenseDiscovery();

    $filters = $discovery->exposedBuildTypesenseFilterParts([
        'timing_mode' => 'prayer_relative',
        'is_muslim_only' => '1',
        'has_event_url' => true,
        'has_live_url' => '0',
        'has_end_time' => false,
    ]);

    expect($filters)
        ->toContain('timing_mode:=prayer_relative')
        ->toContain('is_muslim_only:=true')
        ->toContain('has_event_url:=true')
        ->toContain('has_live_url:=false')
        ->toContain('has_end_time:=false');
});

test('structured criteria require database filtering even when typesense supports indexed facets', function () {
    $factory = new EventDiscoveryCriteriaFactory;
    $uuid = (string) Str::uuid();

    expect($factory->fromSearch(null, [
        'language_codes' => ['ms'],
        'timing_mode' => 'absolute',
        'is_muslim_only' => true,
        'has_event_url' => true,
        'has_live_url' => false,
        'has_end_time' => true,
    ], 20, 'time')->requiresDatabaseFiltering)->toBeTrue();

    foreach ([
        ['venue_id' => $uuid],
        ['reference_author_search' => 'Al-Nawawi'],
        ['prayer_time' => 'after_maghrib'],
        ['saved_event_ids' => [$uuid]],
        ['going_event_ids' => [$uuid]],
        ['person_in_charge_search' => 'Ahmad'],
        ['person_name_search' => 'Ustaz Ali'],
        ['starts_time_from' => '09:00'],
        ['starts_time_until' => '18:00'],
    ] as $databaseFilter) {
        expect($factory->fromSearch(null, $databaseFilter, 20, 'time')->requiresDatabaseFiltering)->toBeTrue();
    }
});

test('discovery criteria sanitize structured filters before either search engine executes', function () {
    $id = (string) Str::uuid();
    $factory = new EventDiscoveryCriteriaFactory;
    $criteria = $factory->fromSearch(null, [
        'moderator_ids' => [$id, $id, ['invalid'], 'invalid'],
        'imam_ids' => ['invalid', $id],
        'khatib_ids' => $id,
        'bilal_ids' => [123, $id],
        'language_codes' => ['ms', 'en-US', ['nested'], 'bad,value'],
        'event_format' => ['in_person', ['nested'], 'unknown'],
        'age_group' => ['adults', 'unknown'],
        'key_person_roles' => ['moderator', ['nested'], 'unknown'],
        'gender' => ['invalid'],
        'area_assignments' => ['administrative_district' => $id, 'bad:field' => $id],
    ], 20, 'time');

    expect($criteria->filters)
        ->toHaveKey('moderator_ids', [$id])
        ->toHaveKey('imam_ids', [$id])
        ->toHaveKey('khatib_ids', [$id])
        ->toHaveKey('bilal_ids', [$id])
        ->toHaveKey('language_codes', ['ms', 'en-US'])
        ->toHaveKey('event_format', ['in_person'])
        ->toHaveKey('age_group', ['adults'])
        ->toHaveKey('key_person_roles', ['moderator'])
        ->not->toHaveKey('gender')
        ->toHaveKey('area_assignments', ['administrative_district' => $id])
        ->and(exposedTypesenseDiscovery()->exposedBuildTypesenseFilterParts($criteria->filters))->toContain('moderator_ids:['.$id.']', 'imam_ids:['.$id.']', 'khatib_ids:['.$id.']', 'bilal_ids:['.$id.']', 'language_codes:[ms,en-US]', 'event_format:[in_person]', 'age_group:[adults]', 'key_person_roles:[moderator]', 'administrative_district:='.$id);
});

test('only unconstrained text relevance is a remote event discovery candidate', function () {
    $factory = new EventDiscoveryCriteriaFactory;

    expect($factory->fromSearch('tafsir', [], 20, 'relevance')->requiresDatabaseFiltering)->toBeFalse()
        ->and($factory->fromSearch('tafsir', [], 20, 'time')->requiresDatabaseFiltering)->toBeTrue()
        ->and($factory->fromSearch('tafsir', [], 20, 'popular')->requiresDatabaseFiltering)->toBeTrue()
        ->and($factory->fromSearch('tafsir', [], 20, 'relevance', 3.139, 101.6869, 15)->requiresDatabaseFiltering)->toBeTrue()
        ->and($factory->fromSearch('tafsir', ['time_scope' => 'past'], 20, 'relevance')->requiresDatabaseFiltering)->toBeTrue()
        ->and($factory->fromSearch(null, [], 20, 'relevance')->requiresDatabaseFiltering)->toBeTrue();
});

test('canonical event criteria enforce public search and pagination bounds', function () {
    $factory = new EventDiscoveryCriteriaFactory;
    $criteria = $factory->fromSearch('tafsir', [], 500, 'distance', 3.139, 101.6869, 5000, page: 0);

    expect($criteria->perPage)->toBe(50)
        ->and($criteria->page)->toBe(1)
        ->and($criteria->radiusKm)->toBe(1000.0)
        ->and(fn () => $factory->fromSearch(str_repeat('a', 256), [], 12, 'time'))->toThrow(ValidationException::class);
});

test('bounds selected facets without truncating internal matching ids', function () {
    $factory = new EventDiscoveryCriteriaFactory;
    $ids = array_map(static fn (): string => (string) Str::uuid(), range(1, 51));

    expect(fn () => $factory->fromSearch(null, ['person_ids' => $ids], 12, 'time'))->toThrow(ValidationException::class)
        ->and($factory->fromSearch(null, ['matching_event_id' => $ids], 12, 'time')->filters['matching_event_id'])->toBe($ids);
});
