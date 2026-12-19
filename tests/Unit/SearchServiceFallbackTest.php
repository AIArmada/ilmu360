<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Persons\Enums\PersonNameType;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Api\InstitutionSearchCache;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Queries\PersonDirectoryQuery;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\References\Api\ReferenceQueries;
use App\Features\References\Api\ReferenceSearchCache;
use App\Features\References\Models\Reference;
use App\Features\References\Queries\ReferenceDirectoryQuery;
use App\Features\References\Services\ReferenceSearchService;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Database\SeedsTestBaseline;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseTruncation::class, SeedsTestBaseline::class);

beforeEach(function (): void {
    $request = app()->make('request');

    if ($request instanceof Request) {
        OwnerContext::setForRequest(null);
    }
});

function remoteAvailableEngineResolver(int $limit = 250): SearchEngineResolver
{
    return new readonly class($limit) implements SearchEngineResolver
    {
        public function __construct(private int $limit) {}

        public function activeDriver(): string
        {
            return 'typesense';
        }

        public function usesScout(): bool
        {
            return true;
        }

        public function usesTypesense(): bool
        {
            return true;
        }

        public function isRemoteEngineAvailable(): bool
        {
            return true;
        }

        public function admitRemoteSearch(): string
        {
            return 'test-admission';
        }

        public function recordRemoteSuccess(string $admission): void {}

        public function recordRemoteFailure(string $admission): void {}

        public function resultLimit(): int
        {
            return $this->limit;
        }
    };
}

function makeFailingPersonSearchService(int $limit = 250): PersonSearchService
{
    return new class(app(PersonWorkflow::class), app(PersonSearchCache::class), remoteAvailableEngineResolver($limit), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }
    };
}

function makeFailingInstitutionSearchService(int $limit = 250): InstitutionSearchService
{
    return new class(app(InstitutionSearchCache::class), remoteAvailableEngineResolver($limit), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends InstitutionSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }
    };
}

function makeFailingReferenceSearchService(int $limit = 250): ReferenceSearchService
{
    return new class(app(ReferenceSearchCache::class), app(PersonLookup::class), remoteAvailableEngineResolver($limit), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends ReferenceSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }
    };
}

it('falls back to the local person search index when typesense lookup fails', function () {
    $person = Person::factory()->create([
        'name' => 'Nurul Akma',
        'status' => 'verified',
    ]);

    $baseService = app(PersonSearchService::class);
    $baseService->syncPersonRecord($person);

    $service = makeFailingPersonSearchService();

    $ids = $service->publicSearchIds($person->name);
    $queryIds = $service->applyIndexedSearch(Person::query()->where('status', 'verified'), $person->name)
        ->pluck('persons.id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    expect($ids)->toContain((string) $person->id)
        ->and($queryIds)->toContain((string) $person->id);
});

it('finds an unindexed person through an alternate name', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad',
        'family_name' => 'Rani',
        'status' => 'verified',
    ]);

    app(AIArmada\Persons\Features\Identity\Actions\SavePersonName::class)->create($person, [
        'name_type' => PersonNameType::Display,
        'full_name' => 'Ahmad Dusuki Abdul Rani',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    DB::table('persons')->where('id', $person->getKey())->update(['searchable_name' => null]);
    DB::table('person_search_terms')->where('person_id', $person->getKey())->delete();

    $service = app(PersonSearchService::class);
    $service->bustPublicSearchCache();

    expect($service->publicSearchIds('dus'))->toContain((string) $person->getKey());
});

