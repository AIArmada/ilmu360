<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Actions\SavePrimaryAddressAction;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Catalog\Actions\CreateEventSessionAction;
use AIArmada\Events\Features\Catalog\Actions\SyncEventInvolvementsAction;
use AIArmada\Events\Features\Catalog\Actions\UpdateEventOccurrenceAction;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Actions\Lifecycle\ApplyEventLifecycleEffectsAction;
use App\Features\Events\Api\EventAuthoring;
use App\Features\Events\Api\EventSearchCache;
use App\Features\Events\Api\ShareCardWarmScheduler;
use App\Features\Events\Models\Event;
use App\Features\Events\Services\PackageEventChangeGuard;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Institutions\Actions\SyncInstitutionNamesAction;
use App\Features\Institutions\Api\InstitutionListingCacheVersion;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Features\Persons\Actions\ChangePersonStatusAction;
use App\Features\Persons\Actions\SyncPersonNamesAction;
use App\Features\Persons\Actions\VerifyPendingPersonsAction;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\Persons\Models\Person;
use App\Features\Places\Api\VenueWorkflow;
use App\Features\Places\Models\Venue;
use App\Features\References\Api\ReferenceListingCacheVersion;
use App\Features\References\Api\ReferenceWorkflow;
use App\Features\References\Models\Reference;
use App\Features\SlugRedirects\Api\SlugRedirectCommands;
use App\Platform\Language\Models\Language;
use App\Platform\Search\DirectoryPageQuery;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\SearchHealthCheck;
use App\Shared\Contracts\SearchHealthProbe;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Cache::flush();
});

it('never shares request-specific catalog response envelopes', function (): void {
    $country = ensureTestMalaysiaCountry();
    $state = State::query()->create([
        'country_id' => $country->getKey(),
        'name' => 'Catalog Cache Test State',
        'code' => 'CCT',
    ]);
    City::query()->create([
        'country_id' => $country->getKey(),
        'state_id' => $state->getKey(),
        'name' => 'Catalog Cache Test City',
    ]);
    Language::query()->firstOrCreate(
        ['code' => 'ms'],
        ['name' => 'Malay', 'native' => 'Bahasa Melayu', 'dir' => 'ltr'],
    );
    submitEventTerm('domain');
    $geo = createTestPackageGeography('Selangor Cache', 'Petaling Cache', 'Subang Cache', country: $country);

    $urls = [
        route('api.client.catalogs.countries'),
        route('api.client.catalogs.states', ['country_id' => $country->getKey()]),
        route('api.client.catalogs.cities', ['state_id' => $state->getKey()]),
        route('api.client.catalogs.administrative-districts', ['state_id' => $geo['state']->getKey()]),
        route('api.client.catalogs.administrative-subdivisions', ['administrative_district' => $geo['district']->getKey()]),
        route('api.client.catalogs.languages'),
        route('api.client.catalogs.donation-banks', ['country_id' => $country->getKey()]),
        route('api.client.catalogs.taxonomy-terms', ['type' => 'domain']),
    ];

    foreach ($urls as $url) {
        $first = $this->withHeader('X-Request-ID', 'catalog-first')->getJson($url)->assertOk();
        $second = $this->withHeaders([
            'X-Request-ID' => 'catalog-second',
            'If-None-Match' => '*',
        ])->getJson($url)->assertOk();

        expect($first->headers->get('ETag'))->toBeNull()
            ->and($second->headers->get('ETag'))->toBeNull()
            ->and((string) $first->headers->get('Cache-Control'))->toContain('no-store', 'private')
            ->and($first->json('meta.request_id'))->toBe('catalog-first')
            ->and($second->json('meta.request_id'))->toBe('catalog-second')
            ->and($second->json('data'))->toBe($first->json('data'));
    }
});

it('emits meta.cache.version on ReferenceDirectoryController and bumps it on reference sync effects', function (): void {
    $reference = Reference::factory()->create(['status' => 'verified', 'parent_id' => null]);

    $first = $this->getJson(route('api.client.references.index'))->assertOk();
    $versionBefore = $first->json('meta.cache.version');

    expect($versionBefore)->toBeString()->not->toBeEmpty()
        ->and($versionBefore)->toBe(app(ReferenceListingCacheVersion::class)->current()['version']);

    $reference->title = 'Updated Reference '.Str::random(6);
    $reference->save();

    $second = $this->getJson(route('api.client.references.index'))->assertOk();
    $versionAfter = $second->json('meta.cache.version');

    expect($versionAfter)->not->toBe($versionBefore);
});

