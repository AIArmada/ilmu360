<?php

declare(strict_types=1);

use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Platform\Search\DirectoryRotation;
use Illuminate\Validation\ValidationException;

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
    $this->travelTo(Carbon\CarbonImmutable::parse('2026-12-08 23:59:00'));
    $seed = DirectoryRotation::continuationSeed(null);
    $pivot = DirectoryRotation::pivot($seed);
    $this->travel(2)->minutes();

    expect(DirectoryRotation::pivot(DirectoryRotation::continuationSeed($seed)))->toBe($pivot)
        ->and(DirectoryRotation::pivot(DirectoryRotation::continuationSeed(null)))->not->toBe($pivot);

    $this->travelBack();
});

it('continues filtered rank traversal beyond the numbered offset limit and rejects changed scope', function (): void {
    config()->set('discovery.pagination.max_offset', 3);
    Institution::factory()->count(17)->create(['status' => 'verified']);
    Institution::factory()->count(4)->create(['status' => 'pending']);
    $query = Institution::query()->where('institutions.status', 'verified');
    $expected = clone $query;
    DirectoryRotation::apply($expected, 'institutions.id', 'fixed-seed');
    $expectedIds = $expected->pluck('institutions.id')->all();
    $meta = ['path' => '/institusi', 'query' => []];
    $cursor = null;
    $actual = [];

    foreach (range(1, 6) as $page) {
        $result = DirectoryRotation::paginateWithContinuation($query, 'institutions.id', 'fixed-seed', 1, 3, $meta, 'institusi', $cursor, null);
        $paginator = $result['paginator'];
        expect($paginator->total())->toBe(count($expectedIds))
            ->and($paginator->currentPage())->toBe($page);
        $actual = [...$actual, ...$paginator->getCollection()->pluck('id')->all()];
        $cursor = $result['next_cursor'];

        if ($page === 1) {
            expect($cursor)->toBeString()
                ->and(fn () => DirectoryRotation::paginateWithContinuation($query, 'institutions.id', 'changed-seed', 1, 3, $meta, 'institusi', $cursor, null))->toThrow(ValidationException::class)
                ->and(fn () => DirectoryRotation::paginateWithContinuation($query, 'institutions.id', 'fixed-seed', 1, 3, $meta, 'institusi', $cursor, 'another-actor'))->toThrow(ValidationException::class)
                ->and(fn () => DirectoryRotation::paginateWithContinuation($query, 'institutions.id', 'fixed-seed', 1, 2, $meta, 'institusi', $cursor, null))->toThrow(ValidationException::class)
                ->and(fn () => DirectoryRotation::paginateWithContinuation($query, 'institutions.id', 'fixed-seed', 1, 3, $meta, 'institusi', 'tampered', null))->toThrow(ValidationException::class);
            $changed = Institution::query()->where('institutions.status', 'pending');
            expect(fn () => DirectoryRotation::paginateWithContinuation($changed, 'institutions.id', 'fixed-seed', 1, 3, $meta, 'institusi', $cursor, null))->toThrow(ValidationException::class);
        }
    }

    expect($actual)->toBe($expectedIds)
        ->and(array_unique($actual))->toBe($actual)
        ->and($cursor)->toBeNull();
});

it('shares the daily rank order across model scopes and explicit continuation seeds', function (): void {
    $this->travelTo(Carbon\CarbonImmutable::parse('2026-12-08 23:59:00'));
    Institution::factory()->count(16)->create(['status' => 'verified']);
    Person::factory()->count(16)->create(['status' => 'verified', 'speaker_status' => 'active']);
    $seed = DirectoryRotation::continuationSeed(null);

    $institutions = Institution::query()->publicDirectoryOrder()->pluck('id')->all();
    $persons = Person::query()->publicDirectoryOrder()->pluck('id')->all();
    $this->travel(2)->minutes();

    expect(Institution::query()->publicDirectoryOrder($seed)->pluck('id')->all())->toBe($institutions)
        ->and(Person::query()->publicDirectoryOrder($seed)->pluck('id')->all())->toBe($persons)
        ->and(DirectoryRotation::continuationSeed(null))->not->toBe($seed);

    $this->travelBack();
});