it('falls back to local person fuzzy search when typesense lookup fails', function () {
    $person = Person::factory()->create([
        'name' => 'Samad Al-Bakri',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);

    $service = makeFailingPersonSearchService();

    expect($service->publicFuzzySearchIds('Smad'))->toContain((string) $person->id);
});

it('normalizes a combined person search name only once', function () {
    expect(app(PersonSearchService::class)->buildSearchableName('Ustaz Ahmad, PhD Ahmad'))
        ->toBe('ustaz ahmad phd ahmad');
});

it('refreshes the person search index when middle or family names change', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad',
        'middle_name' => null,
        'family_name' => null,
        'status' => 'verified',
    ]);

    DB::table('persons')->where('id', $person->getKey())->update(['searchable_name' => 'stale value']);

    $person = Person::query()->findOrFail($person->getKey());

    $person->update([
        'middle_name' => 'Ibn',
        'family_name' => 'Rahman',
    ]);

    expect(DB::table('persons')->where('id', $person->getKey())->value('searchable_name'))
        ->toBe('ahmad ibn rahman ahmad')
        ->and(DB::table('person_search_terms')
            ->where('person_id', $person->getKey())
            ->pluck('term')->all())->toEqualCanonicalizing(['ahmad', 'ibn', 'rahman']);
});

it('can score a person when the local searchable name is empty', function () {
    $person = Person::factory()->create([
        'name' => 'Amin Idris',
        'family_name' => 'Hassan',
        'middle_name' => 'Abu',
        'status' => 'verified',
    ]);

    DB::table('persons')->where('id', $person->getKey())->update(['searchable_name' => null]);

    $service = makeFailingPersonSearchService();
    $service->bustPublicSearchCache();

    Model::preventAccessingMissingAttributes();

    try {
        expect($service->publicFuzzySearchIds('Amin'))->toContain((string) $person->id);
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }
});

it('keeps transposed person typos reachable through fallback candidate filtering', function () {
    $person = Person::factory()->create([
        'name' => 'Ahmad Fauzi',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);

    $service = makeFailingPersonSearchService();

    expect($service->publicFuzzySearchIds('Ahmda'))->toContain((string) $person->id);
});

it('keeps exact person fuzzy matches ahead of lower-scoring fallback candidates', function () {
    $baseService = app(PersonSearchService::class);

    foreach (range(1, 5) as $index) {
        Person::factory()->create([
            'name' => "Samadx Alpha {$index}",
            'status' => 'verified',
        ]);
    }

    $exactPerson = Person::factory()->create([
        'name' => 'Samadx',
        'status' => 'verified',
    ]);

    $baseService->syncPersonRecord($exactPerson);

    $service = makeFailingPersonSearchService(5);

    expect($service->publicFuzzySearchIds('Samadx'))->toContain((string) $exactPerson->id);
});

it('falls back to database institution search when typesense lookup fails', function () {
    $institution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
            'description' => 'Pusat komuniti',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    $service = makeFailingInstitutionSearchService();

    $ids = $service->publicSearchIds('Masjid Biru');
    $queryIds = $service->applySearch(Institution::query()->where('status', 'verified'), 'Masjid Biru')
        ->pluck('institutions.id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    expect($ids)->toContain((string) $institution->id)
        ->and($queryIds)->toContain((string) $institution->id);
});

it('falls back to database institution fuzzy search when typesense lookup fails', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'description' => 'Kuliah dan komuniti',
        'status' => 'verified',
    ]);

    $service = makeFailingInstitutionSearchService();

    expect($service->publicFuzzySearchIds('Hidayh'))->toContain((string) $institution->id);
});

it('binds all institution name ordering parameters for multi-word fuzzy searches', function () {
    $institution = Institution::factory()->create([
        'name' => 'Batu Pahat',
        'status' => 'verified',
    ]);

    config()->set('scout.driver', 'collection');
    $service = app(InstitutionSearchService::class);

    expect($service->publicFuzzySearchIds('batu pahat'))
        ->toContain((string) $institution->id);
});

it('keeps transposed institution typos reachable through fallback candidate filtering', function () {
    $institution = Institution::factory()->create([
        'name' => 'Pusat Ahmad',
        'description' => 'Kuliah dan komuniti',
        'status' => 'verified',
    ]);

    $service = makeFailingInstitutionSearchService();

    expect($service->publicFuzzySearchIds('Ahmda'))->toContain((string) $institution->id);
});

