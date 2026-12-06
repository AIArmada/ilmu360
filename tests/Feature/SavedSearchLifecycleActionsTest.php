<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Features\UserPreferences\Models\SavedSearch;
use App\Features\SavedSearches\Api\SavedSearchCommands;
use App\Features\SavedSearches\Exceptions\SavedSearchLimitReachedException;
use App\Models\User;
use Database\Factories\SavedSearchFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

it('deletes only searches matching both owner type and owner identity', function (): void {
    $owner = User::factory()->create();
    $owned = SavedSearchFactory::new()->create(['user_id' => $owner->getKey()]);
    $otherOwner = SavedSearchFactory::new()->create();
    $otherType = SavedSearchFactory::new()->create([
        'user_type' => 'another-owner-type',
        'user_id' => $owner->getKey(),
    ]);

    app(SavedSearchCommands::class)->deleteOwner($owner->getMorphClass(), (string) $owner->getKey());

    $this->assertModelMissing($owned);
    $this->assertModelExists($otherOwner);
    $this->assertModelExists($otherType);
});

it('deletes every owned search across multiple chunks without affecting other owners', function (): void {
    $owner = User::factory()->create();
    $otherOwner = SavedSearchFactory::new()->create();
    $otherType = SavedSearchFactory::new()->create([
        'user_type' => 'another-owner-type',
        'user_id' => $owner->getKey(),
    ]);

    SavedSearchFactory::new()->count(1001)->create([
        'user_id' => $owner->getKey(),
        'user_type' => $owner->getMorphClass(),
    ]);

    app(SavedSearchCommands::class)->deleteOwner($owner->getMorphClass(), (string) $owner->getKey());

    expect(SavedSearch::query()
        ->where('user_type', $owner->getMorphClass())
        ->where('user_id', $owner->getKey())
        ->count())->toBe(0);
    $this->assertModelExists($otherOwner);
    $this->assertModelExists($otherType);
});

it('restores the original attributes and timestamps without replaying creation events', function (): void {
    $savedSearch = SavedSearchFactory::new()->create([
        'name' => 'Restored search',
        'query' => 'kuliah',
        'created_at' => '2025-01-02 03:00:00',
        'updated_at' => '2025-02-03 04:00:00',
    ])->refresh();
    $attributes = $savedSearch->getRawOriginal();
    $snapshot = $savedSearch->attributesToArray();
    $savedSearch->delete();
    $eventName = 'eloquent.creating: '.SavedSearch::class;
    Event::fake([$eventName]);

    app(SavedSearchCommands::class)->restore((string) $savedSearch->user_type, (string) $savedSearch->user_id, [$snapshot]);

    $restored = SavedSearch::query()->findOrFail($savedSearch->getKey());
    expect(Arr::except($restored->getRawOriginal(), ['created_at', 'updated_at']))
        ->toBe(Arr::except($attributes, ['created_at', 'updated_at']))
        ->and($restored->created_at?->toISOString())->toBe('2025-01-02T03:00:00.000000Z')
        ->and($restored->updated_at?->toISOString())->toBe('2025-02-03T04:00:00.000000Z');
    Event::assertNotDispatched($eventName);
});

it('enforces the saved search limit at the locked account boundary', function (): void {
    $owner = User::factory()->create();
    SavedSearchFactory::new()->count(9)->create(['user_id' => $owner->getKey(), 'user_type' => $owner->getMorphClass()]);
    $commands = app(SavedSearchCommands::class);
    $data = ['name' => 'Another search', 'notify' => 'daily'];

    $commands->create($owner->getMorphClass(), (string) $owner->getKey(), $data);

    expect(fn () => $commands->create($owner->getMorphClass(), (string) $owner->getKey(), $data))
        ->toThrow(SavedSearchLimitReachedException::class)
        ->and(SavedSearch::query()->where('user_id', $owner->getKey())->count())->toBe(10);
});

it('validates the resulting saved search location on partial updates', function (): void {
    $owner = User::factory()->create();
    $search = SavedSearchFactory::new()->create([
        'user_id' => $owner->getKey(),
        'user_type' => $owner->getMorphClass(),
        'radius_km' => null,
        'lat' => null,
        'lng' => null,
    ]);
    $commands = app(SavedSearchCommands::class);
    $ownerId = (string) $owner->getKey();
    $searchId = (string) $search->getKey();

    expect(fn () => $commands->update($owner->getMorphClass(), $ownerId, $searchId, ['radius_km' => 25]))
        ->toThrow(ValidationException::class);

    $commands->update($owner->getMorphClass(), $ownerId, $searchId, ['radius_km' => 25, 'lat' => 3.139, 'lng' => 101.6869]);

    expect(fn () => $commands->update($owner->getMorphClass(), $ownerId, $searchId, ['lat' => null]))
        ->toThrow(ValidationException::class)
        ->and($search->refresh()->lat)->toBe(3.139)
        ->and($search->radius_km)->toBe(25);

    $commands->update($owner->getMorphClass(), $ownerId, $searchId, ['radius_km' => 50]);
    expect($search->refresh()->radius_km)->toBe(50);

    $commands->update($owner->getMorphClass(), $ownerId, $searchId, ['radius_km' => null, 'lat' => null, 'lng' => null]);
    expect($search->refresh()->radius_km)->toBeNull()
        ->and($search->lat)->toBeNull()
        ->and($search->lng)->toBeNull();
});

