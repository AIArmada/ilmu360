<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Models\InstitutionName;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Places\Queries\VenueDirectoryQuery;
use App\Features\References\Models\Reference;
use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\ScoutSearchEngineResolver;
use App\Platform\Search\Typesense\DiscoveryDocumentProvider;
use App\Platform\Search\Typesense\DiscoverySearchEnqueuer;
use App\Platform\Search\Typesense\DiscoverySearchGate;
use App\Platform\Search\Typesense\DiscoverySearchOutboxProcessor;
use App\Platform\Search\Typesense\DiscoverySearchReadiness;
use App\Platform\Search\Typesense\DiscoverySurface;
use App\Platform\Search\Typesense\DiscoveryTypesenseClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\Typesense\FakeDiscoveryTypesenseClient;
use Typesense\Exceptions\RequestMalformed;

beforeEach(function (): void {
    config()->set('discovery.typesense.outbox_enabled', true);
    config()->set('discovery.typesense.enabled', true);
    config()->set('discovery.cache.store');
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    Cache::flush();

    $this->fakeTypesense = new FakeDiscoveryTypesenseClient;
    app()->instance(DiscoveryTypesenseClient::class, $this->fakeTypesense);
});

function typesenseReadyFake(FakeDiscoveryTypesenseClient $fake): void
{
    $provider = app(DiscoveryDocumentProvider::class);

    foreach (DiscoverySurface::all() as $surface) {
        $fake->createCollection($provider->schemaFor($surface, $surface->alias()));
        $fake->upsertAlias($surface->alias(), $surface->alias());
    }
}

function typesenseGateSetup(): void
{
    config()->set('discovery.search.driver', 'typesense');
    config()->set('scout.driver', 'typesense');
    config()->set('scout.typesense.client-settings', [
        'api_key' => 'test',
        'nodes' => [['host' => 'typesense.test']],
    ]);

    app()->instance(App\Shared\Contracts\SearchHealthCheck::class, new class implements App\Shared\Contracts\SearchHealthCheck
    {
        public function isAvailable(): bool
        {
            return true;
        }

        public function bust(): void {}
    });
}

it('builds typed public documents with revisions for all five surfaces', function (): void {
    $provider = app(DiscoveryDocumentProvider::class);

    $institution = Institution::factory()->create(['name' => 'Typesense Public Institution']);
    $person = Person::factory()->create(['name' => 'Typesense Public Person']);
    $reference = Reference::factory()->create(['title' => 'Typesense Public Reference']);
    $venue = Venue::factory()->create(['name' => 'Typesense Public Venue']);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
    ]);

    $documents = [
        DiscoverySurface::Institutions->value => $provider->documentFor($institution),
        DiscoverySurface::Persons->value => $provider->documentFor($person),
        DiscoverySurface::References->value => $provider->documentFor($reference),
        DiscoverySurface::Venues->value => $provider->documentFor($venue),
        DiscoverySurface::Events->value => $provider->documentFor($event),
    ];

    expect($documents)->each->not->toBeNull()
        ->and($documents[DiscoverySurface::Institutions->value]['document_revision'])->toBeString()
        ->and($documents[DiscoverySurface::Institutions->value]['document_revision'])->toBe($provider->revisionOf($documents[DiscoverySurface::Institutions->value]))
        ->and($documents[DiscoverySurface::Venues->value]['name'])->toBe('Typesense Public Venue')
        ->and($documents[DiscoverySurface::Venues->value]['status'])->toBe('verified')
        ->and($documents[DiscoverySurface::Events->value]['title'])->not->toBeEmpty();
});

it('excludes non-public records from provider documents', function (): void {
    $provider = app(DiscoveryDocumentProvider::class);
    $draft = Institution::factory()->create(['status' => InstitutionStatus::Inactive]);

    expect($provider->documentFor($draft))->toBeNull();
});

