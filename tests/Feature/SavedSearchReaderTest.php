<?php

declare(strict_types=1);

use App\Features\SavedSearches\Api\SavedSearchCommands;
use App\Features\SavedSearches\Api\SavedSearchReader;
use App\Features\SavedSearches\Api\SavedSearchSnapshot;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\SavedSearchFactory;
use Illuminate\Validation\ValidationException;

it('returns the latest owner summaries without exposing another polymorphic owner', function (): void {
    $owner = User::factory()->create();
    $oldest = SavedSearchFactory::new()->create(['user_id' => $owner->id, 'created_at' => '2025-01-01 00:00:00']);
    $newest = SavedSearchFactory::new()->create(['user_id' => $owner->id, 'created_at' => '2025-03-01 00:00:00']);
    $middle = SavedSearchFactory::new()->create(['user_id' => $owner->id, 'created_at' => '2025-02-01 00:00:00']);
    SavedSearchFactory::new()->create(['user_type' => 'other-owner', 'user_id' => $owner->id, 'created_at' => '2025-04-01 00:00:00']);
    SavedSearchFactory::new()->create(['created_at' => '2025-05-01 00:00:00']);

    $reader = app(SavedSearchReader::class);
    $limited = $reader->forOwner($owner->getMorphClass(), $owner->id, 2);

    expect(array_column($limited, 'id'))->toBe([$newest->id, $middle->id])
        ->and(array_column($reader->forOwner($owner->getMorphClass(), $owner->id), 'id'))
        ->toBe([$newest->id, $middle->id, $oldest->id])
        ->and($limited[0])->toBeInstanceOf(SavedSearchSnapshot::class);
});

it('returns detached search content and immutable timestamp values', function (?string $query): void {
    $savedSearch = SavedSearchFactory::new()->create([
        'name' => 'Original name',
        'query' => $query,
        'filters' => ['language_codes' => ['ms']],
        'notify' => 'weekly',
        'lat' => 3.1234567,
        'lng' => 101.7654321,
        'radius_km' => 12,
        'created_at' => '2025-02-03 04:05:06',
        'updated_at' => '2025-02-03 04:05:07',
    ]);
    $reader = app(SavedSearchReader::class);
    $originalPayload = $savedSearch->refresh()->toArray();

    $snapshot = $reader->find($savedSearch->id);
    $savedSearch->update(['name' => 'Changed name', 'query' => 'changed', 'filters' => []]);

    expect($snapshot)->toEqual(new SavedSearchSnapshot(
        id: $savedSearch->id,
        userType: (new User)->getMorphClass(),
        userId: $savedSearch->user_id,
        name: 'Original name',
        query: $query,
        filters: ['language_codes' => ['ms']],
        notify: 'weekly',
        lat: 3.1234567,
        lng: 101.7654321,
        radiusKm: 12,
        createdAt: CarbonImmutable::parse('2025-02-03 04:05:06', 'UTC'),
        payload: $originalPayload,
        updatedAt: CarbonImmutable::parse('2025-02-03 04:05:07', 'UTC'),
    ));
})->with([
    'text query' => ['kuliah'],
    'empty query' => [null],
]);

it('rejects structured query input instead of treating it as saved search text', function (): void {
    $owner = User::factory()->create();

    expect(fn () => app(SavedSearchCommands::class)->create($owner->getMorphClass(), (string) $owner->getKey(), [
        'name' => 'Invalid query',
        'query' => ['search' => 'kuliah'],
        'notify' => 'weekly',
    ]))->toThrow(ValidationException::class)
        ->and(app(SavedSearchReader::class)->forOwner($owner->getMorphClass(), (string) $owner->getKey()))->toBeEmpty();
});

it('streams subscribed candidates while preserving unknown notification cadences', function (): void {
    $owner = User::factory()->create();
    $searches = SavedSearchFactory::new()->count(4)->create(['user_id' => $owner->id, 'notify' => 'daily']);
    $searches[0]->update(['notify' => 'instant']);
    $searches[1]->update(['notify' => 'weekly']);
    $searches[2]->update(['notify' => 'unrecognized']);
    SavedSearchFactory::new()->create(['user_id' => $owner->id, 'notify' => 'off']);

    $candidates = iterator_to_array(app(SavedSearchReader::class)->notificationCandidates());

    expect(array_column($candidates, 'id'))->toEqualCanonicalizing($searches->modelKeys())
        ->and(array_column($candidates, 'notify'))->toEqualCanonicalizing(['instant', 'weekly', 'unrecognized', 'daily']);
});

it('captures complete restoration attributes only for the requested owner', function (): void {
    $owner = User::factory()->create();
    $savedSearch = SavedSearchFactory::new()->create([
        'user_id' => $owner->id,
        'meta' => ['source' => 'restoration'],
        'created_at' => '2025-01-01 02:03:04',
    ])->refresh();
    SavedSearchFactory::new()->create(['user_type' => 'other-owner', 'user_id' => $owner->id]);
    SavedSearchFactory::new()->create();

    $snapshot = app(SavedSearchReader::class)->restorationSnapshotForOwner($owner->getMorphClass(), $owner->id);

    expect($snapshot)->toBe([$savedSearch->attributesToArray()]);
});

it('reports missing sources after deletion without changing an existing snapshot', function (): void {
    $savedSearch = SavedSearchFactory::new()->create(['name' => 'Retained value']);
    $reader = app(SavedSearchReader::class);
    $snapshot = $reader->find($savedSearch->id);
    expect($reader->exists($savedSearch->id))->toBeTrue();

    $savedSearch->delete();

    expect($reader->find($savedSearch->id))->toBeNull()
        ->and($reader->exists($savedSearch->id))->toBeFalse()
        ->and($snapshot?->name)->toBe('Retained value');
});

it('rejects malformed reader keys and handles nonpositive limits without querying', function (): void {
    $owner = User::factory()->create();
    $reader = app(SavedSearchReader::class);

    expect($reader->find('invalid-uuid'))->toBeNull()
        ->and($reader->exists('invalid-uuid'))->toBeFalse()
        ->and($reader->findForOwner($owner->getMorphClass(), (string) $owner->getKey(), 'invalid-uuid'))->toBeNull()
        ->and($reader->forOwner($owner->getMorphClass(), 'invalid-uuid'))->toBeEmpty()
        ->and($reader->forOwner($owner->getMorphClass(), (string) $owner->getKey(), -1))->toBeEmpty()
        ->and($reader->restorationSnapshotForOwner($owner->getMorphClass(), 'invalid-uuid'))->toBeEmpty();
});

it('streams all subscribed searches across keyset pages without skipping candidates', function (): void {
    $owner = User::factory()->create();
    $searches = SavedSearchFactory::new()->count(201)->create(['user_id' => $owner->getKey(), 'notify' => 'daily']);
    SavedSearchFactory::new()->create(['user_id' => $owner->getKey(), 'notify' => 'off']);

    expect(array_column(iterator_to_array(app(SavedSearchReader::class)->notificationCandidates()), 'id'))
        ->toEqualCanonicalizing($searches->modelKeys());
});
