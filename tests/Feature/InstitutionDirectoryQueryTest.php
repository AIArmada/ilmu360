<?php

use App\Features\Institutions\Actions\SyncInstitutionNamesAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

function institutionDirectoryPaginationMeta(): array
{
    return [
        'path' => '/institusi',
        'query' => [],
    ];
}

it('paginates scoped direct institution search without resolving every matching id', function () {
    foreach (range(1, 15) as $index) {
        Institution::factory()->create([
            'name' => sprintf('Masjid Ujian %02d', $index),
            'status' => 'verified',
        ]);
    }

    $matchingIds = Institution::query()
        ->where('name', 'like', 'Masjid Ujian%')
        ->pluck('id')
        ->map(static fn (mixed $id): string => (string) $id)
        ->all();

    DB::enableQueryLog();
    DB::flushQueryLog();

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Masjid Ujian',
        locationIds: [],
        followedOnly: true,
        followingInstitutionIds: $matchingIds,
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    $queries = collect(DB::getQueryLog())->pluck('query');

    expect($paginator->total())->toBe(15)
        ->and($paginator->count())->toBe(12)
        ->and($queries->filter(
            static fn (string $query): bool => str_contains($query, 'select "institutions"."id" from'),
        ))->toBeEmpty()
        ->and($queries->filter(
            static fn (string $query): bool => str_contains($query, 'count(*) over ()'),
        ))->toBeEmpty()
        ->and($queries->filter(
            static fn (string $query): bool => str_contains($query, 'count(*) as "aggregate"'),
        ))->toHaveCount(1);
});

it('paginates unscoped direct institution search in PostgreSQL without loading all matching ids', function () {
    config()->set('discovery.search.driver', 'database');

    foreach (range(1, 15) as $index) {
        Institution::factory()->create([
            'name' => sprintf('Masjid Cache %02d', $index),
            'status' => 'verified',
        ]);
    }

    $firstPage = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Masjid Cache',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    DB::enableQueryLog();
    DB::flushQueryLog();

    $secondPage = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Masjid Cache',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 2,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    $queries = collect(DB::getQueryLog())->pluck('query');
    DB::disableQueryLog();

    expect($firstPage->total())->toBe(15)
        ->and($firstPage->count())->toBe(12)
        ->and($secondPage->total())->toBe(15)
        ->and($secondPage->count())->toBe(3)
        ->and(collect($firstPage->items())->pluck('id')->intersect(collect($secondPage->items())->pluck('id')))->toBeEmpty()
        ->and($queries->filter(
            static fn (string $query): bool => str_contains($query, 'select "institutions"."id" from'),
        ))->toBeEmpty();
});

it('falls back to fuzzy search when direct search has no matches', function () {
    Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Hidayh',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    expect($paginator->total())->toBe(1)
        ->and($paginator->items()[0]->name)->toBe('Masjid Al Hidayah');
});