it('rejects invalid direct saved search updates without persisting any attributes', function (array $attributes): void {
    $owner = User::factory()->create();
    $search = SavedSearchFactory::new()->create([
        'user_id' => $owner->getKey(),
        'user_type' => $owner->getMorphClass(),
        'name' => 'Original',
    ]);

    expect(fn () => app(SavedSearchCommands::class)->update(
        $owner->getMorphClass(),
        (string) $owner->getKey(),
        (string) $search->getKey(),
        $attributes,
    ))->toThrow(ValidationException::class)
        ->and($search->refresh()->name)->toBe('Original');
})->with([
    'malformed name' => [['name' => ['invalid']]],
    'invalid frequency' => [['name' => 'Changed', 'notify' => 'invalid']],
    'malformed filters' => [['name' => 'Changed', 'filters' => 'invalid']],
    'out of range radius' => [['name' => 'Changed', 'radius_km' => 1001]],
]);

it('rejects invalid creation payloads before persisting saved searches', function (array $attributes): void {
    $owner = User::factory()->create();

    expect(fn () => app(SavedSearchCommands::class)->create(
        $owner->getMorphClass(),
        (string) $owner->getKey(),
        array_replace(['name' => 'Valid search', 'notify' => 'daily'], $attributes),
    ))->toThrow(ValidationException::class)
        ->and(SavedSearch::query()->where('user_id', $owner->getKey())->exists())->toBeFalse();
})->with([
    'array name' => [['name' => ['invalid']]],
    'invalid notify' => [['notify' => 'invalid']],
    'array query' => [['query' => ['invalid']]],
    'invalid filters' => [['filters' => 'invalid']],
    'missing coordinates' => [['radius_km' => 20]],
    'invalid latitude' => [['lat' => 91, 'lng' => 0]],
]);

it('rejects noncanonical saved search owner types at creation', function (): void {
    $owner = User::factory()->create();

    expect(fn () => app(SavedSearchCommands::class)->create('institution', (string) $owner->getKey(), ['name' => 'Invalid owner', 'notify' => 'daily']))
        ->toThrow(ValidationException::class)
        ->and(SavedSearch::query()->where('user_id', $owner->getKey())->exists())->toBeFalse();
});

it('rejects deletion of a saved search using a stale owner snapshot', function (): void {
    $search = SavedSearchFactory::new()->create();
    $newOwner = User::factory()->create();
    SavedSearch::query()->whereKey($search->getKey())->update(['user_id' => $newOwner->getKey()]);

    expect(fn () => app(App\Features\SavedSearches\Actions\DeleteSavedSearchAction::class)->handle($search))
        ->toThrow(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and($search->refresh()->user_id)->toBe($newOwner->getKey());
});

it('rolls back the entire owned-search deletion when a record deletion is vetoed', function (): void {
    $owner = User::factory()->create();
    $first = SavedSearchFactory::new()->create(['user_id' => $owner->getKey()]);
    $second = SavedSearchFactory::new()->create(['user_id' => $owner->getKey()]);
    $blocked = max((string) $first->getKey(), (string) $second->getKey());
    Event::listen('eloquent.deleting: '.SavedSearch::class, static fn (SavedSearch $search): ?bool => $search->getKey() === $blocked ? false : null);

    expect(fn () => app(SavedSearchCommands::class)->deleteOwner($owner->getMorphClass(), (string) $owner->getKey()))
        ->toThrow(RuntimeException::class, 'Saved search deletion failed.');

    $this->assertModelExists($first);
    $this->assertModelExists($second);
});

it('restores distinct saved search snapshots and ignores malformed owner identifiers', function (): void {
    $search = SavedSearchFactory::new()->create();
    $attributes = $search->attributesToArray();
    $search->delete();
    $commands = app(SavedSearchCommands::class);

    $commands->restore((string) $attributes['user_type'], 'invalid', [array_replace($attributes, ['user_id' => 'invalid'])]);
    expect(SavedSearch::query()->whereKey($attributes['id'])->exists())->toBeFalse();

    $commands->restore((string) $attributes['user_type'], (string) $attributes['user_id'], [$attributes, array_replace($attributes, ['name' => 'Duplicate snapshot'])]);
    expect(SavedSearch::query()->findOrFail($attributes['id'])->name)->toBe($attributes['name']);
});

it('rejects a vetoed saved search before recording attribution', function (): void {
    $owner = User::factory()->create();
    Event::listen('eloquent.creating: '.SavedSearch::class, static fn (SavedSearch $search): ?bool => $search->user_id === $owner->getKey() ? false : null);
    $this->mock(App\Features\ShareTracking\Api\SavedSearchShareOutcomes::class)
        ->shouldNotReceive('recordCreated');

    expect(fn () => app(App\Features\SavedSearches\Api\CreateSavedSearchWithAttribution::class)->handle($owner, ['name' => 'Vetoed search', 'notify' => 'daily']))
        ->toThrow(RuntimeException::class, 'Saved search creation was cancelled.')
        ->and(SavedSearch::query()->where('user_id', $owner->getKey())->count())->toBe(0);
});