it('keeps exact institution fuzzy matches ahead of lower-scoring fallback candidates', function () {
    foreach (range(1, 5) as $index) {
        Institution::factory()->create([
            'name' => "Samadx Alpha {$index}",
            'description' => 'Kuliah dan komuniti',
            'status' => 'verified',
        ]);
    }

    $exactInstitution = Institution::factory()->create([
        'name' => 'Samadx',
        'description' => 'Kuliah dan komuniti',
        'status' => 'verified',
    ]);

    $service = makeFailingInstitutionSearchService(5);

    expect($service->publicFuzzySearchIds('Samadx'))->toContain((string) $exactInstitution->id);
});

it('uses the local person search index when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $person = Person::factory()->create([
        'name' => 'Nurul Akma',
        'status' => 'verified',
    ]);

    $hiddenPerson = Person::factory()->create([
        'name' => 'Nurul Akma Hidden',
        'status' => 'rejected',
    ]);

    $service = app(PersonSearchService::class);
    $service->syncPersonRecord($person);

    expect($service->publicSearchIds($person->name))->toContain((string) $person->id)
        ->not->toContain((string) $hiddenPerson->id);
});

it('keeps token-order-insensitive person search when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $person = Person::factory()->create([
        'name' => 'Nurul Akma',
        'status' => 'verified',
    ]);

    $service = app(PersonSearchService::class);
    $service->syncPersonRecord($person);

    expect($service->publicSearchIds($person->name))->toContain((string) $person->id);
});

it('keeps local fuzzy person search when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $person = Person::factory()->create([
        'name' => 'Samad Al-Bakri',
        'status' => 'verified',
    ]);

    $hiddenPerson = Person::factory()->create([
        'name' => 'Samad Hidden',
        'status' => 'rejected',
    ]);

    $service = app(PersonSearchService::class);
    $service->syncPersonRecord($person);

    expect($service->publicFuzzySearchIds('Smad'))->toContain((string) $person->id)
        ->not->toContain((string) $hiddenPerson->id);
});

it('uses scout database search for institutions when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $institution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
            'description' => 'Pusat komuniti',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    $hiddenInstitution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Hidden',
            'description' => 'Pusat komuniti',
            'status' => 'rejected',
        ]);

    $hiddenInstitution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    $service = app(InstitutionSearchService::class);

    expect($service->publicSearchIds('Masjid Biru'))->toContain((string) $institution->id)
        ->not->toContain((string) $hiddenInstitution->id);
});

it('keeps split-token institution search when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
        'description' => 'Pusat komuniti',
        'status' => 'verified',
    ]);

    $service = app(InstitutionSearchService::class);

    expect($service->publicSearchIds('Sultan Aziz'))->toContain((string) $institution->id);
});

it('keeps local fuzzy institution search when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'description' => 'Kuliah dan komuniti',
        'status' => 'verified',
    ]);

    $hiddenInstitution = Institution::factory()->create([
        'name' => 'Masjid Hidden',
        'description' => 'Kuliah dan komuniti',
        'status' => 'rejected',
    ]);

    $service = app(InstitutionSearchService::class);

    expect($service->publicFuzzySearchIds('Hidayh'))->toContain((string) $institution->id)
        ->not->toContain((string) $hiddenInstitution->id);
});

it('resolves the same person ids for public and scoped search flows when the scope matches', function () {
    config()->set('scout.driver', 'collection');

    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    Person::factory()->create([
        'name' => 'Aisyah Hidden',
        'status' => 'rejected',
    ]);

    $service = app(PersonSearchService::class);
    $service->syncPersonRecord($person);

    $publicIds = $service->resolvedPublicSearchIds('Aisyh');
    $scopedIds = $service->scopedSearchIds(
        Person::query()->active()->where('status', 'verified'),
        'Aisyh',
    );

    expect($publicIds)->toBe($scopedIds)
        ->toContain((string) $person->id);
});