it('applies location scope to direct search', function () {
    $selangor = createTestPackageGeography('Selangor Directory Scope', 'Petaling Directory Scope');
    $johor = createTestPackageGeography('Johor Directory Scope', 'Johor Bahru Directory Scope');

    $selangorInstitution = Institution::factory()->create([
        'name' => 'Masjid Ujian Lokasi Selangor',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($selangorInstitution, $selangor['address']);

    $johorInstitution = Institution::factory()->create([
        'name' => 'Masjid Ujian Lokasi Johor',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($johorInstitution, $johor['address']);

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Masjid Ujian Lokasi',
        locationIds: [
            'country_id' => (string) $selangor['country']->getKey(),
            'state_id' => (string) $selangor['state']->getKey(),
            'city_id' => null,
            'locality_id' => null,
            'area_ids' => [],
        ],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    expect($paginator->total())->toBe(1)
        ->and($paginator->items()[0]->name)->toBe('Masjid Ujian Lokasi Selangor');
});

it('preserves multi-word token matching', function () {
    Institution::factory()->create([
        'name' => 'Masjid Besi Putrajaya',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Pusat Komuniti Besi',
        'status' => 'verified',
    ]);

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'masjid besi',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    expect($paginator->total())->toBe(1)
        ->and($paginator->items()[0]->name)->toBe('Masjid Besi Putrajaya');
});

it('returns an empty page with the correct total beyond the last direct search page', function () {
    foreach (range(1, 3) as $index) {
        Institution::factory()->create([
            'name' => sprintf('Masjid Ujian Hujung %02d', $index),
            'status' => 'verified',
        ]);
    }

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Masjid Ujian Hujung',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 99,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    expect($paginator->total())->toBe(3)
        ->and($paginator->items())->toBeEmpty();
});

it('returns an empty page with the correct total beyond the last fuzzy search page', function () {
    Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Hidayh',
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 99,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    expect($paginator->total())->toBe(1)
        ->and($paginator->items())->toBeEmpty();
});

it('applies the followed institution scope before fuzzy candidate selection', function () {
    $followed = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Masjid Hidayah',
        'status' => 'verified',
    ]);

    $paginator = app(InstitutionDirectoryQuery::class)->paginate(
        search: 'Hidayh',
        locationIds: [],
        followedOnly: true,
        followingInstitutionIds: [(string) $followed->getKey()],
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    expect($paginator->total())->toBe(1)
        ->and($paginator->items()[0]->getKey())->toBe($followed->getKey());
});

it('records bounded directory page costs without logging the search text', function (): void {
    config()->set('discovery.performance_logging', true);
    config()->set('discovery.search.driver', 'database');
    Log::spy();

    $name = 'Private Search Telemetry Fixture';
    Institution::factory()->create(['name' => $name, 'status' => 'verified']);

    app(InstitutionDirectoryQuery::class)->paginate(
        search: $name,
        locationIds: [],
        followedOnly: false,
        followingInstitutionIds: [],
        page: 1,
        paginationMeta: institutionDirectoryPaginationMeta(),
    );

    Log::shouldHaveReceived('info')->with('Discovery directory page performance', Mockery::on(
        static fn (array $context): bool => $context['surface'] === 'institusi'
            && $context['engine'] === 'postgresql'
            && $context['page_query_ms'] >= 0
            && $context['count_ms'] >= 0
            && $context['hydrated_count'] === 1
            && $context['total'] === 1
            && $context['count_executed'] === false
            && $context['zero_results'] === false
            && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'Private Search Telemetry Fixture'),
    ))->once();
});

it('matches tokens across distinct institution aliases without correlated nickname scans', function (): void {
    $institution = Institution::factory()->create(['name' => 'Directory Alias Fixture', 'status' => 'verified']);
    app(SyncInstitutionNamesAction::class)->handle($institution, [
        ['full_name' => 'Quthub'],
        ['full_name' => 'Zalnuvik'],
    ]);
    $query = Institution::query()->whereKey($institution->getKey());
    $search = app(App\Features\Institutions\Services\InstitutionSearchService::class)->applyPublicSearch($query, 'Quthub Zalnuvik');

    expect($search->pluck('institutions.id')->all())->toBe([$institution->getKey()])
        ->and($search->toSql())->toContain('"institutions"."id" in (select "institution_id" from "institution_names"')
        ->not->toContain('"institutions"."id" = "institution_names"."institution_id"');
});

it('selects an exact ranked institution page and total without repeating the ranking scan', function (): void {
    config()->set('discovery.search.driver', 'database');
    $first = Institution::factory()->create(['name' => 'Masjid Al Hidayah Alpha', 'status' => 'verified']);
    $second = Institution::factory()->create(['name' => 'Masjid Al Hidayah Beta', 'status' => 'verified']);
    $directory = app(InstitutionDirectoryQuery::class);
    $paginate = fn (int $page) => $directory->paginate(
        search: 'Hidayh',
        locationIds: [],
        followedOnly: true,
        followingInstitutionIds: [(string) $first->getKey(), (string) $second->getKey()],
        page: $page,
        paginationMeta: institutionDirectoryPaginationMeta(),
        perPage: 1,
    );

    DB::enableQueryLog();

    try {
        DB::flushQueryLog();
        $page = $paginate(1);
        $ranked = collect(DB::getQueryLog())->pluck('query')
            ->filter(static fn (string $sql): bool => str_contains($sql, 'institution_alias_scores'));
        $next = $paginate(2);
        $empty = $paginate(3);
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }

    expect($page->total())->toBe(2)
        ->and($page->count())->toBe(1)
        ->and($next->total())->toBe(2)
        ->and($next->count())->toBe(1)
        ->and($page->items()[0]->getKey())->not->toBe($next->items()[0]->getKey())
        ->and($empty->total())->toBe(2)
        ->and($empty->items())->toBeEmpty()
        ->and($ranked)->toHaveCount(1)
        ->and($ranked->first())->toContain('count(*) over () as matching_total')
        ->and($page->items()[0]->getAttributes())->not->toHaveKey('matching_total')
        ->and($page->items()[0]->getRawOriginal())->not->toHaveKey('matching_total');
});
