<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Actions\CreateEventOccurrenceAction;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventCards;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\EntryPoints\Mcp\McpEventSearchService;
use App\Features\Events\Models\Event;
use App\Features\Events\Persistence\EventSearchCacheStore;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\PublicScheduleLeaf;
use App\Features\Institutions\Persistence\InstitutionSearchCacheStore;
use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Persistence\PersonSearchCacheStore;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Places\Models\Venue;
use App\Features\Places\Persistence\VenueSearchCacheStore;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Persistence\ReferenceSearchCacheStore;
use App\Features\SavedSearches\Api\SavedSearchSnapshot;
use App\Features\SavedSearches\Services\EventSavedSearchExecutor;
use App\Models\User;
use App\Platform\Location\VisitorCountryResolver;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Platform\Search\ScoutSearchEngineResolver;
use App\Platform\Search\SearchCircuitBreaker;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery\MockInterface;

beforeEach(function (): void {
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    Cache::flush();
    app(VisitorCountryResolver::class)->forget();
});

it('caches default majlis schedule page 1 and busts cleanly on occurrence mutation', function (): void {
    $this->freezeTime();

    $event = Event::factory()->create([
        'title' => 'Cached Default Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);

    $service = app(PublicScheduleDiscoveryService::class);
    $first = $service->search(null, [
        'search_include_institutions' => false,
        'search_include_persons' => false,
        'search_include_references' => false,
    ], 12, 'time');

    expect(collect($first->items())->map(fn (PublicScheduleLeaf $leaf): string => $leaf->title())->all())
        ->toContain('Cached Default Majlis');

    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $version = app(DiscoveryCache::class)->version($versionKey);
    $cacheKey = sprintf(
        'default_schedule_page:country:global:per:12:%s',
        $version,
    );

    expect(Cache::get($cacheKey))->toBeArray();

    // Mutate occurrence and verify RefreshOccurrenceDiscoveryAction busts cached page
    $secondEvent = Event::factory()->create([
        'title' => 'Newly Added Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $occurrence = $secondEvent->occurrences()->firstOrFail();
    $beforeMutation = app(DiscoveryCache::class)->version($versionKey);
    $occurrence->update(['title' => 'Updated Occurrence Title']);

    expect(app(DiscoveryCache::class)->version($versionKey))->not->toBe($beforeMutation);

    $refreshed = $service->search(null, [], 12, 'time');

    expect(collect($refreshed->items())->map(fn (PublicScheduleLeaf $leaf): string => $leaf->title())->all())
        ->toContain('Updated Occurrence Title');
});

it('does not read or populate global event discovery caches with an active owner', function (): void {
    $owner = User::factory()->create();
    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldNotReceive('remember');
    $store = new EventSearchCacheStore($cache);

    OwnerContext::withOwner($owner, function () use ($store): void {
        $rows = [['event_id' => 'event', 'occurrence_id' => 'occurrence']];

        expect($store->rememberDefaultSchedulePage('country:global:per:12', fn (): array => ['rows' => $rows, 'total' => 1, 'valid_until' => null]))
            ->toBe(['rows' => $rows, 'total' => 1, 'valid_until' => null])
            ->and($store->rememberHomepageFeatured(fn (): array => ['rows' => $rows, 'valid_until' => null]))
            ->toBe($rows);
    });
});

it('falls back to live schedule query when DiscoveryCache fails on default schedule page', function (): void {
    Event::factory()->create([
        'title' => 'Schedule Cache Fallback Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $cache = Mockery::mock(DiscoveryCache::class);
    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $cache->shouldReceive('version')->once()->with($versionKey)->andReturn('generation');
    $cache->shouldReceive('existingVersion')->once()->with($versionKey)->andReturn('generation');
    $cache->shouldReceive('remember')
        ->once()
        ->andThrow(new RuntimeException('cache unavailable'));
    app()->instance(DiscoveryCache::class, $cache);

    $page = app(PublicScheduleDiscoveryService::class)->search(null, [], 12, 'time');

    expect(collect($page->items())->map(fn (PublicScheduleLeaf $leaf): string => $leaf->title())->all())
        ->toContain('Schedule Cache Fallback Majlis');
});

it('bypasses schedule cache without repeating selection when generation initialization fails', function (): void {
    $event = Event::factory()->create([
        'title' => 'Schedule Generation Unavailable Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldReceive('version')->once()
        ->with((string) config('discovery.cache.versions.events_schedule'))
        ->andThrow(new RuntimeException('generation unavailable'));
    $cache->shouldNotReceive('remember');
    $cache->shouldNotReceive('existingVersion');
    app()->instance(DiscoveryCache::class, $cache);

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $page = app(PublicScheduleDiscoveryService::class)->search('Schedule Generation Unavailable Majlis', [], 12, 'time');
        $selections = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'from "event_occurrences" as "occ"') && str_contains($sql, 'as matching_total'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page->total())->toBe(1)
        ->and($page->items()[0]->eventId())->toBe((string) $event->getKey())
        ->and($selections)->toHaveCount(1);
});

it('propagates a schedule resolver failure without a second database selection', function (): void {
    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldReceive('version')->once()->with($versionKey)->andReturn('generation');
    $cache->shouldReceive('remember')->once()
        ->andReturnUsing(static fn (string $version, string $key, int $ttl, Closure $resolver): mixed => $resolver());
    $cache->shouldNotReceive('existingVersion');
    app()->instance(DiscoveryCache::class, $cache);

    $reads = Mockery::mock(EventScheduleReads::class);
    $reads->shouldReceive('paginatePublicScheduleOccurrences')->once()
        ->andThrow(new RuntimeException('schedule query failed'));
    app()->instance(EventScheduleReads::class, $reads);

    expect(fn () => app(PublicScheduleDiscoveryService::class)->search(null, [], 12, 'time'))
        ->toThrow(RuntimeException::class, 'schedule query failed');
});

it('reuses a successful schedule selection when cache publication fails', function (): void {
    $event = Event::factory()->create([
        'title' => 'Schedule Cache Publication Failure Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldReceive('version')->once()->with($versionKey)->andReturn('generation');
    $cache->shouldReceive('existingVersion')->once()->with($versionKey)->andReturn('generation');
    $cache->shouldReceive('remember')->once()
        ->andReturnUsing(static function (string $version, string $key, int $ttl, Closure $resolver): never {
            $resolver();

            throw new RuntimeException('cache publication failed');
        });
    app()->instance(DiscoveryCache::class, $cache);

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $page = app(PublicScheduleDiscoveryService::class)->search('Schedule Cache Publication Failure Majlis', [], 12, 'time');
        $selections = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'from "event_occurrences" as "occ"') && str_contains($sql, 'as matching_total'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page->total())->toBe(1)
        ->and($page->items()[0]->eventId())->toBe((string) $event->getKey())
        ->and($selections)->toHaveCount(1);
});

it('propagates a homepage featured resolver failure without a second database selection', function (): void {
    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldReceive('remember')->once()
        ->andReturnUsing(static fn (string $version, string $key, int $ttl, Closure $resolver): mixed => $resolver());
    app()->instance(DiscoveryCache::class, $cache);

    $reads = Mockery::mock(EventScheduleReads::class);
    $reads->shouldReceive('homepageFeaturedOccurrences')->once()->with(9)
        ->andThrow(new RuntimeException('homepage query failed'));
    app()->instance(EventScheduleReads::class, $reads);

    expect(fn () => app(PublicScheduleDiscoveryService::class)->homepageSelection(null))
        ->toThrow(RuntimeException::class, 'homepage query failed');
});

it('reuses a homepage featured selection after cache publication failure', function (): void {
    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldReceive('remember')->once()
        ->andReturnUsing(static function (string $version, string $key, int $ttl, Closure $resolver): never {
            $resolver();

            throw new RuntimeException('cache publication failed');
        });
    app()->instance(DiscoveryCache::class, $cache);

    $reads = Mockery::mock(EventScheduleReads::class);
    $reads->shouldReceive('homepageFeaturedOccurrences')->once()->with(9)
        ->andReturn(['rows' => [], 'valid_until' => null]);
    app()->instance(EventScheduleReads::class, $reads);

    expect(app(PublicScheduleDiscoveryService::class)->homepageSelection(null))->toBeEmpty();
});

it('caches homepageSelection featured occurrences and busts on occurrence mutation', function (): void {
    $event = Event::factory()->create([
        'title' => 'Featured Cached Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['is_featured' => true]);

    $service = app(PublicScheduleDiscoveryService::class);
    $first = $service->homepageSelection(null);

    expect($first->map(fn (PublicScheduleLeaf $leaf): string => $leaf->id())->all())
        ->toBe([(string) $occurrence->getKey()]);

    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $version = app(DiscoveryCache::class)->version($versionKey);

    expect(Cache::get("homepage_featured_occurrences:{$version}"))->toBeArray();

    // Feature another occurrence and bust via RefreshOccurrenceDiscoveryAction
    $second = Event::factory()->create([
        'title' => 'Second Featured Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $secondOccurrence = $second->occurrences()->firstOrFail();
    $beforeMutation = app(DiscoveryCache::class)->version($versionKey);
    $secondOccurrence->update(['is_featured' => true]);

    expect(app(DiscoveryCache::class)->version($versionKey))->not->toBe($beforeMutation);

    $afterBust = $service->homepageSelection(null);

    expect($afterBust->map(fn (PublicScheduleLeaf $leaf): string => $leaf->id())->all())
        ->toBe([(string) $secondOccurrence->getKey(), (string) $occurrence->getKey()]);
});

it('expires featured occurrence selections at their first effective end before the cache TTL', function (): void {
    $this->freezeTime();
    config()->set('discovery.cache.ttls.homepage_featured', 120);

    $event = Event::factory()->create([
        'title' => 'Soon Ending Featured Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addSeconds(30),
    ]);
    $occurrence = $event->occurrences()->firstOrFail();
    $occurrence->update(['is_featured' => true]);

    $service = app(PublicScheduleDiscoveryService::class);
    $version = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.events_schedule'));
    $cacheKey = "homepage_featured_occurrences:{$version}";

    expect($service->homepageSelection(null)->map(fn (PublicScheduleLeaf $leaf): string => $leaf->id())->all())
        ->toContain((string) $occurrence->getKey())
        ->and(Cache::get($cacheKey)['valid_until'])->toBe(now()->addSeconds(30)->getTimestamp());

    $this->travel(31)->seconds();

    expect($service->homepageSelection(null)->map(fn (PublicScheduleLeaf $leaf): string => $leaf->id())->all())
        ->not->toContain((string) $occurrence->getKey());
});

it('preserves text query alongside geo coordinates across SearchController, EventSavedSearchExecutor, and McpEventSearchService', function (): void {
    config()->set('scout.driver', 'database');

    $venue = Venue::factory()->create(['status' => 'verified']);
    syncPrimaryAddressForTest($venue, [
        'latitude' => 3.1390,
        'longitude' => 101.6869,
    ]);

    $matching = Event::factory()->for($venue)->create([
        'title' => 'Kuliah Tafsir Nearby',
        'delivery_mode' => EventFormat::InPerson->value,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $otherNearby = Event::factory()->for($venue)->create([
        'title' => 'Kuliah Fiqh Nearby',
        'delivery_mode' => EventFormat::InPerson->value,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    // 1. SearchController
    $httpResponse = $this->getJson('/api/v1/search?search=Tafsir&lat=3.1390&lng=101.6869&radius_km=15')
        ->assertOk();
    $httpTitles = collect($httpResponse->json('data.events.items'))->pluck('title')->all();

    expect($httpTitles)->toContain('Kuliah Tafsir Nearby')
        ->not->toContain('Kuliah Fiqh Nearby');

    // 2. EventSavedSearchExecutor
    $user = User::factory()->create();
    $snapshot = new SavedSearchSnapshot(
        id: (string) Str::uuid(),
        userType: $user->getMorphClass(),
        userId: (string) $user->getKey(),
        name: 'Geo Tafsir',
        query: 'Tafsir',
        filters: [],
        notify: null,
        lat: 3.1390,
        lng: 101.6869,
        radiusKm: 15,
        createdAt: CarbonImmutable::now(),
    );
    $savedSearchResult = app(EventSavedSearchExecutor::class)->execute($snapshot);
    $savedSearchIds = collect($savedSearchResult->items)->pluck('id')->all();

    expect($savedSearchIds)->toContain((string) $matching->getKey())
        ->not->toContain((string) $otherNearby->getKey());

    // 3. McpEventSearchService
    $mcpResult = app(McpEventSearchService::class)->search([
        'query' => 'Tafsir',
        'lat' => 3.1390,
        'lng' => 101.6869,
        'radius_km' => 15,
    ]);
    $mcpIds = collect($mcpResult['data'])->pluck('id')->all();

    expect($mcpIds)->toContain((string) $matching->getKey())
        ->not->toContain((string) $otherNearby->getKey());
});

it('executes zero EventCards::forIds hydration during PublicScheduleDiscoveryService fuzzy and geo searches', function (): void {
    config()->set('scout.driver', 'database');

    $venue = Venue::factory()->create(['status' => 'verified']);
    syncPrimaryAddressForTest($venue, [
        'latitude' => 3.1390,
        'longitude' => 101.6869,
    ]);

    Event::factory()->for($venue)->create([
        'title' => 'Majlis Melawati Perdana',
        'delivery_mode' => EventFormat::InPerson->value,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);

    $this->mock(EventCards::class, function (MockInterface $mock): void {
        $mock->shouldNotReceive('forIds');
    });

    $service = app(PublicScheduleDiscoveryService::class);

    $fuzzy = $service->search(query: 'Melawti');
    expect(collect($fuzzy->items())->map(fn (PublicScheduleLeaf $leaf): string => $leaf->title())->all())
        ->toContain('Majlis Melawati Perdana');

    $geo = $service->search(
        query: 'Melawati',
        latitude: 3.1390,
        longitude: 101.6869,
        radiusKm: 15,
    );
    expect(collect($geo->items())->map(fn (PublicScheduleLeaf $leaf): string => $leaf->title())->all())
        ->toContain('Majlis Melawati Perdana');
});

it('paginates timing_mode and prayer_time filters in SQL respecting occurrence-level overrides and Tarawih isolation', function (): void {
    // Event 1: event-level Selepas Maghrib; Occurrence 1 inherits Maghrib, Occurrence 2 overrides with absolute mode
    $parentEvent = Event::factory()->create([
        'title' => 'Parent Prayer Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'delivery_mode' => EventFormat::InPerson->value,
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => PrayerReference::Maghrib,
        'prayer_offset' => PrayerOffset::Immediately,
        'prayer_display_text' => 'Selepas Maghrib',
    ]);
    $inheritedOcc = $parentEvent->occurrences()->firstOrFail();
    $inheritedOcc->update(['title' => 'Inherited Maghrib Occ']);

    $overriddenOcc = app(CreateEventOccurrenceAction::class)->handle($parentEvent, [
        'title' => 'Overridden Absolute Occ',
        'slug' => 'overridden-absolute-occ',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHour(),
        'status' => 'published',
        'visibility' => 'public',
    ]);
    EventTimeExpression::query()->create([
        'event_id' => $parentEvent->getKey(),
        'event_occurrence_id' => $overriddenOcc->getKey(),
        'time_mode' => 'absolute',
        'anchor_type' => null,
        'anchor_code' => null,
        'relation' => null,
        'display_label' => '21:00',
    ]);

    // Event 2: Tarawih (null anchor_code, label-only) vs Event 3: Isyak (anchor_code = isha)
    $tarawihEvent = Event::factory()->create([
        'title' => 'Tarawih SQL Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(4),
        'ends_at' => now()->addDays(4)->addHour(),
        'delivery_mode' => EventFormat::InPerson->value,
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => null,
        'prayer_offset' => PrayerOffset::After60,
        'prayer_display_text' => 'Selepas Tarawih',
    ]);
    $tarawihOcc = $tarawihEvent->occurrences()->firstOrFail();

    $isyakEvent = Event::factory()->create([
        'title' => 'Isyak SQL Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(5),
        'ends_at' => now()->addDays(5)->addHour(),
        'delivery_mode' => EventFormat::InPerson->value,
        'timing_mode' => TimingMode::PrayerRelative,
        'prayer_reference' => PrayerReference::Isha,
        'prayer_offset' => PrayerOffset::Immediately,
        'prayer_display_text' => 'Selepas Isyak',
    ]);
    $isyakOcc = $isyakEvent->occurrences()->firstOrFail();

    $postgres = app(PostgresEventDiscovery::class);

    $prayerRelativeIds = collect($postgres->paginatePublicScheduleOccurrences(null, ['timing_mode' => TimingMode::PrayerRelative->value], 1, 20)['rows'])
        ->pluck('occurrence_id')
        ->all();
    expect($prayerRelativeIds)
        ->toContain((string) $inheritedOcc->getKey(), (string) $tarawihOcc->getKey(), (string) $isyakOcc->getKey())
        ->not->toContain((string) $overriddenOcc->getKey());

    $absoluteIds = collect($postgres->paginatePublicScheduleOccurrences(null, ['timing_mode' => TimingMode::Absolute->value], 1, 20)['rows'])
        ->pluck('occurrence_id')
        ->all();
    expect($absoluteIds)
        ->toContain((string) $overriddenOcc->getKey())
        ->not->toContain((string) $inheritedOcc->getKey(), (string) $tarawihOcc->getKey(), (string) $isyakOcc->getKey());

    $tarawihIds = collect($postgres->paginatePublicScheduleOccurrences(null, ['prayer_time' => EventPrayerTime::SelepasTarawih->value], 1, 20)['rows'])
        ->pluck('occurrence_id')
        ->all();
    expect($tarawihIds)->toBe([(string) $tarawihOcc->getKey()]);

    $isyakIds = collect($postgres->paginatePublicScheduleOccurrences(null, ['prayer_time' => EventPrayerTime::SelepasIsyak->value], 1, 20)['rows'])
        ->pluck('occurrence_id')
        ->all();
    expect($isyakIds)->toBe([(string) $isyakOcc->getKey()]);

    $maghribFreeTextIds = collect($postgres->paginatePublicScheduleOccurrences(null, ['prayer_time' => 'Selepas Maghrib'], 1, 20)['rows'])
        ->pluck('occurrence_id')
        ->all();
    expect($maghribFreeTextIds)->toBe([(string) $inheritedOcc->getKey()]);
});

it('skips local DB scan in PersonSearchService::publicSearchIds when Typesense returns hits', function (): void {
    $person = Person::factory()->create([
        'name' => 'Ustaz Typesense Hit',
        'status' => 'verified',
    ]);

    config()->set('scout.driver', 'typesense');
    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $service = new class(app(PersonWorkflow::class), app(PersonSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class), (string) $person->getKey()) extends PersonSearchService
    {
        public function __construct(
            PersonWorkflow $personWorkflow,
            PersonSearchCache $personSearchCache,
            SearchEngineResolver $engineResolver,
            ScoutRawHitExtractor $hitExtractor,
            DatabaseFuzzyMatcher $fuzzyMatcher,
            private readonly string $hitId,
        ) {
            parent::__construct($personWorkflow, $personSearchCache, $engineResolver, $hitExtractor, $fuzzyMatcher);
        }

        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            return [$this->hitId];
        }
    };

    $queries = [];
    DB::listen(static function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $ids = $service->publicSearchIds('Ustaz Typesense');

    expect($ids)->toBe([(string) $person->getKey()])
        ->and(collect($queries)->filter(static fn (string $sql): bool => str_contains($sql, 'person_search_terms') || str_contains($sql, '"persons"'))->all())
        ->toBeEmpty();
});

it('normalizes area assignments and scalar filters consistently in discovery criteria', function (): void {
    $id = (string) Str::uuid();
    $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, [
        'area_assignments' => ['district' => $id, '' => $id, '  ' => $id, 'invalid' => ['nested'], 0 => $id],
        'person_ids' => [$id, $id, 'invalid'],
        'person_name_search' => ['invalid'],
        'person_in_charge_search' => true,
        'starts_time_from' => ['invalid'],
    ], 20, 'relevance', page: 1);

    expect($criteria->areaAssignments)->toBe(['district' => $id])
        ->and($criteria->relationFilters['area_assignments'])->toBe($criteria->areaAssignments)
        ->and($criteria->filters['person_ids'])->toBe([$id])
        ->and(array_intersect(['person_name_search', 'person_in_charge_search', 'starts_time_from'], array_keys($criteria->filters)))->toBeEmpty();
});

it('bypasses shared directory search caches for active owners and long queries', function (): void {
    $owner = User::factory()->create();
    $cache = Mockery::mock(DiscoveryCache::class);
    $cache->shouldNotReceive('remember');

    $stores = [
        new InstitutionSearchCacheStore($cache),
        new PersonSearchCacheStore($cache),
        new ReferenceSearchCacheStore($cache),
        new VenueSearchCacheStore($cache),
    ];

    OwnerContext::withOwner($owner, function () use ($stores): void {
        foreach ($stores as $store) {
            expect($store->rememberPublicSearchIds('same query', fn (): array => ['owner-direct']))->toBe(['owner-direct'])
                ->and($store->rememberPublicFuzzySearchIds('same query', fn (): array => ['owner-fuzzy']))->toBe(['owner-fuzzy']);
        }
    });

    $prefix = str_repeat('a', 200);

    foreach ($stores as $store) {
        expect($store->rememberPublicSearchIds($prefix.'x', fn (): array => ['first']))->toBe(['first'])
            ->and($store->rememberPublicSearchIds($prefix.'y', fn (): array => ['second']))->toBe(['second'])
            ->and($store->rememberPublicFuzzySearchIds($prefix.'x', fn (): array => ['third']))->toBe(['third'])
            ->and($store->rememberPublicFuzzySearchIds($prefix.'y', fn (): array => ['fourth']))->toBe(['fourth']);
    }
});

it('does not consult remote search health for an active owner', function (): void {
    $owner = User::factory()->create();
    $health = Mockery::mock(SearchHealthCheck::class);
    $health->shouldNotReceive('isAvailable');
    $resolver = new ScoutSearchEngineResolver($health, app(SearchCircuitBreaker::class));

    OwnerContext::withOwner($owner, function () use ($resolver): void {
        foreach (['typesense', 'meilisearch', 'algolia'] as $driver) {
            config()->set('discovery.search.driver', $driver);

            expect($resolver->isRemoteEngineAvailable())->toBeFalse();
        }
    });
});

it('expires a cached default schedule total at the earliest off-page occurrence end', function (): void {
    $this->freezeTime();
    $event = Event::factory()->create([
        'title' => 'Long Ongoing Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addHour(),
    ]);

    Event::factory()->create([
        'title' => 'Short Ongoing Majlis',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->subMinutes(10),
        'ends_at' => now()->addSeconds(5),
    ]);

    $service = app(PublicScheduleDiscoveryService::class);
    $first = $service->search(null, [], 1, 'time');

    expect($first->total())->toBe(2)
        ->and($first->items()[0]->id())->toBe((string) $event->occurrences()->firstOrFail()->getKey());

    $this->travel(6)->seconds();

    $second = $service->search(null, [], 1, 'time');

    expect($second->total())->toBe(1)
        ->and($second->items()[0]->id())->toBe((string) $event->occurrences()->firstOrFail()->getKey());
});
