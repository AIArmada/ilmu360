<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Contracts\EventSearchRelationProvider;
use AIArmada\Events\Features\Search\Actions\UpsertEventSearchDocumentAction;
use AIArmada\Events\Features\Search\Models\EventSearchDocument;
use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Api\Data\EventDiscoveryHit;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Api\EventDiscoveryReader;
use App\Features\Events\Api\EventDiscoveryReaders;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\EventCardsQuery;
use App\Features\Events\Queries\EventCategoryPresenter;
use App\Features\Events\Queries\EventDiscoveryFilterSet;
use App\Features\Events\Queries\EventListPayloadPresenter;
use App\Features\Events\Queries\FuzzyEventMatcher;
use App\Features\Events\Queries\Postgres\EventFilterQueryBuilder;
use App\Features\Events\Queries\Postgres\EventHomepageAndCollectionQueries;
use App\Features\Events\Queries\Postgres\EventScheduleHydrator;
use App\Features\Events\Queries\Postgres\EventScheduleOccurrencePaginator;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Queries\PublicReferenceConstraint;
use App\Features\Events\Queries\TypesenseEventDiscovery;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Models\Person;
use App\Features\Places\Api\PlaceCatalog;
use App\Features\Places\Api\SpaceLocation;
use App\Features\References\Api\ReferenceQueries;
use App\Features\References\Models\Reference;
use App\Platform\Location\SpatialAddressQuery;
use App\Platform\Search\DatabaseFuzzyMatcher;
use Illuminate\Support\Str;
use Tests\Support\RecordingEventSearchRelationProvider;

it('returns immutable PostgreSQL search hits without importing event models into Discovery', function (): void {
    $provider = new RecordingEventSearchRelationProvider;
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'timing_mode' => 'absolute',
    ]);
    $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, [], 20, 'time');

    $referenceQueries = app(ReferenceQueries::class);
    $publicReferenceConstraint = new PublicReferenceConstraint($referenceQueries);
    $filterQueryBuilder = new EventFilterQueryBuilder(
        fuzzyMatcher: new FuzzyEventMatcher(new DatabaseFuzzyMatcher),
        filterSet: new EventDiscoveryFilterSet,
        personLookup: app(PersonLookup::class),
        institutionLookup: app(InstitutionLookup::class),
        placeCatalog: app(PlaceCatalog::class),
        categoryCatalog: app(EventCategoryCatalog::class),
        referenceQueries: $referenceQueries,
        publicReferenceConstraint: $publicReferenceConstraint,
        spatialAddressQuery: app(SpatialAddressQuery::class),
    );
    $scheduleHydrator = new EventScheduleHydrator($provider);
    $schedulePaginator = new EventScheduleOccurrencePaginator($filterQueryBuilder, $scheduleHydrator);
    $homepageAndCollectionQueries = new EventHomepageAndCollectionQueries(
        filterQueryBuilder: $filterQueryBuilder,
        schedulePaginator: $schedulePaginator,
        scheduleHydrator: $scheduleHydrator,
        personLookup: app(PersonLookup::class),
        referenceQueries: $referenceQueries,
        eventListPayloads: app(EventListPayloadPresenter::class),
        publicReferenceConstraint: $publicReferenceConstraint,
        eventCategories: app(EventCategoryPresenter::class),
        spaceLocation: app(SpaceLocation::class),
    );

    $discovery = new PostgresEventDiscovery(
        filterQueryBuilder: $filterQueryBuilder,
        schedulePaginator: $schedulePaginator,
        homepageAndCollectionQueries: $homepageAndCollectionQueries,
        scheduleHydrator: $scheduleHydrator,
    );

    $hit = collect($discovery->search($criteria)->items())->firstWhere('id', (string) $event->getKey());

    expect($hit)->toBeInstanceOf(EventDiscoveryHit::class)
        ->and($hit->title)->toBe((string) $event->title)
        ->and($provider->calls)->toBe(0);
});