it('enqueues transactional outbox rows on save and delete and rolls back with the transaction', function (): void {
    $institution = Institution::factory()->create(['name' => 'Outbox Captured Institution']);

    $row = DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', (string) $institution->getKey())
        ->where('operation', 'upsert')
        ->latest('created_at')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->status)->toBe(DiscoverySearchOutbox::STATUS_PENDING)
        ->and(DiscoverySearchOutbox::query()
            ->where('surface', 'institutions')
            ->where('record_id', (string) $institution->getKey())
            ->whereNotNull('document_revision')
            ->exists())->toBeTrue();

    $institution->delete();

    $tombstone = DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', (string) $institution->getKey())
        ->where('operation', 'delete')
        ->latest('created_at')
        ->first();

    expect($tombstone)->not->toBeNull();

    $count = DiscoverySearchOutbox::query()->where('surface', 'institutions')->count();

    try {
        DB::transaction(function (): void {
            Institution::factory()->create(['name' => 'Rolled Back Institution']);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect(DiscoverySearchOutbox::query()->where('surface', 'institutions')->count())->toBe($count);
});

it('enqueues indirect institution and venue changes', function (): void {
    $institution = Institution::factory()->create(['name' => 'Indirect Institution']);
    InstitutionName::create([
        'institution_id' => $institution->getKey(),
        'name_type' => 'nickname',
        'language_code' => 'ms',
        'full_name' => 'Indirect Nickname',
    ]);

    expect(DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', (string) $institution->getKey())
        ->exists())->toBeTrue();

    $venue = Venue::factory()->create(['name' => 'Indirect Venue']);

    expect(DiscoverySearchOutbox::query()
        ->where('surface', 'venues')
        ->where('record_id', (string) $venue->getKey())
        ->exists())->toBeTrue();
});

it('does not enqueue when the outbox is disabled', function (): void {
    config()->set('discovery.typesense.outbox_enabled', false);

    $institution = Institution::factory()->create(['name' => 'Disabled Outbox Institution']);

    expect(DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', (string) $institution->getKey())
        ->exists())->toBeFalse();
});

it('processes upserts and deletes idempotently through the fake client', function (): void {
    $institution = Institution::factory()->create(['name' => 'Processed Institution']);

    $processor = app(DiscoverySearchOutboxProcessor::class);
    $processor->process(50, DiscoverySurface::Institutions);

    $collection = 'institutions_v1';

    expect($this->fakeTypesense->documents[$collection][(string) $institution->getKey()] ?? null)->not->toBeNull()
        ->and($this->fakeTypesense->documents[$collection][(string) $institution->getKey()]['name'])->toBe('Processed Institution');

    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->fakeTypesense->documents[$collection][(string) $institution->getKey()] ?? null)->not->toBeNull();

    $institution->delete();
    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->fakeTypesense->documents[$collection][(string) $institution->getKey()] ?? null)->toBeNull();
});

it('retries failed rows with backoff, fails after max attempts, and replays', function (): void {
    config()->set('discovery.typesense.max_attempts', 2);
    config()->set('discovery.typesense.backoff_base_seconds', 30);

    $institution = Institution::factory()->create(['name' => 'Retry Institution']);
    $this->fakeTypesense->importErrorForId = (string) $institution->getKey();

    $processor = app(DiscoverySearchOutboxProcessor::class);
    $processor->process(50, DiscoverySurface::Institutions);

    $row = DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', (string) $institution->getKey())
        ->orderBy('created_at')
        ->orderBy('id')
        ->first();

    expect($row->status)->toBe(DiscoverySearchOutbox::STATUS_PENDING)
        ->and($row->attempts)->toBe(1)
        ->and($row->available_at->greaterThan(now()))->toBeTrue();

    DiscoverySearchOutbox::query()->where('id', $row->id)->update(['available_at' => now()->subMinute()]);
    $processor->process(50, DiscoverySurface::Institutions);

    $row->refresh();

    expect($row->status)->toBe(DiscoverySearchOutbox::STATUS_FAILED);

    $this->fakeTypesense->importErrorForId = null;
    $this->artisan('discovery:replay-search-outbox', ['--surface' => 'institutions'])->assertSuccessful();

    $row->refresh();

    expect($row->status)->toBe(DiscoverySearchOutbox::STATUS_PENDING)
        ->and($row->attempts)->toBe(0);

    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->fakeTypesense->documents['institutions_v1'][(string) $institution->getKey()] ?? null)->not->toBeNull();
});