it('busts discovery cache scopes and reports status via artisan commands', function (): void {
    $cache = app(DiscoveryCache::class);
    $eventsBefore = $cache->version((string) config('discovery.cache.versions.events_schedule'));
    $personsBefore = $cache->version((string) config('discovery.cache.versions.persons_search'));

    $this->artisan('discovery:cache-bust', ['--scope' => 'events'])
        ->assertSuccessful();

    expect($cache->version((string) config('discovery.cache.versions.events_schedule')))->not->toBe($eventsBefore)
        ->and($cache->version((string) config('discovery.cache.versions.persons_search')))->toBe($personsBefore);

    config()->set('discovery.search.driver');
    config()->set('scout.driver', 'typesense');
    config()->set('scout.typesense.client-settings', ['api_key' => 'test', 'nodes' => [['host' => 'typesense.test']]]);
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    $this->artisan('discovery:refresh-search-health')->assertSuccessful();
    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();
    $this->artisan('discovery:cache-bust', ['--scope' => 'health'])
        ->assertSuccessful();
    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();

    $venuesBefore = $cache->version((string) config('discovery.cache.versions.venues_search'));
    $this->artisan('discovery:cache-bust', ['--scope' => 'venues'])
        ->assertSuccessful();
    expect($cache->version((string) config('discovery.cache.versions.venues_search')))->not->toBe($venuesBefore);

    $this->artisan('discovery:cache-bust', ['--scope' => 'all'])
        ->assertSuccessful();
    expect($cache->version((string) config('discovery.cache.versions.persons_search')))->not->toBe($personsBefore);

    $this->artisan('discovery:cache-bust', ['--scope' => 'invalid-scope'])
        ->assertFailed();

    $this->artisan('discovery:cache-status')
        ->expectsOutputToContain('discovery:v:events:schedule')
        ->assertSuccessful();
});

it('selectively bumps persons_featured only when featured-relevant attributes change', function (): void {
    $cache = app(DiscoveryCache::class);
    $featuredKey = (string) config('discovery.cache.versions.persons_featured');

    $person = Person::factory()->create([
        'status' => 'verified',
        'is_featured' => true,
        'bio' => 'Initial bio',
    ]);

    $versionAfterCreate = $cache->version($featuredKey);

    $person->update(['bio' => 'Unrelated bio update']);
    expect($cache->version($featuredKey))->toBe($versionAfterCreate);

    $person->update(['is_featured' => false]);
    $versionAfterFeatureChange = $cache->version($featuredKey);
    expect($versionAfterFeatureChange)->not->toBe($versionAfterCreate);

    $person->delete();
    expect($cache->version($featuredKey))->not->toBe($versionAfterFeatureChange);
});

it('skips public listing and homepage stats invalidation when updating a non-public event', function (): void {
    $invalidator = Mockery::mock(PublicListingsCacheInvalidator::class);
    $invalidator->shouldNotReceive('bustHomepageStats');
    $invalidator->shouldNotReceive('bustMajlisListing');

    $action = new ApplyEventLifecycleEffectsAction(
        eventAuthoring: app(EventAuthoring::class),
        slugRedirectRecorder: app(AIArmada\CommerceSupport\Contracts\SlugRedirectRecorder::class),
        slugRedirectCommands: app(SlugRedirectCommands::class),
        institutionCacheVersion: app(InstitutionListingCacheVersion::class),
        personCacheVersion: app(PersonListingCacheVersion::class),
        publicListingsCache: $invalidator,
        shareCards: app(ShareCardWarmScheduler::class),
    );

    $draftEvent = Event::factory()->create([
        'status' => 'draft',
        'visibility' => EventVisibility::Public,
        'published_at' => null,
    ]);

    $draftEvent->update(['description' => 'Draft description update']);
    $action->scheduleListingInvalidation($draftEvent, includePrevious: true);

    $publicInvalidator = Mockery::mock(PublicListingsCacheInvalidator::class);
    $publicInvalidator->shouldReceive('bustHomepageStats')->once();
    $publicInvalidator->shouldReceive('bustMajlisListing')->once();

    $publicAction = new ApplyEventLifecycleEffectsAction(
        eventAuthoring: app(EventAuthoring::class),
        slugRedirectRecorder: app(AIArmada\CommerceSupport\Contracts\SlugRedirectRecorder::class),
        slugRedirectCommands: app(SlugRedirectCommands::class),
        institutionCacheVersion: app(InstitutionListingCacheVersion::class),
        personCacheVersion: app(PersonListingCacheVersion::class),
        publicListingsCache: $publicInvalidator,
        shareCards: app(ShareCardWarmScheduler::class),
    );

    $publicEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
    ]);

    $publicEvent->update(['description' => 'Public description update']);
    $publicAction->scheduleListingInvalidation($publicEvent, includePrevious: true);
});

it('keeps event listing revisions in the PostgreSQL transaction and bypasses shared cache fills', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $key = 'test:discovery:transaction:'.Str::uuid();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
    ]);
    $initial = $cache->version($versionKey);
    Cache::store('array')->put($key.':'.$initial, 'committed', 60);

    DB::beginTransaction();

    try {
        $event->update(['title' => 'Uncommitted event title']);
        $changed = $cache->version($versionKey);

        expect($changed)->not->toBe($initial)
            ->and($cache->remember($versionKey, $key, 60, static fn (): string => 'uncommitted'))->toBe('uncommitted')
            ->and(Cache::store('array')->has($key.':'.$changed))->toBeFalse();
    } finally {
        DB::rollBack();
    }

    expect($cache->version($versionKey))->toBe($initial)
        ->and(Cache::store('array')->get($key.':'.$initial))->toBe('committed');
});

