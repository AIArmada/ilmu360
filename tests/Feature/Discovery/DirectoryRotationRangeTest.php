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
