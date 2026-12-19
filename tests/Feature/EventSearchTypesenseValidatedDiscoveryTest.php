<?php

declare(strict_types=1);

use App\Features\Discovery\Services\EventDiscoveryCriteriaFactory;
use App\Features\Discovery\Services\EventSearchService;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\TypesenseEventDiscovery;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Shared\Contracts\SearchHealthCheck;
use Illuminate\Support\Facades\Cache;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\TypesenseEngine;

beforeEach(function (): void {
    config(['discovery.typesense.outbox_enabled' => true, 'discovery.typesense.enabled' => true]);
});

function eventValidatedCreateEvent(string $title): Event
{
    return Event::factory()->create([
        'title' => $title,
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(2),
    ]);
}

/**
 * @param  array<int, array<string, mixed>>  $hits
 */
function eventValidatedRegisterMockEngine(array &$hits, ?int &$foundOverride = null, ?int &$remoteCalls = null): void
{
    $engine = Mockery::mock(TypesenseEngine::class)->makePartial();
    $engine->shouldReceive('paginate')->andReturnUsing(
        static function (mixed $builder, int $perPage, int $page) use (&$hits, &$foundOverride, &$remoteCalls): array {
            $remoteCalls = ($remoteCalls ?? 0) + 1;

            return [
                'found' => $foundOverride ?? count($hits),
                'hits' => array_slice($hits, ($page - 1) * $perPage, $perPage),
            ];
        }
    );

    app(EngineManager::class)->extend('typesense', static fn (): object => $engine);
    config(['scout.driver' => 'typesense', 'scout.queue' => false]);
}

/**
 * @return array<string, mixed>
 */
function eventValidatedHit(Event $event, ?string $revisionOverride = null, ?float $distanceMeters = null): array
{
    $provider = app(DiscoveryDocumentProvider::class);
    $fresh = $event->fresh() ?? $event;
    $document = $provider->documentFor($fresh);
    $hit = [
        'document' => [
            'id' => (string) $fresh->getKey(),
            'document_revision' => $revisionOverride ?? $document['document_revision'],
        ],
    ];

    if ($distanceMeters !== null) {
        $hit['geo_distance_meters'] = ['location' => $distanceMeters];
    }

    return $hit;
}

function eventValidatedReadySurface(bool $ready): void
{
    config(['discovery.cache.store' => 'array', 'cache.default' => 'array', 'discovery.search.driver' => 'typesense']);
    Cache::store('array')->flush();

    if ($ready) {
        Cache::store('array')->put('discovery:typesense:readiness:events', [
            'ready' => true,
            'checked_at' => now()->timestamp,
            'expires_at' => now()->timestamp + 3600,
        ], 3600);
    }

    app()->instance(SearchHealthCheck::class, new class implements SearchHealthCheck
    {
        public function isAvailable(): bool
        {
            return true;
        }

        public function bust(): void {}
    });
}

test('validated event search drops stale revisions and totals only validated ids', function (): void {
    $stale = eventValidatedCreateEvent('Validated Search Stale');
    $freshA = eventValidatedCreateEvent('Validated Search Fresh A');
    $freshB = eventValidatedCreateEvent('Validated Search Fresh B');
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = [
        eventValidatedHit($stale, 'stale-revision'),
        eventValidatedHit($freshA),
        eventValidatedHit($freshB),
    ];

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);
    $firstPage = $discovery->search($factory->fromSearch('Validated Search', [], 2, 'relevance', page: 1));
    $secondPage = $discovery->search($factory->fromSearch('Validated Search', [], 2, 'relevance', page: 2));

    expect($firstPage->total)->toBe(2)
        ->and(collect($firstPage->items)->pluck('id')->all())->toBe([(string) $freshA->getKey(), (string) $freshB->getKey()])
        ->and($secondPage->total)->toBe(2)
        ->and($secondPage->items)->toBeEmpty();
});

test('validated event hit ids paginate validated candidates without leaking raw found', function (): void {
    $stale = eventValidatedCreateEvent('Validated Hits Stale');
    $freshA = eventValidatedCreateEvent('Validated Hits Fresh A');
    $freshB = eventValidatedCreateEvent('Validated Hits Fresh B');
    $freshC = eventValidatedCreateEvent('Validated Hits Fresh C');
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = [
        eventValidatedHit($stale, 'stale-revision'),
        eventValidatedHit($freshA),
        eventValidatedHit($freshB),
        eventValidatedHit($freshC),
    ];

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);
    $firstPage = $discovery->searchIds($factory->fromSearch('Validated Hits', [], 2, 'relevance', page: 1));
    $secondPage = $discovery->searchIds($factory->fromSearch('Validated Hits', [], 2, 'relevance', page: 2));

    expect($firstPage->eventIds)->toBe([(string) $freshA->getKey(), (string) $freshB->getKey()])
        ->and($firstPage->total)->toBe(3)
        ->and($firstPage->candidateTotal)->toBe(3)
        ->and($secondPage->eventIds)->toBe([(string) $freshC->getKey()])
        ->and($secondPage->total)->toBe(3);
});

test('validated event search accepts a legitimate empty remote result', function (): void {
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);
    $page = $discovery->search($factory->fromSearch('Validated Empty', [], 20, 'relevance', page: 1));
    $ids = $discovery->searchIds($factory->fromSearch('Validated Empty', [], 20, 'relevance', page: 1));

    expect($page->total)->toBe(0)
        ->and($page->items)->toBeEmpty()
        ->and($ids->eventIds)->toBeEmpty()
        ->and($ids->total)->toBe(0)
        ->and($ids->candidateTotal)->toBe(0);
});