it('invalidates author-dependent reference generations in the writer transaction and rolls them back', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $author = Person::factory()->create(['status' => 'verified']);
    Reference::factory()->withAuthors([(string) $author->getKey()])->create(['status' => 'verified']);
    $searchKey = (string) config('discovery.cache.versions.references_search');
    $listingKey = (string) config('discovery.cache.versions.references_listing');
    $searchBefore = $cache->version($searchKey);
    $listingBefore = $cache->version($listingKey);

    DB::beginTransaction();

    try {
        $author->update(['status' => 'rejected']);

        expect($cache->version($searchKey))->not->toBe($searchBefore)
            ->and($cache->version($listingKey))->not->toBe($listingBefore);
    } finally {
        DB::rollBack();
    }

    expect($cache->version($searchKey))->toBe($searchBefore)
        ->and($cache->version($listingKey))->toBe($listingBefore);
});

it('invalidates reference generations through canonical single and bulk person status writers', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $author = Person::factory()->create(['status' => 'verified']);
    Reference::factory()->withAuthors([(string) $author->getKey()])->create(['status' => 'verified']);
    $authorId = (string) $author->getKey();
    $searchKey = (string) config('discovery.cache.versions.references_search');
    $listingKey = (string) config('discovery.cache.versions.references_listing');
    $searchBefore = $cache->version($searchKey);
    $listingBefore = $cache->version($listingKey);

    DB::beginTransaction();

    try {
        app(ChangePersonStatusAction::class)->handle($authorId, 'pending');
        $searchAfter = $cache->version($searchKey);
        $listingAfter = $cache->version($listingKey);

        expect($searchAfter)->not->toBe($searchBefore)
            ->and($listingAfter)->not->toBe($listingBefore);

        app(VerifyPendingPersonsAction::class)->handle([$authorId]);

        expect($cache->version($searchKey))->not->toBe($searchAfter)
            ->and($cache->version($listingKey))->not->toBe($listingAfter);
    } finally {
        DB::rollBack();
    }

    expect($cache->version($searchKey))->toBe($searchBefore)
        ->and($cache->version($listingKey))->toBe($listingBefore);
});

it('invalidates institution nickname search and listing generations inside canonical name replacement including clearing all names', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.search.driver', 'database');
    $cache = app(DiscoveryCache::class);
    $institution = Institution::factory()->create(['name' => 'Canonical Institution', 'status' => 'verified']);
    $writer = app(SyncInstitutionNamesAction::class);
    $search = app(InstitutionSearchService::class);
    $searchKey = (string) config('discovery.cache.versions.institutions_search');
    $listingKey = (string) config('discovery.cache.versions.institutions_listing');
    $eventsKey = (string) config('discovery.cache.versions.events_schedule');
    $initial = [$cache->version($searchKey), $cache->version($listingKey), $cache->version($eventsKey)];

    DB::beginTransaction();

    try {
        $writer->handle($institution, [['full_name' => 'Quthub Alias Fixture']]);
        $added = [$cache->version($searchKey), $cache->version($listingKey), $cache->version($eventsKey)];

        foreach ($added as $index => $version) {
            expect($version)->not->toBe($initial[$index]);
        }

        expect($search->publicSearchIds('Quthub Alias Fixture'))->toContain((string) $institution->getKey());

        $writer->handle($institution, []);

        foreach ([$searchKey, $listingKey, $eventsKey] as $index => $key) {
            expect($cache->version($key))->not->toBe($added[$index]);
        }

        expect($search->publicSearchIds('Quthub Alias Fixture'))->toBeEmpty();
    } finally {
        DB::rollBack();
    }

    expect([$cache->version($searchKey), $cache->version($listingKey), $cache->version($eventsKey)])->toBe($initial);
});

it('invalidates discovery generations atomically when the canonical bulk contributor writer changes authors', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $reference = Reference::factory()->create(['status' => 'verified']);
    $author = Person::factory()->create(['status' => 'verified']);
    $workflow = app(ReferenceWorkflow::class);
    $keys = [
        (string) config('discovery.cache.versions.references_search'),
        (string) config('discovery.cache.versions.references_listing'),
        (string) config('discovery.cache.versions.events_schedule'),
    ];
    $initial = array_map($cache->version(...), $keys);

    DB::beginTransaction();

    try {
        $workflow->syncContributors((string) $reference->getKey(), [(string) $author->getKey()]);
        $added = array_map($cache->version(...), $keys);

        foreach ($added as $index => $version) {
            expect($version)->not->toBe($initial[$index]);
        }

        $workflow->syncContributors((string) $reference->getKey(), [(string) $author->getKey()]);
        expect(array_map($cache->version(...), $keys))->toBe($added);

        $workflow->clearContributors((string) $reference->getKey());

        foreach ($keys as $index => $key) {
            expect($cache->version($key))->not->toBe($added[$index]);
        }

        expect($reference->fresh()->authorIdsValue())->toBeEmpty();
    } finally {
        DB::rollBack();
    }

    expect(array_map($cache->version(...), $keys))->toBe($initial);
});

