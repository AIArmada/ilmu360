<?php

use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressReferenceMaintenance;
use AIArmada\Addressing\Features\AddressLifecycle\Api\AddressReferenceReader;
use App\Features\Institutions\Models\Institution;
use Illuminate\Validation\ValidationException;

it('allows deleting an unused country record', function () {
    $country = ensureTestMalaysiaCountry();

    $country->delete();

    $this->assertModelMissing($country);
});

it('rejects deleting a state until its child districts have been removed', function () {
    $country = ensureTestAddressCountry('TL', 'Testland', 'TST', ['UTC'], '999');
    $state = createTestAddressArea('Central State', 1, country: $country);
    $district = createTestAddressArea('Main District', 2, parent: $state, country: $country);

    expect(fn () => $state->delete())->toThrow(ValidationException::class, 'Delete or reassign')
        ->and($district->fresh()?->parent_id)->toBe($state->getKey());
    $this->assertModelExists($state);

    expect($district->delete())->toBeTrue()
        ->and($state->delete())->toBeTrue();
    $this->assertModelMissing($state);
    $this->assertModelMissing($district);
});

it('rejects deleting a district until its child subdistricts have been removed', function () {
    $country = ensureTestAddressCountry('TL', 'Testland', 'TST', ['UTC'], '999');
    $state = createTestAddressArea('Central State', 1, country: $country);
    $district = createTestAddressArea('Main District', 2, parent: $state, country: $country);
    $subdistrict = createTestAddressArea('Mukim One', 3, parent: $district, country: $country);

    expect(fn () => $district->delete())->toThrow(ValidationException::class, 'Delete or reassign')
        ->and($subdistrict->fresh()?->parent_id)->toBe($district->getKey());
    $this->assertModelExists($district);

    expect($subdistrict->delete())->toBeTrue()
        ->and($district->delete())->toBeTrue();
    $this->assertModelMissing($district);
    $this->assertModelMissing($subdistrict);
});

it('rejects deleting an address-referenced subdistrict until canonical reference removal', function () {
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
    $key = (string) $subdistrict->getKey();
    $districtKey = (string) $geo['district']->getKey();

    expect(fn () => $subdistrict->delete())->toThrow(ValidationException::class, 'still referenced')
        ->and($references->hasAreaReferences($key))->toBeTrue()
        ->and($references->hasAreaReferences($districtKey))->toBeTrue();
    $this->assertModelExists($subdistrict);

    app(AddressReferenceMaintenance::class)->clearArea($key);

    expect($references->hasAreaReferences($key))->toBeFalse()
        ->and($references->hasAreaReferences($districtKey))->toBeTrue()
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