test('validated event search rejects empty hits when found is positive', function (): void {
    $hits = [];
    $found = 2;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);

    expect(fn () => $discovery->searchIds($factory->fromSearch('Validated Empty', [], 20, 'relevance', page: 1)))
        ->toThrow(RuntimeException::class, 'changed during pagination');
});

test('validated event search rejects malformed and duplicate hits', function (): void {
    $fresh = eventValidatedCreateEvent('Validated Malformed Fresh');
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = [
        ['document' => ['id' => 'not-a-uuid', 'document_revision' => 'revision']],
        eventValidatedHit($fresh),
    ];

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);

    expect(fn () => $discovery->searchIds($factory->fromSearch('Validated Malformed', [], 20, 'relevance', page: 1)))
        ->toThrow(RuntimeException::class, 'changed during pagination');

    $hits = [eventValidatedHit($fresh), eventValidatedHit($fresh)];

    expect(fn () => $discovery->search($factory->fromSearch('Validated Malformed', [], 20, 'relevance', page: 1)))
        ->toThrow(RuntimeException::class, 'changed during pagination');
});

test('validated event search rejects truncated found beyond the candidate bound', function (): void {
    $fresh = eventValidatedCreateEvent('Validated Truncated Fresh');
    $hits = [];
    $found = 51;
    $calls = 0;
    config(['discovery.search.result_limit' => 50]);
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = [eventValidatedHit($fresh)];

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);

    expect(fn () => $discovery->searchIds($factory->fromSearch('Validated Truncated', [], 20, 'relevance', page: 1)))
        ->toThrow(RuntimeException::class, 'changed during pagination');
});

test('validated event search rejects materially stale hit sets', function (): void {
    $events = [];
    foreach (range(1, 12) as $index) {
        $events[] = eventValidatedCreateEvent('Validated Stale Material '.$index);
    }

    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = array_map(static fn (Event $event): array => eventValidatedHit($event, 'stale-revision'), $events);

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);

    expect(fn () => $discovery->search($factory->fromSearch('Validated Stale Material', [], 20, 'relevance', page: 1)))
        ->toThrow(RuntimeException::class, 'changed during pagination');
});

test('validated nearby event ids keep only valid distances and validated total', function (): void {
    $nearA = eventValidatedCreateEvent('Validated Nearby A');
    $stale = eventValidatedCreateEvent('Validated Nearby Stale');
    $nearB = eventValidatedCreateEvent('Validated Nearby B');
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = [
        eventValidatedHit($nearA, distanceMeters: 1500.0),
        eventValidatedHit($stale, 'stale-revision', 2500.0),
        eventValidatedHit($nearB, distanceMeters: 3500.0),
    ];

    $discovery = app(TypesenseEventDiscovery::class);
    $factory = app(EventDiscoveryCriteriaFactory::class);
    $criteria = $factory->fromSearch(null, [], 20, 'distance', 3.139, 101.6869, 20, page: 1);
    $ids = $discovery->nearbyIds($criteria);
    $page = $discovery->nearby($criteria);

    expect($ids->eventIds)->toBe([(string) $nearA->getKey(), (string) $nearB->getKey()])
        ->and($ids->distances)->toBe([(string) $nearA->getKey() => 1.5, (string) $nearB->getKey() => 3.5])
        ->and($ids->total)->toBe(2)
        ->and($ids->candidateTotal)->toBe(2)
        ->and($page->total)->toBe(2)
        ->and(collect($page->items)->pluck('id')->all())->toBe([(string) $nearA->getKey(), (string) $nearB->getKey()])
        ->and(collect($page->items)->pluck('distanceKm')->all())->toBe([1.5, 3.5]);
});

test('event service restarts on postgresql when the remote result is truncated', function (): void {
    $alpha = eventValidatedCreateEvent('Validated Restart Alpha');
    $beta = eventValidatedCreateEvent('Validated Restart Beta');
    $hits = [];
    $found = 999;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    $hits = [eventValidatedHit($alpha)];
    eventValidatedReadySurface(true);

    $result = app(EventSearchService::class)->search('Validated Restart', [], 20, 'relevance');

    expect($calls)->toBeGreaterThan(0)
        ->and($result->total)->toBe(2)
        ->and(collect($result->items)->pluck('id')->all())->toContain((string) $alpha->getKey(), (string) $beta->getKey());
});

test('event service does not call remote search when the surface is not ready', function (): void {
    $event = eventValidatedCreateEvent('Validated Not Ready Event');
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    eventValidatedReadySurface(false);

    $result = app(EventSearchService::class)->search('Validated Not Ready', [], 20, 'relevance');

    expect($calls)->toBe(0)
        ->and($result->total)->toBe(1)
        ->and(collect($result->items)->pluck('id')->all())->toContain((string) $event->getKey());
});

test('event service does not call remote search for unsupported sorts', function (): void {
    $event = eventValidatedCreateEvent('Validated Unsupported Event');
    $hits = [];
    $found = null;
    $calls = 0;
    eventValidatedRegisterMockEngine($hits, $found, $calls);
    eventValidatedReadySurface(true);

    $result = app(EventSearchService::class)->search('Validated Unsupported', [], 20, 'time');

    expect($calls)->toBe(0)
        ->and($result->total)->toBe(1)
        ->and(collect($result->items)->pluck('id')->all())->toContain((string) $event->getKey());
});