it('invalidates reference status and deletion within the database transaction rather than after commit', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $reference = Reference::factory()->create(['status' => 'verified']);
    $id = (string) $reference->getKey();
    $keys = [
        (string) config('discovery.cache.versions.references_search'),
        (string) config('discovery.cache.versions.references_listing'),
        (string) config('discovery.cache.versions.events_schedule'),
    ];
    $initial = array_map($cache->version(...), $keys);

    DB::beginTransaction();

    try {
        $reference->update(['status' => 'rejected']);
        $revoked = array_map($cache->version(...), $keys);

        foreach ($keys as $index => $key) {
            expect($revoked[$index])->not->toBe($initial[$index]);
        }

        Reference::deleting(function (Reference $record) use ($id, $cache, $keys, $revoked): void {
            if ((string) $record->getKey() === $id) {
                expect(array_map($cache->version(...), $keys))->toBe($revoked);
            }
        });

        $reference->delete();

        expect(Reference::query()->whereKey($id)->exists())->toBeFalse();

        foreach ($keys as $index => $key) {
            expect($cache->version($key))->not->toBe($revoked[$index]);
        }
    } finally {
        DB::rollBack();
    }

    expect(array_map($cache->version(...), $keys))->toBe($initial)
        ->and(Reference::query()->active()->whereKey($id)->exists())->toBeTrue();
});

it('rolls back native reference deletion when transactional discovery invalidation fails', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $reference = Reference::factory()->create(['status' => 'verified']);
    $key = (string) config('discovery.cache.versions.references_search');
    $initial = $cache->version($key);
    $listing = Mockery::mock(ReferenceListingCacheVersion::class);
    $listing->shouldReceive('bump')->once()->andThrow(new RuntimeException('discovery invalidation failed'));
    app()->instance(ReferenceListingCacheVersion::class, $listing);

    expect(fn () => $reference->delete())->toThrow(RuntimeException::class, 'discovery invalidation failed')
        ->and($reference->exists)->toBeTrue()
        ->and(Reference::query()->whereKey($reference->getKey())->exists())->toBeTrue()
        ->and($cache->version($key))->toBe($initial);
});

it('invalidates public schedule generations inside package involvement and schedule mutations', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $this->seed(EventRoleSeeder::class);
    $cache = app(DiscoveryCache::class);
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $person = Person::factory()->create(['status' => 'verified']);
    $occurrence = $event->occurrences()->firstOrFail();
    $keys = [
        (string) config('discovery.cache.versions.events_schedule'),
        (string) config('discovery.cache.versions.persons_listing'),
        (string) config('discovery.cache.versions.institutions_listing'),
        (string) config('discovery.cache.versions.references_listing'),
    ];
    $initial = array_map($cache->version(...), $keys);

    DB::beginTransaction();

    try {
        $writer = app(SyncEventInvolvementsAction::class);
        $writer->handle($event, [[
            'role_code' => 'speaker',
            'involveable_type' => 'person',
            'involveable_id' => (string) $person->getKey(),
            'visibility' => 'public',
            'status' => 'active',
        ]], ['speaker']);

        $added = array_map($cache->version(...), $keys);

        expect($added[0])->not->toBe($initial[0])
            ->and($added[1])->not->toBe($initial[1]);

        $writer->handle($event, [], ['speaker']);

        $cleared = array_map($cache->version(...), $keys);

        expect($cleared[0])->not->toBe($added[0])
            ->and($cleared[1])->not->toBe($added[1]);

        app(CreateEventSessionAction::class)->handle($occurrence, [
            'title' => 'Transactional Session',
            'starts_at' => now()->addDay()->addMinutes(15),
            'status' => 'published',
            'visibility' => 'public',
        ]);

        $session = array_map($cache->version(...), $keys);

        foreach ($keys as $index => $key) {
            expect($session[$index])->not->toBe($cleared[$index]);
        }

        app(PackageEventChangeGuard::class)->duringReviewedChange(
            $event->fresh() ?? $event,
            fn () => app(UpdateEventOccurrenceAction::class)->handle($occurrence, ['capacity' => 40]),
        );

        foreach ($keys as $index => $key) {
            expect($cache->version($key))->not->toBe($session[$index]);
        }
    } finally {
        DB::rollBack();
    }

    expect(array_map($cache->version(...), $keys))->toBe($initial);
});