it('returns immutable Typesense search hits without eager model relations', function (): void {
    config()->set('scout.driver', 'database');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
        'timing_mode' => 'absolute',
    ]);
    $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, [], 20, 'time');

    $discovery = new TypesenseEventDiscovery(
        filterSet: new EventDiscoveryFilterSet,
        categoryCatalog: app(EventCategoryCatalog::class),
        referenceQueries: app(ReferenceQueries::class),
    );

    $hit = collect($discovery->search($criteria)->items())->firstWhere('id', (string) $event->getKey());

    expect($hit)->toBeInstanceOf(EventDiscoveryHit::class)
        ->and($hit->title)->toBe((string) $event->title);
});

it('uses the injected search relation provider only when the owning feature renders full event cards', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $provider = new RecordingEventSearchRelationProvider;
    $cards = new EventCardsQuery($provider, app(EventListPayloadPresenter::class));

    $cards->forIds([(string) $event->getKey()]);

    expect($provider->calls)->toBeGreaterThan(0);
});

it('loads active event references through the configured relation provider', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $reference = Reference::factory()->create([
        'status' => 'verified',
        'published_at' => now(),
    ]);
    $event->references()->attach($reference, [
        'id' => (string) Str::uuid(),
        'sort_order' => 0,
    ]);

    $loaded = Event::query()
        ->with(app(EventSearchRelationProvider::class)->relations())
        ->whereKey($event->getKey())
        ->firstOrFail();

    expect($loaded->references)->toHaveCount(1)
        ->and((string) $loaded->references->first()->getKey())->toBe((string) $reference->getKey());
});

it('builds an event search document through the configured relation provider', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);

    config()->set('events.sync.build_search_documents', true);

    app(UpsertEventSearchDocumentAction::class)->handle(Event::class, (string) $event->getKey());

    $document = EventSearchDocument::query()
        ->where('searchable_type', (new Event)->getMorphClass())
        ->where('searchable_id', (string) $event->getKey())
        ->where('document_type', 'event')
        ->first();

    expect($document)->not->toBeNull()
        ->and($document->title)->toBe((string) $event->title)
        ->and($document->event_id)->toBe((string) $event->getKey());
});

it('revalidates public parent and occurrence state when hydrating previously selected cards', function (): void {
    $public = Event::factory()->create([
        'status' => 'approved', 'visibility' => 'public', 'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $private = Event::factory()->create([
        'status' => 'approved', 'visibility' => 'public', 'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $hiddenSchedule = Event::factory()->create([
        'status' => 'approved', 'visibility' => 'public', 'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $unpublished = Event::factory()->create([
        'status' => 'approved', 'visibility' => 'public', 'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $ids = [$private->getKey(), $public->getKey(), $hiddenSchedule->getKey(), $unpublished->getKey()];
    $private->update(['visibility' => 'private']);
    $hiddenSchedule->occurrences()->update(['visibility' => 'private']);
    $unpublished->newQuery()->whereKey($unpublished->getKey())->update(['published_at' => null]);

    $cards = app(App\Features\Events\Api\EventCards::class);

    expect(array_column($cards->forIds($ids), 'id'))->toBe([$public->getKey()])
        ->and(array_column($cards->fullArraysForIds($ids), 'id'))->toBe([$public->getKey()]);
});

it('does not expose hidden occurrences in a full public event array', function (): void {
    $event = Event::factory()->create([
        'status' => 'approved', 'visibility' => 'public', 'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $hidden = AIArmada\Events\Features\Catalog\Models\EventOccurrence::factory()->create([
        'event_id' => $event->getKey(), 'status' => 'draft', 'visibility' => 'private',
    ]);

    $payload = app(App\Features\Events\Api\EventCards::class)->fullArraysForIds([$event->getKey()]);

    expect($payload)->toHaveCount(1)
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) $hidden->getKey());
});

it('does not hydrate private events or hidden schedules from stale discovery hits', function (): void {
    config()->set('scout.driver', 'database');

    $events = Event::factory()->count(3)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $ids = $events->modelKeys();
    $criteria = app(EventDiscoveryCriteriaFactory::class)->fromSearch(null, [], 20, 'time');
    $stale = OwnerContext::withOwner(null, fn () => app(PostgresEventDiscovery::class)->search($criteria));
    expect(array_column($stale->items, 'id'))->toContain(...$ids);

    $events[1]->update(['visibility' => 'private']);
    $events[2]->occurrences()->update(['visibility' => 'private']);

    $reader = Mockery::mock(EventDiscoveryReader::class);
    $reader->shouldReceive('search')->once()->andReturn($stale);
    $this->mock(EventDiscoveryReaders::class, function (Mockery\MockInterface $mock) use ($reader): void {
        $mock->shouldReceive('database')->once()->andReturn($reader);
    });

    $page = OwnerContext::withOwner(null, fn () => app(EventSearchService::class)->search());

    expect(array_column($page->items, 'id'))->toBe([$ids[0]]);
});