it('resolves the same institution ids for public and scoped search flows when the scope matches', function () {
    config()->set('scout.driver', 'collection');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'description' => 'Kuliah dan komuniti',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Masjid Hidden',
        'description' => 'Kuliah dan komuniti',
        'status' => 'rejected',
    ]);

    $service = app(InstitutionSearchService::class);

    $publicIds = $service->resolvedPublicSearchIds('Hidayh');
    $scopedIds = $service->scopedSearchIds(
        Institution::query()->active()->where('status', 'verified'),
        'Hidayh',
    );

    expect($publicIds)->toBe($scopedIds)
        ->toContain((string) $institution->id);
});

it('resolves the same reference ids for public and scoped search flows when the scope matches', function () {
    config()->set('scout.driver', 'collection');

    $reference = Reference::factory()->create([
        'title' => 'Bulugh al-Maram',
        'description' => 'Syarahan fiqh dan hadith',
        'status' => 'verified',
    ]);

    Reference::factory()->create([
        'title' => 'Bulugh Hidden',
        'status' => 'rejected',
    ]);

    $service = app(ReferenceSearchService::class);

    $publicIds = $service->resolvedPublicSearchIds('Bulugh al Mram');
    $scopedIds = $service->scopedSearchIds(
        Reference::query()->active()->where('status', 'verified'),
        'Bulugh al Mram',
    );

    expect($publicIds)->toBe($scopedIds)
        ->toContain((string) $reference->id);
});

it('falls back to database reference search when typesense lookup fails', function () {
    $reference = Reference::factory()->create([
        'title' => 'Riyadus Solihin',
        'description' => 'Himpunan hadith',
        'slug' => 'riyadus-solihin',
        'status' => 'verified',
    ]);

    $service = makeFailingReferenceSearchService();

    expect($service->publicSearchIds('himpunan hadith'))->toContain((string) $reference->id);
});

it('falls back to database reference fuzzy search when typesense lookup fails', function () {
    $reference = Reference::factory()->create([
        'title' => 'Bulugh al-Maram',
        'status' => 'verified',
    ]);

    $service = makeFailingReferenceSearchService();

    expect($service->publicFuzzySearchIds('Bulugh al Mram'))->toContain((string) $reference->id);
});

it('keeps split-token reference search when the database driver is configured', function () {
    config()->set('scout.driver', 'database');

    $reference = Reference::factory()->create([
        'title' => 'Bulugh al-Maram',
        'status' => 'verified',
    ]);

    $service = app(ReferenceSearchService::class);

    expect($service->publicSearchIds('Bulugh Maram'))->toContain((string) $reference->id);
});

it('applies the public institution search strategy to a scoped query', function () {
    config()->set('scout.driver', 'collection');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Biru',
        'status' => 'verified',
    ]);

    $hiddenInstitution = Institution::factory()->create([
        'name' => 'Masjid Biru Hidden',
        'status' => 'rejected',
    ]);

    $ids = app(InstitutionSearchService::class)
        ->applyPublicSearch(Institution::query()->where('status', 'verified'), 'Masjid Biru')
        ->pluck('institutions.id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    expect($ids)->toContain((string) $institution->id)
        ->not->toContain((string) $hiddenInstitution->id);
});

it('uses authoritative database search for a scoped public institution query even when typesense is available', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Biru',
        'status' => 'verified',
    ]);

    $service = makeFailingInstitutionSearchService();

    $ids = $service->applyPublicSearch(Institution::query(), 'Masjid Biru')
        ->pluck('institutions.id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    expect($ids)->toContain((string) $institution->id);
});