it('updates local person search terms and discovery generations with canonical alias and status writers', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $person = Person::factory()->create(['name' => 'Directory Person', 'status' => 'verified']);
    $keys = [
        (string) config('discovery.cache.versions.persons_search'),
        (string) config('discovery.cache.versions.persons_listing'),
        (string) config('discovery.cache.versions.events_schedule'),
    ];
    $initial = array_map($cache->version(...), $keys);
    $hasAlias = fn (): bool => DB::table('person_search_terms')
        ->where('person_id', $person->getKey())->where('term', 'quthub')->exists();

    DB::beginTransaction();

    try {
        $writer = app(SyncPersonNamesAction::class);
        $writer->handle($person, [['full_name' => 'Quthub Alias']]);
        $added = array_map($cache->version(...), $keys);

        expect($hasAlias())->toBeTrue();

        foreach ($keys as $index => $key) {
            expect($added[$index])->not->toBe($initial[$index]);
        }

        $writer->handle($person, []);
        $cleared = array_map($cache->version(...), $keys);

        expect($hasAlias())->toBeFalse();

        foreach ($keys as $index => $key) {
            expect($cleared[$index])->not->toBe($added[$index]);
        }

        app(ChangePersonStatusAction::class)->handle((string) $person->getKey(), 'rejected');

        foreach ($keys as $index => $key) {
            expect($cache->version($key))->not->toBe($cleared[$index]);
        }
    } finally {
        DB::rollBack();
    }

    expect($hasAlias())->toBeFalse()
        ->and(array_map($cache->version(...), $keys))->toBe($initial);
});

it('invalidates reference search when a public author is renamed or rejected and rolls back both changes', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $person = Person::factory()->create(['name' => 'Author Generation Original', 'status' => 'verified']);
    $key = (string) config('discovery.cache.versions.references_search');
    $initial = $cache->version($key);

    DB::beginTransaction();

    try {
        $person->update(['name' => 'Author Generation Changed']);
        $renamed = $cache->version($key);

        expect($renamed)->not->toBe($initial);

        app(ChangePersonStatusAction::class)->handle((string) $person->getKey(), 'rejected');

        expect($cache->version($key))->not->toBe($renamed);
    } finally {
        DB::rollBack();
    }

    expect($cache->version($key))->toBe($initial)
        ->and($person->fresh()->name)->toBe('Author Generation Original')
        ->and($person->fresh()->getRawOriginal('status'))->toBe('verified');
});

it('updates institution and venue discovery versions with root mutations and rolls back the versions with the rows', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $keys = [
        (string) config('discovery.cache.versions.institutions_search'),
        (string) config('discovery.cache.versions.institutions_listing'),
        (string) config('discovery.cache.versions.venues_search'),
        (string) config('discovery.cache.versions.events_schedule'),
        (string) config('discovery.cache.versions.homepage_stats'),
    ];
    $initial = array_map($cache->version(...), $keys);

    DB::beginTransaction();

    try {
        $institution->update(['status' => 'rejected']);
        $afterInstitution = array_map($cache->version(...), $keys);

        foreach ([0, 1, 3, 4] as $index) {
            expect($afterInstitution[$index])->not->toBe($initial[$index]);
        }

        $venue->update(['visibility' => 'private']);
        $afterVenue = array_map($cache->version(...), $keys);

        foreach ([2, 3] as $index) {
            expect($afterVenue[$index])->not->toBe($afterInstitution[$index]);
        }
    } finally {
        DB::rollBack();
    }

    expect(array_map($cache->version(...), $keys))->toBe($initial)
        ->and($institution->fresh()->getRawOriginal('status'))->toBe('verified')
        ->and($venue->fresh()->getRawOriginal('visibility'))->toBe('public');
});

it('invalidates address-dependent generations during canonical address attachment edit and removal', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $cache = app(DiscoveryCache::class);
    $country = ensureTestMalaysiaCountry();
    $venue = Venue::factory()->make(['status' => 'verified', 'visibility' => 'public']);
    $venue->save();
    $institution = Institution::factory()->make(['status' => 'verified']);
    $institution->save();
    $writer = app(SavePrimaryAddressAction::class);
    $keys = [
        (string) config('discovery.cache.versions.venues_search'),
        (string) config('discovery.cache.versions.institutions_listing'),
        (string) config('discovery.cache.versions.events_schedule'),
    ];
    $initial = array_map($cache->version(...), $keys);
    $attributes = [
        'country_id' => (string) $country->getKey(),
        'line1' => 'Discovery Address Before',
    ];

    DB::beginTransaction();

    try {
        $venueAddress = $writer->save('venue', (string) $venue->getKey(), null, $attributes, []);
        $attached = array_map($cache->version(...), $keys);

        expect($attached[0])->not->toBe($initial[0])
            ->and($attached[1])->toBe($initial[1])
            ->and($attached[2])->not->toBe($initial[2]);

        $writer->save('venue', (string) $venue->getKey(), $venueAddress, array_replace($attributes, ['line1' => 'Discovery Address After']), []);
        $edited = array_map($cache->version(...), $keys);

        expect($edited[0])->not->toBe($attached[0])
            ->and($edited[2])->not->toBe($attached[2]);

        $writer->clear('venue', (string) $venue->getKey(), $venueAddress);
        $removed = array_map($cache->version(...), $keys);

        expect($removed[0])->not->toBe($edited[0])
            ->and($removed[2])->not->toBe($edited[2]);

        $institutionAddress = $writer->save('institution', (string) $institution->getKey(), null, $attributes, []);
        $institutionAttached = array_map($cache->version(...), $keys);

        expect($institutionAttached[1])->not->toBe($removed[1]);

        $writer->clear('institution', (string) $institution->getKey(), $institutionAddress);

        expect($cache->version($keys[1]))->not->toBe($institutionAttached[1])
            ->and($cache->version($keys[2]))->not->toBe($institutionAttached[2]);
    } finally {
        DB::rollBack();
    }

    expect(array_map($cache->version(...), $keys))->toBe($initial);
});

