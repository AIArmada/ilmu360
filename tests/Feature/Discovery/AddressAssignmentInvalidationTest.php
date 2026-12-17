<?php

declare(strict_types=1);

use AIArmada\Addressing\Contracts\AddressAssignmentWriter;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Addressable;
use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressAreaAssignment;
use AIArmada\Addressing\Features\Geography\Api\GeographyReferenceMaintenance;
use App\Features\Institutions\Actions\SaveInstitutionAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\SavePersonAction;
use App\Features\Persons\Models\Person;
use App\Features\Places\Actions\Venues\SaveVenueAction;
use App\Features\Places\Models\Venue;
use App\Models\User;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\AddressChangeEffects;
use Illuminate\Support\Facades\DB;

/**
 * @return array<string, string>
 */
function assignmentInvalidationGenerations(): array
{
    $cache = app(DiscoveryCache::class);
    $versions = (array) config('discovery.cache.versions');

    return [
        'institution' => (string) $cache->version((string) $versions['institutions_listing']),
        'schedule' => (string) $cache->version((string) $versions['events_schedule']),
        'venue' => (string) $cache->version((string) $versions['venues_search']),
        'person' => (string) $cache->version((string) $versions['persons_listing']),
    ];
}

it('bumps institution and schedule generations for assignment-only changes through the writer', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $address = syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '1 Jalan Uji',
    ]);

    $initial = assignmentInvalidationGenerations();

    app(AddressAssignmentWriter::class)->execute((string) $address->getKey(), [
        'administrative_district' => (string) $geography['district']->getKey(),
    ]);

    $afterAssign = assignmentInvalidationGenerations();

    expect($afterAssign['institution'])->not->toBe($initial['institution'])
        ->and($afterAssign['schedule'])->not->toBe($initial['schedule'])
        ->and($afterAssign['venue'])->toBe($initial['venue'])
        ->and($afterAssign['person'])->toBe($initial['person']);

    app(AddressAssignmentWriter::class)->execute((string) $address->getKey(), [
        'administrative_district' => (string) $geography['district']->getKey(),
    ]);

    expect(assignmentInvalidationGenerations())->toBe($afterAssign);

    app(AddressAssignmentWriter::class)->execute((string) $address->getKey(), []);

    $afterClear = assignmentInvalidationGenerations();

    expect($afterClear['institution'])->not->toBe($afterAssign['institution'])
        ->and($afterClear['schedule'])->not->toBe($afterAssign['schedule']);
});

it('rolls back assignment generation bumps with the outer transaction', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $address = syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '1 Jalan Uji',
    ]);

    $initial = assignmentInvalidationGenerations();

    DB::beginTransaction();

    try {
        app(AddressAssignmentWriter::class)->execute((string) $address->getKey(), [
            'administrative_district' => (string) $geography['district']->getKey(),
        ]);

        expect(assignmentInvalidationGenerations()['institution'])->not->toBe($initial['institution']);
    } finally {
        DB::rollBack();
    }

    expect(assignmentInvalidationGenerations())->toBe($initial);
});

it('bumps venue generation for addressable primary changes but not label-only changes', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $venue = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    syncPrimaryAddressForTest($venue, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '2 Jalan Uji',
    ]);

    $link = Addressable::query()
        ->where('addressable_type', 'venue')
        ->where('addressable_id', $venue->getKey())
        ->firstOrFail();

    $initial = assignmentInvalidationGenerations();

    $link->update(['label' => 'Pintu Utama']);

    expect(assignmentInvalidationGenerations())->toBe($initial);

    $link->update(['is_primary' => false]);

    expect(assignmentInvalidationGenerations()['venue'])->not->toBe($initial['venue']);
});

it('bumps all directory generations when geography references are cleared', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $institution = Institution::factory()->create(['status' => 'verified']);
    syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '3 Jalan Uji',
    ]);

    $initial = assignmentInvalidationGenerations();

    app(GeographyReferenceMaintenance::class)->clearState((string) $geography['state']->getKey());

    $after = assignmentInvalidationGenerations();

    expect($after['institution'])->not->toBe($initial['institution'])
        ->and($after['venue'])->not->toBe($initial['venue'])
        ->and($after['person'])->not->toBe($initial['person'])
        ->and($after['schedule'])->not->toBe($initial['schedule']);
});

