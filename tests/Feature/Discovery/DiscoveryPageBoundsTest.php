<?php

declare(strict_types=1);

use App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Features\Persons\Models\Person;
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

it('continues both rotated API directories beyond the numbered page cap across midnight', function (string $routeName): void {
    config()->set('discovery.pagination.max_offset', 2);
    config()->set('discovery.search.driver', 'database');

    if ($routeName === 'api.client.institutions.index') {
        Institution::factory()->count(7)->create(['status' => 'verified']);
    } else {
        Person::factory()->count(7)->create(['status' => 'verified', 'speaker_status' => 'active']);
    }

    $this->travelTo(Carbon\CarbonImmutable::parse('2026-12-08 23:59:00'));
    $first = $this->getJson(route($routeName, ['per_page' => 2]))->assertOk();
    $seed = $first->json('meta.pagination.directory_seed');
    $cursor = $first->json('meta.pagination.next_cursor');

    expect($cursor)->toBeString();
    $this->travel(2)->minutes();

    $actual = collect($first->json('data'))->pluck('id')->all();

    foreach (range(2, 4) as $page) {
        $response = $this->getJson(route($routeName, [
            'per_page' => 2,
            'directory_seed' => $seed,
            'directory_cursor' => $cursor,
        ]))->assertOk()->assertJsonPath('meta.pagination.page', $page)
            ->assertJsonPath('meta.pagination.total', 7);

        $actual = [...$actual, ...collect($response->json('data'))->pluck('id')->all()];
        $cursor = $response->json('meta.pagination.next_cursor');
    }

    expect($actual)->toHaveCount(7)
        ->and(array_unique($actual))->toBe($actual)
        ->and($cursor)->toBeNull();

    $this->getJson(route($routeName, [
        'per_page' => 2,
        'directory_seed' => $seed,
        'directory_cursor' => $first->json('meta.pagination.next_cursor'),
        'page' => 1,
    ]))->assertUnprocessable();

    $this->getJson(route($routeName, [
        'per_page' => 2,
        'directory_seed' => $seed,
        'directory_cursor' => 'tampered',
    ]))->assertUnprocessable();

    $this->travelBack();
})->with(['api.client.institutions.index', 'api.client.persons.index']);