it('caches only bounded public search page keys and totals and reselects after committed mutations', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $first = Reference::factory()->create(['title' => 'Cache Probe Alpha', 'status' => 'verified', 'published_at' => now()]);
    $second = Reference::factory()->create(['title' => 'Cache Probe Beta', 'status' => 'verified', 'published_at' => now()]);
    $base = Reference::query()->active();
    $query = (clone $base)->where('references.title', 'like', 'Cache Probe%')->orderBy('references.title')->orderBy('references.id');
    $paginate = fn () => DirectoryPageQuery::paginateSearch($query, $base, 1, 1, ['path' => '/', 'query' => []], 'rujukan', 'Cache Probe');
    $cold = $paginate();

    expect($cold->total())->toBe(2)
        ->and($cold->items()[0]->getKey())->toBe($first->getKey());

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $warm = $paginate();
        $searchQueries = array_filter(DB::getQueryLog(), static fn (array $entry): bool => in_array('Cache Probe%', $entry['bindings'], true));

        expect($warm->total())->toBe(2)
            ->and($warm->items()[0]->getKey())->toBe($first->getKey())
            ->and($searchQueries)->toBeEmpty();

        DB::transaction(function () use ($first, $paginate, $second): void {
            $first->update(['status' => 'rejected']);
            $inside = $paginate();

            expect($inside->total())->toBe(1)
                ->and($inside->items()[0]->getKey())->toBe($second->getKey());
        });

        $updated = $paginate();
        expect($updated->total())->toBe(1)
            ->and($updated->items()[0]->getKey())->toBe($second->getKey());
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

it('keeps cached venue search pages scoped and invalidates them on visibility changes', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $first = Venue::factory()->create(['name' => 'Page Cache Alpha', 'status' => 'verified', 'visibility' => 'public']);
    $second = Venue::factory()->create(['name' => 'Page Cache Beta', 'status' => 'verified', 'visibility' => 'public']);
    $base = Venue::query()->publiclyVisible()->where('venues.status', 'verified');
    $query = (clone $base)->where('venues.name', 'like', 'Page Cache%')->orderBy('venues.name')->orderBy('venues.id');
    $meta = ['path' => '/', 'query' => []];
    $paginate = fn () => DirectoryPageQuery::paginateSearch($query, $base, 1, 1, $meta, 'tempat', 'Page Cache');
    $cold = $paginate();
    $warm = $paginate();
    $restricted = (clone $base)->whereKey($second->getKey());
    $restrictedQuery = (clone $restricted)->where('venues.name', 'like', 'Page Cache%')->orderBy('venues.name')->orderBy('venues.id');
    $scoped = DirectoryPageQuery::paginateSearch($restrictedQuery, $restricted, 1, 1, $meta, 'tempat', 'Page Cache');
    $next = DirectoryPageQuery::paginateSearch($query, $base, 2, 1, $meta, 'tempat', 'Page Cache');

    expect($cold->total())->toBe(2)
        ->and($warm->items()[0]->getKey())->toBe($first->getKey())
        ->and($scoped->total())->toBe(1)
        ->and($scoped->items()[0]->getKey())->toBe($second->getKey())
        ->and($next->total())->toBe(2)
        ->and($next->items()[0]->getKey())->toBe($second->getKey());

    $first->update(['visibility' => 'private']);
    $updated = $paginate();

    expect($updated->total())->toBe(1)
        ->and($updated->items()[0]->getKey())->toBe($second->getKey());
});

it('invalidates bounded venue search selection atomically when a canonical slug changes quietly', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $venue = Venue::factory()->create(['name' => 'Canonical Slug Fence Venue', 'status' => 'verified', 'visibility' => 'public']);
    $oldSlug = 'stale-slug-fence-probe';
    $venue->forceFill(['slug' => $oldSlug])->saveQuietly();
    $cache = app(DiscoveryCache::class);
    $key = (string) config('discovery.cache.versions.venues_search');
    $before = $cache->version($key);
    $base = Venue::query()->publiclyVisible()->where('venues.status', 'verified');
    $query = (clone $base)->where('venues.slug', $oldSlug)->orderBy('venues.id');
    $paginate = fn () => DirectoryPageQuery::paginateSearch($query, $base, 1, 1, ['path' => '/', 'query' => []], 'tempat', $oldSlug);

    expect($paginate()->total())->toBe(1);

    DB::beginTransaction();

    try {
        app(VenueWorkflow::class)->syncSlug((string) $venue->getKey());

        expect($cache->version($key))->not->toBe($before)
            ->and($paginate()->total())->toBe(0);
    } finally {
        DB::rollBack();
    }

    expect($cache->version($key))->toBe($before)
        ->and($venue->fresh()->slug)->toBe($oldSlug)
        ->and($paginate()->total())->toBe(1);

    app(VenueWorkflow::class)->syncSlug((string) $venue->getKey());

    expect($cache->version($key))->not->toBe($before)
        ->and($venue->fresh()->slug)->not->toBe($oldSlug)
        ->and($paginate()->total())->toBe(0);
});