it('fences stale workers so an older revision cannot overwrite a newer one', function (): void {
    $institution = Institution::factory()->create(['name' => 'Fence Version One']);

    $processor = app(DiscoverySearchOutboxProcessor::class);
    $processor->process(50, DiscoverySurface::Institutions);

    $institution->update(['name' => 'Fence Version Two']);
    $processor->process(50, DiscoverySurface::Institutions);

    expect(($this->fakeTypesense->documents['institutions_v1'][(string) $institution->getKey()]['name'] ?? null))->toBe('Fence Version Two');

    $staleRow = DiscoverySearchOutbox::query()
        ->where('surface', 'institutions')
        ->where('record_id', (string) $institution->getKey())
        ->where('status', DiscoverySearchOutbox::STATUS_PENDING)
        ->oldest('created_at')
        ->first();

    if ($staleRow !== null) {
        DiscoverySearchOutbox::query()->where('id', $staleRow->id)->update([
            'status' => DiscoverySearchOutbox::STATUS_PROCESSING,
            'lease_token' => (string) Illuminate\Support\Str::uuid(),
            'lease_expires_at' => now()->addSeconds(120),
        ]);
    }

    $institution->update(['name' => 'Fence Version Three']);
    $processor->process(50, DiscoverySurface::Institutions);

    expect(($this->fakeTypesense->documents['institutions_v1'][(string) $institution->getKey()]['name'] ?? null))->toBe('Fence Version Two');

    if ($staleRow !== null) {
        DiscoverySearchOutbox::query()->where('id', $staleRow->id)->update([
            'lease_expires_at' => now()->subMinute(),
        ]);
    }

    $processor->process(50, DiscoverySurface::Institutions);

    expect(($this->fakeTypesense->documents['institutions_v1'][(string) $institution->getKey()]['name'] ?? null))->toBe('Fence Version Three');
});

it('does not claim rows under an active lease but reclaims expired leases', function (): void {
    $institution = Institution::factory()->create(['name' => 'Lease Institution']);

    $row = DiscoverySearchOutbox::query()
        ->where('record_id', (string) $institution->getKey())
        ->oldest('created_at')
        ->first();

    DiscoverySearchOutbox::query()->where('id', $row->id)->update([
        'status' => DiscoverySearchOutbox::STATUS_PROCESSING,
        'lease_token' => (string) Illuminate\Support\Str::uuid(),
        'lease_expires_at' => now()->addSeconds(120),
    ]);

    $processor = app(DiscoverySearchOutboxProcessor::class);
    $stats = $processor->process(50, DiscoverySurface::Institutions);

    expect($this->fakeTypesense->documents['institutions_v1'][(string) $institution->getKey()] ?? null)->toBeNull();

    DiscoverySearchOutbox::query()->where('id', $row->id)->update([
        'lease_expires_at' => now()->subMinute(),
    ]);

    $processor->process(50, DiscoverySurface::Institutions);

    expect($this->fakeTypesense->documents['institutions_v1'][(string) $institution->getKey()] ?? null)->not->toBeNull();
});

it('rebuilds a versioned collection, swaps the alias atomically, and rolls back', function (): void {
    Institution::factory()->create(['name' => 'Rebuild One']);
    Institution::factory()->create(['name' => 'Rebuild Two']);

    $provider = app(DiscoveryDocumentProvider::class);
    $fake = $this->fakeTypesense;
    $fake->createCollection($provider->schemaFor(DiscoverySurface::Institutions, 'institutions_v1_seed'));
    $fake->upsertAlias('institutions_v1', 'institutions_v1_seed');

    $this->artisan('discovery:rebuild-search-index', ['--surface' => 'institutions'])->assertSuccessful();

    $alias = $fake->aliases['institutions_v1'] ?? null;
    $expected = $provider->publicQuery(DiscoverySurface::Institutions)->count();

    expect($alias)->not->toBeNull()
        ->and($alias)->not->toBe('institutions_v1_seed')
        ->and(count($fake->documents[$alias] ?? []))->toBe($expected);

    $state = DiscoverySearchAliasState::query()->where('surface', 'institutions')->first();

    expect($state?->current_collection)->toBe($alias);

    $this->artisan('discovery:rollback-search-index', ['--surface' => 'institutions'])->assertSuccessful();

    expect($fake->aliases['institutions_v1'])->toBe('institutions_v1_seed');
});

it('refreshes per-surface readiness and fails closed when expired or degraded', function (): void {
    typesenseReadyFake($this->fakeTypesense);

    $readiness = app(DiscoverySearchReadiness::class);
    $readiness->refreshAll();

    foreach (DiscoverySurface::all() as $surface) {
        expect($readiness->isReady($surface))->toBeTrue();
    }

    $this->travel(91)->seconds();

    foreach (DiscoverySurface::all() as $surface) {
        expect($readiness->isReady($surface))->toBeFalse();
    }

    $this->travelBack();
    $this->fakeTypesense->collections['institutions_v1']['fields'] = [];

    expect($readiness->refreshSurface(DiscoverySurface::Institutions))->toBeFalse()
        ->and($readiness->isReady(DiscoverySurface::Institutions))->toBeFalse()
        ->and($readiness->refreshSurface(DiscoverySurface::Venues))->toBeTrue()
        ->and($readiness->isReady(DiscoverySurface::Venues))->toBeTrue();
});