it('bumps generation when the assignment primary flag flips through the writer', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $address = syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '4 Jalan Uji',
    ]);

    $writer = app(AddressAssignmentWriter::class);
    $writer->execute((string) $address->getKey(), [
        'administrative_district' => (string) $geography['district']->getKey(),
    ]);

    AddressAreaAssignment::query()
        ->where('address_id', $address->getKey())
        ->firstOrFail()
        ->update(['is_primary' => false]);

    $initial = assignmentInvalidationGenerations();

    $writer->execute((string) $address->getKey(), [
        'administrative_district' => (string) $geography['district']->getKey(),
    ]);

    expect(assignmentInvalidationGenerations()['institution'])->not->toBe($initial['institution']);
});

it('rolls back assignment writes when generation invalidation fails', function (): void {
    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $address = syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '5 Jalan Uji',
    ]);
    $addressId = (string) $address->getKey();
    $writer = app(AddressAssignmentWriter::class);
    $writer->execute($addressId, []);
    $effects = Mockery::mock(AddressChangeEffects::class);
    $effects->shouldReceive('bumpAffectedDirectoryVersions')->once()->andThrow(new RuntimeException('invalidation failed'));
    app()->instance(AddressChangeEffects::class, $effects);

    expect(fn () => $writer->execute($addressId, [
        'administrative_district' => (string) $geography['district']->getKey(),
    ]))->toThrow(RuntimeException::class, 'invalidation failed')
        ->and(AddressAreaAssignment::query()->where('address_id', $addressId)->count())->toBe(0);
});

it('rolls back geography reference changes when generation invalidation fails', function (): void {
    $country = ensureTestMalaysiaCountry();
    $geography = createTestPackageGeography('Selangor', 'Petaling', 'Petaling Jaya', country: $country);
    $institution = Institution::factory()->create(['status' => 'verified']);
    $address = syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geography['state']->getKey(),
        'line1' => '6 Jalan Uji',
    ]);
    $stateId = (string) $geography['state']->getKey();
    $effects = Mockery::mock(AddressChangeEffects::class);
    $effects->shouldReceive('bumpAffectedDirectoryVersions')->once()->andThrow(new RuntimeException('invalidation failed'));
    app()->instance(AddressChangeEffects::class, $effects);

    expect(fn () => app(GeographyReferenceMaintenance::class)->clearState($stateId))
        ->toThrow(RuntimeException::class, 'invalidation failed')
        ->and((string) $address->refresh()->state_id)->toBe($stateId);
});

it('locks an existing directory address before the first transactional generation invalidation', function (string $type): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    $country = ensureTestMalaysiaCountry();
    $actor = User::factory()->create();

    $subject = match ($type) {
        'institution' => Institution::factory()->create(['status' => 'verified']),
        'person' => Person::factory()->create(['status' => 'verified']),
        'venue' => Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']),
    };

    $address = syncPrimaryAddressForTest($subject, [
        'country_id' => (string) $country->getKey(),
        'line1' => 'Original lock-order address',
    ]);

    $data = [
        'name' => 'Updated lock-order subject',
        'address' => ['country_id' => (string) $country->getKey(), 'line1' => 'Updated lock-order address'],
    ];

    $connection = $subject->getConnection();
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        match (true) {
            $subject instanceof Institution => app(SaveInstitutionAction::class)->handle($data, $actor, $subject),
            $subject instanceof Person => app(SavePersonAction::class)->handle($data, $actor, $subject),
            $subject instanceof Venue => app(SaveVenueAction::class)->handle($data, $subject),
        };
        $queries = collect($connection->getQueryLog())->pluck('query');
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $addressLock = $queries->search(static fn (string $sql): bool => str_contains($sql, 'from "addresses"') && str_contains($sql, 'for update'));
    $generationLock = $queries->search(static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));

    expect($addressLock)->not->toBeFalse()
        ->and($generationLock)->not->toBeFalse()
        ->and($addressLock)->toBeLessThan($generationLock)
        ->and($address->refresh()->line1)->toBe('Updated lock-order address');
})->with(['institution', 'person', 'venue']);