it('caches bounded institution fuzzy selection and reselects after committed rename, visibility change and rollback', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.search.driver', 'database');
    $cache = app(DiscoveryCache::class);
    $key = (string) config('discovery.cache.versions.institutions_search');
    $institution = Institution::factory()->create(['name' => 'Masjid Al Hidayah', 'status' => 'verified']);
    $directory = app(InstitutionDirectoryQuery::class);
    $meta = ['path' => '/institusi', 'query' => []];
    $search = fn () => $directory->paginate(
        search: 'Hidayh',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: $meta,
    );

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $cold = $search();
        $coldFuzzyQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'institution_alias_scores'));

        DB::flushQueryLog();
        $warm = $search();
        $warmFuzzyQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'institution_alias_scores'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    $generationBeforeRename = $cache->version($key);

    expect($cold->total())->toBe(1)
        ->and($cold->items()[0]->getKey())->toBe($institution->getKey())
        ->and($coldFuzzyQueries)->not->toBeEmpty()
        ->and($warm->total())->toBe(1)
        ->and($warm->items()[0]->getKey())->toBe($institution->getKey())
        ->and($warmFuzzyQueries)->toBeEmpty();

    DB::beginTransaction();

    try {
        $institution->update(['name' => 'Masjid Renamed Probe']);

        expect($cache->version($key))->not->toBe($generationBeforeRename)
            ->and($search()->total())->toBe(0);
    } finally {
        DB::rollBack();
    }

    expect($cache->version($key))->toBe($generationBeforeRename)
        ->and($institution->fresh()->name)->toBe('Masjid Al Hidayah')
        ->and($search()->total())->toBe(1);

    $institution->refresh();

    expect($institution->name)->toBe('Masjid Al Hidayah');

    $institution->update(['name' => 'Masjid Renamed Probe', 'status' => 'verified']);

    expect($institution->fresh()->name)->toBe('Masjid Renamed Probe')
        ->and($cache->version($key))->not->toBe($generationBeforeRename)
        ->and($search()->total())->toBe(0);

    $institution->update(['name' => 'Masjid Al Hidayah', 'status' => 'rejected']);

    expect($search()->total())->toBe(0);
});

it('bypasses institution fuzzy selection cache for location scoped searches and keeps empty fuzzy results live', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.search.driver', 'database');
    $geo = createTestPackageGeography('Selangor Fuzzy Cache', 'Petaling Fuzzy Cache');
    $institution = Institution::factory()->create(['name' => 'Masjid Nurul Lokasi', 'status' => 'verified']);
    syncPrimaryAddressForTest($institution, $geo['address']);
    $directory = app(InstitutionDirectoryQuery::class);
    $meta = ['path' => '/institusi', 'query' => []];
    $scopedSearch = fn () => $directory->paginate(
        search: 'Lokasii',
        locationIds: [
            'country_id' => (string) $geo['country']->getKey(),
            'state_id' => (string) $geo['state']->getKey(),
            'city_id' => null,
            'locality_id' => null,
            'area_ids' => [],
        ],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: $meta,
    );
    $emptySearch = fn () => $directory->paginate(
        search: 'ZqnuvikNomatch',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: $meta,
    );

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $scopedFirst = $scopedSearch();
        $scopedFirstFuzzyQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'institution_alias_scores'));

        DB::flushQueryLog();
        $scopedSecond = $scopedSearch();
        $scopedSecondFuzzyQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'institution_alias_scores'));

        DB::flushQueryLog();
        $emptyFirst = $emptySearch();

        DB::flushQueryLog();
        $emptySecond = $emptySearch();
        $emptySecondFuzzyQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'institution_alias_scores'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($scopedFirst->total())->toBe(1)
        ->and($scopedSecond->total())->toBe(1)
        ->and($scopedFirstFuzzyQueries)->not->toBeEmpty()
        ->and($scopedSecondFuzzyQueries)->not->toBeEmpty()
        ->and($emptyFirst->total())->toBe(0)
        ->and($emptySecond->total())->toBe(0)
        ->and($emptySecondFuzzyQueries)->toBeEmpty();
});