it('fails closed for an explicitly empty or malformed event matching constraint', function (): void {
    config()->set('scout.driver', 'database');
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $search = app(EventSearchService::class);

    foreach ([null, '', [], [''], ['invalid']] as $invalid) {
        $result = $search->searchIds(filters: ['matching_event_id' => $invalid], page: 1);

        expect($result->eventIds)->toBeEmpty()
            ->and($result->total)->toBe(0);
    }

    $result = $search->searchIds(filters: ['matching_event_id' => (string) $event->getKey()], page: 1);
    expect($result->eventIds)->toBe([(string) $event->getKey()]);
});

it('uses only public occurrence dates when filtering public discovery and choosing contribution targets', function (): void {
    config()->set('scout.driver', 'database');
    $this->travelTo('2026-04-01 00:00:00');

    $event = Event::factory()->create([
        'title' => 'Public Scope Regression Visible',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDays(3),
    ]);
    AIArmada\Events\Features\Catalog\Models\EventOccurrence::factory()->create([
        'event_id' => $event->getKey(),
        'starts_at' => now()->subDays(3),
        'ends_at' => now()->subDays(3)->addHour(),
        'status' => 'draft',
        'visibility' => 'private',
    ]);
    $hidden = Event::factory()->create([
        'title' => 'Public Scope Regression Hidden',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);
    $hidden->occurrences()->update(['visibility' => 'private']);

    $search = app(EventSearchService::class);
    $hits = $search->searchIds(filters: ['matching_event_id' => [$event->getKey(), $hidden->getKey()]], page: 1);
    expect($hits->eventIds)->toBe([(string) $event->getKey()]);

    $targets = app(App\Features\Events\Api\EventSubmissions::class)->searchPublicContributionTargets('Public Scope Regression');
    expect(array_column($targets, 'slug'))->toBe([(string) $event->slug]);
});

it('matches independent public person and reference candidate sets without correlated event pivots', function (): void {
    $person = Person::factory()->create(['name' => 'Quthub Unique Relation', 'status' => 'verified']);
    $reference = Reference::factory()->create(['title' => 'Quthub Unique Relation', 'status' => 'verified']);
    $attributes = [
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ];
    $speakerEvent = Event::factory()->create([...$attributes, 'title' => 'First Matching Event']);
    $bookEvent = Event::factory()->create([...$attributes, 'title' => 'Second Matching Event']);
    $privateLinkEvent = Event::factory()->create([...$attributes, 'title' => 'Restricted Book Event']);

    $speakerEvent->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $person->getKey(),
        'role_code' => 'speaker',
        'status' => 'active',
        'visibility' => 'public',
    ]);
    $bookEvent->references()->attach($reference);
    $privateLinkEvent->references()->attach($reference, ['visibility' => 'private']);

    $builder = app(EventFilterQueryBuilder::class);
    $query = $builder->buildPublicEventQuery('Quthub Unique Relation', ['time_scope' => 'all']);

    expect($query->pluck('events.id')->all())
        ->toEqualCanonicalizing([$speakerEvent->getKey(), $bookEvent->getKey()])
        ->and($query->toSql())->toContain('or "events"."id" in (select "event_involvements"."event_id"')
        ->and($query->toSql())->not->toContain('union (select "event_involvements"."event_id"')
        ->and($query->toSql())->not->toContain('union all (select "event_involvements"."event_id"')
        ->and($query->toSql())->not->toContain('"events"."id" = "event_references"."event_id"');

    $person->update(['status' => 'rejected']);
    $reference->update(['status' => 'rejected']);

    expect($builder->buildPublicEventQuery('Quthub Unique Relation', ['time_scope' => 'all'])->pluck('events.id')->all())->toBeEmpty();
});
