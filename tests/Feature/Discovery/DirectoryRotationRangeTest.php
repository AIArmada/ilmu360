<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Platform\Search\DirectoryRotation;

it('paginates the rank ring across both ranges without gaps or duplicates', function (): void {
    Institution::factory()->count(17)->create(['status' => 'verified']);
    $query = Institution::query()->where('institutions.status', 'verified');
    $expected = clone $query;
    DirectoryRotation::apply($expected, 'institutions.id', 'fixed-seed');
    $expectedIds = $expected->pluck('institutions.id')->all();
    $actual = [];

    foreach (range(1, 7) as $page) {
        $paginator = DirectoryRotation::paginate($query, 'institutions.id', 'fixed-seed', $page, 3, ['path' => '/institusi', 'query' => []], 'institusi');

        expect($paginator->total())->toBe(count($expectedIds));
        $actual = [...$actual, ...$paginator->getCollection()->pluck('id')->all()];
    }

    expect($actual)->toBe($expectedIds)->and(array_unique($actual))->toBe($actual);
});


it('preserves a continuation seed over midnight', function (): void {
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 23:59:00'));
    $seed = DirectoryRotation::continuationSeed(null);
    $pivot = DirectoryRotation::pivot($seed);
    $this->travel(2)->minutes();

    expect(DirectoryRotation::pivot(DirectoryRotation::continuationSeed($seed)))->toBe($pivot)
        ->and(DirectoryRotation::pivot(DirectoryRotation::continuationSeed(null)))->not->toBe($pivot);

    $this->travelBack();
});