it('passes the public status filter to typesense institution search', function () {
    config([
        'scout.driver' => 'typesense',
        'discovery.search.driver' => 'typesense',
        'discovery.typesense.enabled' => true,
        'discovery.typesense.outbox_enabled' => true,
        'discovery.cache.store' => 'array',
    ]);
    Illuminate\Support\Facades\Cache::store('array')->put('discovery:typesense:readiness:institutions', [
        'ready' => true,
        'expires_at' => now()->addMinute()->timestamp,
    ], 60);
    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $engine = Mockery::mock(Laravel\Scout\Engines\TypesenseEngine::class)->makePartial();
    app(Laravel\Scout\EngineManager::class)->extend('typesense', static fn (): object => $engine);
    $capturedOptions = [];
    $engine->shouldReceive('paginate')->once()->andReturnUsing(static function (Laravel\Scout\Builder $builder) use (&$capturedOptions): array {
        $capturedOptions = $builder->options;

        return ['found' => 0, 'hits' => []];
    });

    $service = app(InstitutionSearchService::class);
    $service->applyPublicSearch(Institution::query(), 'Masjid Biru');
    expect($capturedOptions)->toBeEmpty();

    $service->bustPublicSearchCache();
    expect($service->remotePublicSearchIds('Masjid Biru'))->toBe(['ids' => [], 'reason' => 'remote_selected'])
        ->and($capturedOptions)->toMatchArray([
            'num_typos' => 0,
            'filter_by' => 'status:=[verified,pending]',
        ]);
});

it('logs only exception types and aggregate routing diagnostics when remote directory searches fail', function () {
    config()->set('discovery.performance_logging', true);
    Log::spy();

    $search = 'Confidential search fixture';
    $person = makeFailingPersonSearchService();
    $institution = makeFailingInstitutionSearchService();
    $reference = makeFailingReferenceSearchService();

    $person->bustPublicSearchCache();
    $institution->bustPublicSearchCache();
    $reference->bustPublicSearchCache();

    $person->publicSearchIds($search);
    $institution->publicSearchIds($search);
    $reference->publicSearchIds($search);

    foreach (['Person' => 'penceramah', 'Institution' => 'institusi', 'Reference' => 'rujukan'] as $surface => $directory) {
        Log::shouldHaveReceived('warning')->with(
            Mockery::on(static fn (string $message): bool => str_starts_with($message, $surface.' Scout public search failed')),
            ['exception_type' => RuntimeException::class],
        )->once();

        Log::shouldHaveReceived('info')->with(
            'Discovery directory candidate performance',
            Mockery::on(static fn (array $context): bool => isset($context['candidate_ms'])
                && is_numeric($context['candidate_ms'])
                && $context['candidate_ms'] >= 0
                && array_diff_key($context, ['candidate_ms' => true]) === [
                    'surface' => $directory,
                    'mode' => 'direct',
                    'engine' => 'postgresql',
                    'routing_reason' => 'remote_error',
                    'candidate_count' => 0,
                    'fallback' => true,
                    'zero_candidates' => true,
                ]),
        )->once();
    }
});