it('caches bounded upcoming schedule pages beyond the default page and bypasses past scopes', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $first = Event::factory()->create([
        'title' => 'Extended Cache First',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $second = Event::factory()->create([
        'title' => 'Extended Cache Second',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
    ]);
    $past = Event::factory()->create([
        'title' => 'Extended Cache Past',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDays(3),
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDay(),
    ]);
    $service = app(PublicScheduleDiscoveryService::class);
    $selectionQueries = static fn () => collect(DB::getQueryLog())->pluck('query')
        ->filter(static fn (string $sql): bool => str_contains($sql, 'from "event_occurrences" as "occ"'));

    DB::enableQueryLog();

    try {
        request()->query->set('page', 2);
        DB::flushQueryLog();
        $pageTwoCold = $service->search(null, [], 1, 'time');
        $pageTwoColdQueries = $selectionQueries();

        DB::flushQueryLog();
        $pageTwoWarm = $service->search(null, [], 1, 'time');
        $pageTwoWarmQueries = $selectionQueries();

        request()->query->remove('page');
        DB::flushQueryLog();
        $pastFirst = $service->search('Extended Cache Past', ['time_scope' => 'past', 'matching_event_id' => [(string) $past->getKey()]], 12, 'time');
        $pastFirstQueries = $selectionQueries();

        DB::flushQueryLog();
        $pastSecond = $service->search('Extended Cache Past', ['time_scope' => 'past', 'matching_event_id' => [(string) $past->getKey()]], 12, 'time');
        $pastSecondQueries = $selectionQueries();

        DB::flushQueryLog();
        $emptyFirst = $service->search('ZqnuvikNomatch', [], 12, 'time');
        $emptyFirstQueries = $selectionQueries();

        DB::flushQueryLog();
        $emptySecond = $service->search('ZqnuvikNomatch', [], 12, 'time');
        $emptySecondQueries = $selectionQueries();
    } finally {
        request()->query->remove('page');
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($pageTwoCold->total())->toBe(2)
        ->and($pageTwoWarm->total())->toBe(2)
        ->and($pageTwoWarm->currentPage())->toBe(2)
        ->and($pageTwoColdQueries)->not->toBeEmpty()
        ->and($pageTwoWarmQueries)->toBeEmpty()
        ->and($pastFirst->total())->toBe(1)
        ->and($pastSecond->total())->toBe(1)
        ->and($pastFirstQueries)->not->toBeEmpty()
        ->and($pastSecondQueries)->not->toBeEmpty()
        ->and($emptyFirst->total())->toBe(0)
        ->and($emptySecond->total())->toBe(0)
        ->and($emptyFirstQueries)->not->toBeEmpty()
        ->and($emptySecondQueries)->toBeEmpty()
        ->and($pageTwoWarm->items()[0]->occurrence()->getKey())->toBe($second->occurrences()->firstOrFail()->getKey())
        ->and($first->exists)->toBeTrue();
});

it('establishes a missing schedule generation before selection and avoids a duplicate cold query', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $event = Event::factory()->create([
        'title' => 'Cold Schedule Generation Programme',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $versionKey = 'test:discovery:cold-schedule:'.Str::uuid();
    config()->set('discovery.cache.versions.events_schedule', $versionKey);
    $cache = app(DiscoveryCache::class);
    $service = app(PublicScheduleDiscoveryService::class);
    $selectionQueries = static fn () => collect(DB::getQueryLog())->pluck('query')
        ->filter(static fn (string $sql): bool => str_contains($sql, 'from "event_occurrences" as "occ"') && str_contains($sql, 'as matching_total'));

    expect($cache->existingVersion($versionKey))->toBeNull();

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $cold = $service->search('Cold Schedule Generation Programme', [], 12, 'time');
        $coldQueries = $selectionQueries();
        $generation = $cache->existingVersion($versionKey);

        DB::flushQueryLog();
        $warm = $service->search('Cold Schedule Generation Programme', [], 12, 'time');
        $warmQueries = $selectionQueries();

        $disabledKey = 'test:discovery:disabled-schedule:'.Str::uuid();
        config()->set('discovery.cache.versions.events_schedule', $disabledKey);
        config()->set('discovery.cache.enabled', false);
        DB::flushQueryLog();
        $disabled = $service->search('Cold Schedule Generation Programme', [], 12, 'time');
        $disabledQueries = $selectionQueries();
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($cold->total())->toBe(1)
        ->and($cold->items()[0]->eventId())->toBe((string) $event->getKey())
        ->and($generation)->toBeString()->not->toBeEmpty()
        ->and($coldQueries)->toHaveCount(1)
        ->and($warm->total())->toBe(1)
        ->and($warmQueries)->toBeEmpty()
        ->and($cache->existingVersion($versionKey))->toBe($generation)
        ->and($disabled->total())->toBe(1)
        ->and($disabledQueries)->toHaveCount(1)
        ->and($cache->existingVersion($disabledKey))->toBeNull();
});

it('reselects schedule pages live when the schedule generation changes during hydration', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $event = Event::factory()->create([
        'title' => 'Generation Fence Schedule',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
    ]);
    $service = app(PublicScheduleDiscoveryService::class);
    $warm = $service->search('Generation Fence Schedule', [], 12, 'time');

    expect($warm->total())->toBe(1);

    $bumped = false;

    DB::listen(static function ($query) use (&$bumped): void {
        if (! $bumped && str_contains($query->sql, 'from "events"')) {
            $bumped = true;
            app(EventSearchCache::class)->bust();
        }
    });

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $fenced = $service->search('Generation Fence Schedule', [], 12, 'time');
        $selectionQueries = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'from "event_occurrences" as "occ"'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($bumped)->toBeTrue()
        ->and($fenced->total())->toBe(1)
        ->and($fenced->items()[0]->eventId())->toBe((string) $event->getKey())
        ->and($selectionQueries)->not->toBeEmpty();
});