it('validates gate candidates against PostgreSQL revisions with bounded refill', function (): void {
    typesenseReadyFake($this->fakeTypesense);
    app(DiscoverySearchReadiness::class)->refreshAll();
    typesenseGateSetup();

    $provider = app(DiscoveryDocumentProvider::class);
    $institutions = Institution::factory()->count(3)->create();

    $hits = [];

    foreach ($institutions as $index => $institution) {
        $document = $provider->documentFor($institution);
        $hits[] = ['document' => ['id' => (string) $institution->getKey(), 'document_revision' => $index === 1 ? 'stale-revision' : $document['document_revision']]];
    }

    $gate = app(DiscoverySearchGate::class);
    $ids = $gate->validatedIds(
        DiscoverySurface::Institutions,
        static fn (int $perPage, int $page): array => [
            'found' => 3,
            'hits' => array_slice($hits, ($page - 1) * $perPage, $perPage),
        ],
        Institution::makeAllSearchableQuery(),
        2,
    );

    expect($ids)->toBe([
        (string) $institutions[0]->getKey(),
        (string) $institutions[2]->getKey(),
    ]);
});

it('restarts on PostgreSQL when gate drift is material', function (): void {
    typesenseReadyFake($this->fakeTypesense);
    app(DiscoverySearchReadiness::class)->refreshAll();
    typesenseGateSetup();

    $institutions = Institution::factory()->count(12)->create();
    $hits = $institutions->map(static fn (Institution $institution): array => [
        'document' => ['id' => (string) $institution->getKey(), 'document_revision' => 'stale-revision'],
    ])->all();

    $gate = app(DiscoverySearchGate::class);
    $ids = $gate->validatedIds(
        DiscoverySurface::Institutions,
        static fn (int $perPage, int $page): array => [
            'found' => 12,
            'hits' => array_slice($hits, ($page - 1) * $perPage, $perPage),
        ],
        Institution::makeAllSearchableQuery(),
        5,
    );

    expect($ids)->toBeNull();
});

it('routes invalid queries without tripping the breaker and transport failures with tripping', function (): void {
    typesenseReadyFake($this->fakeTypesense);
    app(DiscoverySearchReadiness::class)->refreshAll();
    typesenseGateSetup();

    $gate = app(DiscoverySearchGate::class);
    $resolver = app(ScoutSearchEngineResolver::class);

    foreach (range(1, 3) as $attempt) {
        $ids = $gate->validatedIds(
            DiscoverySurface::Institutions,
            static function (): array {
                throw new RequestMalformed('Bad query.');
            },
            Institution::makeAllSearchableQuery(),
            5,
        );

        expect($ids)->toBeNull();
    }

    expect($resolver->admitRemoteSearch())->not->toBeNull();

    foreach (range(1, 3) as $attempt) {
        $gate->validatedIds(
            DiscoverySurface::Institutions,
            static function (): array {
                throw new RuntimeException('Connection refused.');
            },
            Institution::makeAllSearchableQuery(),
            5,
        );
    }

    expect($resolver->admitRemoteSearch())->toBeNull();
});

it('fails closed to PostgreSQL on the venue directory when the surface is not ready', function (): void {
    $venue = Venue::factory()->create(['name' => 'PG Fallback Venue']);

    $paginator = app(VenueDirectoryQuery::class)->paginate(
        'PG Fallback Venue',
        null,
        null,
        [],
        null,
        1,
        ['path' => '/', 'query' => []],
        12,
    );

    expect(array_map(static fn (Venue $item): string => (string) $item->getKey(), $paginator->items()))->toContain((string) $venue->getKey());
});

it('enqueues bulk records through the operations command', function (): void {
    $institution = Institution::factory()->create(['name' => 'Bulk Enqueue Institution']);

    DiscoverySearchOutbox::query()->where('record_id', (string) $institution->getKey())->delete();

    $this->artisan('discovery:enqueue-search-index', [
        'surface' => 'institutions',
        '--ids' => (string) $institution->getKey(),
    ])->assertSuccessful();

    expect(DiscoverySearchOutbox::query()
        ->where('record_id', (string) $institution->getKey())
        ->exists())->toBeTrue();
});

it('keeps scout searchableAs names on the versioned aliases', function (): void {
    $institution = Institution::factory()->create();

    config()->set('scout.driver', 'meilisearch');
    expect($institution->searchableAs())->toBe('institutions');
    config()->set('scout.driver', 'typesense');
    config()->set('scout.prefix', 'preview_');
    expect($institution->searchableAs())->toBe('preview_institutions_v1')
        ->and(app(DiscoveryDocumentProvider::class)->aliasFor(DiscoverySurface::Venues))->toBe('preview_venues_v1')
        ->and(app(DiscoverySearchEnqueuer::class)->enabled())->toBeTrue();
});
