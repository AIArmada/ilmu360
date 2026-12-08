<?php

declare(strict_types=1);

use App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Platform\Search\DiscoveryPageBounds;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('rejects an excessive offset before multiplying a hostile page number', function (): void {
    config()->set('discovery.pagination.max_offset', 12);

    expect(DiscoveryPageBounds::validate(0, 12))->toBe(1)
        ->and(DiscoveryPageBounds::validate(2, 12))->toBe(2)
        ->and(DiscoveryPageBounds::accessibleLastPage(10, 12))->toBe(2)
        ->and(fn (): int => DiscoveryPageBounds::validate(PHP_INT_MAX, 12))->toThrow(HttpException::class)
        ->and(fn () => app(EventDiscoveryCriteriaBuilder::class)->fromSearch(null, [], 12, 'time', page: 3))->toThrow(HttpException::class);
});

it('preserves the exact directory total while bounding numbered page requests', function (): void {
    config()->set('discovery.pagination.max_offset', 12);
    config()->set('discovery.search.driver', 'database');
    Institution::factory()->count(25)->create(['status' => 'verified']);

    $query = app(InstitutionDirectoryQuery::class);
    $page = $query->paginate(null, [], false, [], 2, ['path' => '/institusi', 'query' => []]);

    expect($page->total())->toBe(25)
        ->and($page->count())->toBe(12)
        ->and(DiscoveryPageBounds::accessibleLastPage($page->lastPage(), $page->perPage()))->toBe(2)
        ->and(fn () => $query->paginate(null, [], false, [], 3, ['path' => '/institusi', 'query' => []]))->toThrow(HttpException::class);
});

it('publishes the accessible last page in frontend directory metadata and rejects excessive offsets', function (): void {
    config()->set('discovery.pagination.max_offset', 12);
    config()->set('discovery.search.driver', 'database');
    Institution::factory()->count(25)->create(['status' => 'verified']);

    $this->getJson(route('api.client.institutions.index', ['page' => 2, 'per_page' => 12]))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 25)
        ->assertJsonPath('meta.pagination.max_page', 2);

    $this->getJson(route('api.client.institutions.index', ['page' => 3, 'per_page' => 12]))
        ->assertStatus(422);
});
