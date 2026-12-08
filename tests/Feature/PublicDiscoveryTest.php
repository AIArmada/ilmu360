<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Platform\Search\PublicDiscovery;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;

it('paginates direct and fuzzy discovery within the authoritative SQL scope', function (string $search): void {
    Institution::factory()->create(['name' => 'Alpha Hidayah', 'status' => 'verified']);
    Institution::factory()->create(['name' => 'Beta Hidayah', 'status' => 'verified']);
    $third = Institution::factory()->create(['name' => 'Gamma Hidayah', 'status' => 'verified']);
    Institution::factory()->create(['name' => 'Hidden Hidayah', 'status' => 'rejected']);

    $request = Request::create('/api/v1/institutions', 'GET', ['search' => $search, 'page' => '2']);
    Paginator::currentPathResolver(static fn (): string => '/api/v1/institutions');
    $base = Institution::query()->where('institutions.status', 'verified');

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $paginator = app(PublicDiscovery::class)->paginate(
            request: $request,
            search: $search,
            perPage: 2,
            base: $base,
            directBase: (clone $base)->orderBy('institutions.name')->orderBy('institutions.id'),
            adapter: app(InstitutionSearchService::class),
            surface: 'institusi',
        );

        $queries = collect(DB::getQueryLog())->pluck('query');
    } finally {
        DB::disableQueryLog();
    }

    expect($paginator->total())->toBe(3)
        ->and($paginator->currentPage())->toBe(2)
        ->and($paginator->getPageName())->toBe('page')
        ->and($paginator->path())->toBe('/api/v1/institutions')
        ->and($paginator->url(1))->toContain('search='.$search)
        ->and(collect($paginator->items())->pluck('id')->all())->toBe([(string) $third->id])
        ->and($queries->filter(static fn (string $sql): bool => str_contains($sql, 'select "institutions"."id" from')))->toBeEmpty();
})->with(['Hidayah', 'Hidayh']);