it('does not send person searches to scout when the discovery database driver overrides typesense', function () {
    config()->set('scout.driver', 'collection');
    $person = Person::factory()->create([
        'name' => 'Local Discovery Override',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);
    app(PersonSearchService::class)->bustPublicSearchCache();

    config()->set('scout.driver', 'typesense');
    config()->set('discovery.search.driver', 'database');

    $service = new class(app(PersonWorkflow::class), app(PersonSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        public int $scoutCalls = 0;

        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            $this->scoutCalls++;

            return [];
        }
    };

    expect($service->publicSearchIds('Local Discovery Override'))->toContain((string) $person->getKey())
        ->and($service->scoutCalls)->toBe(0);
});

it('never caches remote institution candidate ids or masks them with a local cache hit', function (): void {
    $search = 'isolated candidate cache';
    $cache = app(InstitutionSearchCache::class);
    $cache->bumpPublicSearchVersion();
    $cache->rememberPublicSearchIds($search, static fn (): array => ['local-direct']);
    $cache->rememberPublicFuzzySearchIds($search, static fn (): array => ['local-fuzzy']);

    $service = new class($cache, remoteAvailableEngineResolver(), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends InstitutionSearchService
    {
        public int $calls = 0;

        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            return ['remote-'.(++$this->calls)];
        }
    };

    expect($service->publicSearchIds($search))->toBe(['remote-1'])
        ->and($service->publicSearchIds($search))->toBe(['remote-2'])
        ->and($service->publicFuzzySearchIds($search))->toBe(['remote-3'])
        ->and($service->publicFuzzySearchIds($search))->toBe(['remote-4'])
        ->and($cache->rememberPublicSearchIds($search, static fn (): array => []))->toBe(['local-direct'])
        ->and($cache->rememberPublicFuzzySearchIds($search, static fn (): array => []))->toBe(['local-fuzzy']);
});

it('records the existing empty remote person fallback without changing local eligibility', function (): void {
    $person = Person::factory()->create(['name' => 'Zalnuvik Telemetry', 'status' => 'verified']);
    app(PersonSearchService::class)->syncPersonRecord($person);

    $service = new class(app(PersonWorkflow::class), app(PersonSearchCache::class), remoteAvailableEngineResolver(), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            return [];
        }
    };

    config()->set('discovery.performance_logging', true);
    Log::spy();

    expect($service->publicSearchIds('Zalnuvik Telemetry'))->toContain((string) $person->getKey());

    Log::shouldHaveReceived('info')->with(
        'Discovery directory candidate performance',
        Mockery::on(static fn (array $context): bool => isset($context['candidate_ms'])
            && is_numeric($context['candidate_ms'])
            && $context['candidate_ms'] >= 0
            && array_diff_key($context, ['candidate_ms' => true]) === [
                'surface' => 'penceramah',
                'mode' => 'direct',
                'engine' => 'postgresql',
                'routing_reason' => 'remote_empty',
                'candidate_count' => 1,
                'fallback' => true,
                'zero_candidates' => false,
            ]),
    )->once();
});

it('keeps remote directory failure fallback inside scoped SQL pagination', function (): void {
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    Person::factory()->count(4)->create(['name' => 'BoundedRemotePerson', 'status' => 'verified', 'speaker_status' => 'active']);
    Institution::factory()->count(4)->create(['name' => 'BoundedRemoteInstitution', 'status' => 'verified']);
    Reference::factory()->count(4)->create(['title' => 'BoundedRemoteReference', 'status' => 'verified', 'published_at' => now()]);

    $personService = makeFailingPersonSearchService();
    $institutionService = makeFailingInstitutionSearchService();
    $persons = new PersonDirectoryQuery($personService, app(EventScheduleReads::class));
    $institutions = new InstitutionDirectoryQuery($institutionService, app(EventScheduleReads::class));
    $references = new ReferenceDirectoryQuery(makeFailingReferenceSearchService(), app(ReferenceQueries::class), app(EventScheduleReads::class));

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $personPage = $persons->paginate('BoundedRemotePerson', null, null, null, null, false, false, [], 1, ['path' => '/penceramah', 'query' => []], perPage: 2);
        $institutionPage = $institutions->paginate('BoundedRemoteInstitution', [], false, [], 1, ['path' => '/institusi', 'query' => []], perPage: 2);
        $referencePage = $references->paginate('BoundedRemoteReference', false, [], 1, ['path' => '/rujukan', 'query' => []], perPage: 2);
        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
    }

    $matchingIdQueries = $queries->filter(static fn (string $sql): bool => preg_match('/^select "(persons|institutions|references)"\."id" from "/', $sql) === 1
        && (str_contains($sql, ' like ') || str_contains($sql, ' ilike ') || str_contains($sql, 'person_search_terms') || str_contains($sql, 'strict_word_similarity')));

    expect($personPage->total())->toBe(4)
        ->and($personPage->count())->toBe(2)
        ->and($institutionPage->total())->toBe(4)
        ->and($institutionPage->count())->toBe(2)
        ->and($referencePage->total())->toBe(4)
        ->and($referencePage->count())->toBe(2)
        ->and($matchingIdQueries)->toHaveCount(1)
        ->and($matchingIdQueries->every(static fn (string $sql): bool => str_starts_with($sql, 'select "references"."id" from "references"')
            && preg_match('/\blimit 2\b/i', $sql) === 1))->toBeTrue();
});
