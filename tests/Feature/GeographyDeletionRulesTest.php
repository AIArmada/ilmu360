<?php

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressReferenceReader;
use App\Features\Institutions\Models\Institution;
use Illuminate\Validation\ValidationException;

it('allows deleting an unused country record', function () {
    $country = ensureTestMalaysiaCountry();

    $country->delete();

    $this->assertModelMissing($country);
});

it('rejects deleting a state while it has child districts', function (): void {
    $country = ensureTestAddressCountry('TL', 'Testland', 'TST', ['UTC'], '999');
    $state = createTestAddressArea('Central State', 1, country: $country);
    $district = createTestAddressArea('Main District', 2, parent: $state, country: $country);

    expect(fn () => $state->delete())->toThrow(ValidationException::class, 'Delete or reassign')
        ->and($state->fresh())->not->toBeNull()
        ->and($district->fresh()?->parent_id)->toBe($state->getKey())
        ->and($district->delete())->toBeTrue()
        ->and($state->delete())->toBeTrue();
    $this->assertModelMissing($state);
    $this->assertModelMissing($district);
});

it('rejects deleting a district while it has child subdistricts', function (): void {
    $country = ensureTestAddressCountry('TL', 'Testland', 'TST', ['UTC'], '999');
    $state = createTestAddressArea('Central State', 1, country: $country);
    $district = createTestAddressArea('Main District', 2, parent: $state, country: $country);
    $subdistrict = createTestAddressArea('Mukim One', 3, parent: $district, country: $country);

    expect(fn () => $district->delete())->toThrow(ValidationException::class, 'Delete or reassign')
        ->and($district->fresh())->not->toBeNull()
        ->and($subdistrict->fresh()?->parent_id)->toBe($district->getKey())
        ->and($subdistrict->delete())->toBeTrue()
        ->and($district->delete())->toBeTrue();
    $this->assertModelMissing($district);
    $this->assertModelMissing($subdistrict);
});

it('rejects deleting a referenced subdistrict until the address assignment is removed', function (): void {
    $country = ensureTestMalaysiaCountry();
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam', country: $country);

    $institution = Institution::factory()->create();

    syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geo['state']->getKey(),
        'area_assignments' => [
            'administrative_district' => (string) $geo['district']->getKey(),
            'administrative_subdivision' => (string) $geo['subdistrict']->getKey(),
        ],
    ]);

    $subdistrict = $geo['subdistrict'];
    $references = app(AddressReferenceReader::class);
    $subdistrictId = (string) $subdistrict->getKey();

    expect($references->hasAreaReferences($subdistrictId))->toBeTrue()
        ->and(fn () => $subdistrict->delete())->toThrow(ValidationException::class, 'still referenced')
        ->and($subdistrict->fresh())->not->toBeNull()
        ->and($references->hasAreaReferences($subdistrictId))->toBeTrue();

    syncPrimaryAddressForTest($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $geo['state']->getKey(),
        'area_assignments' => [
            'administrative_district' => (string) $geo['district']->getKey(),
        ],
    ]);

    expect($references->hasAreaReferences($subdistrictId))->toBeFalse()
        ->and($references->hasAreaReferences((string) $geo['district']->getKey()))->toBeTrue()
        ->and($subdistrict->delete())->toBeTrue();

    $this->assertModelMissing($subdistrict);
});

it('allows deleting an unused subdistrict', function () {
    $country = ensureTestAddressCountry('TL', 'Testland', 'TST', ['UTC'], '999');
    $state = createTestAddressArea('Central State', 1, country: $country);
    $district = createTestAddressArea('Main District', 2, parent: $state, country: $country);
    $subdistrict = createTestAddressArea('Mukim One', 3, parent: $district, country: $country);

    $subdistrict->delete();

    $this->assertModelMissing($subdistrict);
});
