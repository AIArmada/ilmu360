<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\AddressLifecycle\Models\AddressAreaAssignment;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Queries\InstitutionDirectoryQuery;
use App\Features\Places\Models\Venue;
use App\Features\Places\Queries\VenueDirectoryQuery;

it('requires all selected area roles on the same address rather than across multiple addresses', function (string $surface): void {
    $geo = createTestPackageGeography('Same Address State', 'Same Address District', 'Same Address Subdivision');
    $areas = $geo['address']['area_assignments'];
    $attributes = ['country_id' => (string) $geo['country']->getKey(), 'state_id' => (string) $geo['state']->getKey(), 'country_code' => 'MY'];

    $matching = $surface === 'institusi'
        ? Institution::factory()->create(['status' => 'verified'])
        : Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $split = $surface === 'institusi'
        ? Institution::factory()->create(['status' => 'verified'])
        : Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);

    $matchedAddress = Address::query()->create($attributes);
    $matching->attachAddress($matchedAddress, type: 'primary', isPrimary: true);
    $districtAddress = Address::query()->create($attributes);
    $subdivisionAddress = Address::query()->create($attributes);
    $split->attachAddress($districtAddress, type: 'primary', isPrimary: true);
    $split->attachAddress($subdivisionAddress, type: 'secondary');

    foreach ($areas as $role => $areaId) {
        AddressAreaAssignment::query()->create(['address_id' => $matchedAddress->getKey(), 'role' => $role, 'address_area_id' => $areaId, 'is_primary' => true]);
        $address = $role === 'administrative_district' ? $districtAddress : $subdivisionAddress;
        AddressAreaAssignment::query()->create(['address_id' => $address->getKey(), 'role' => $role, 'address_area_id' => $areaId, 'is_primary' => true]);
    }

    $page = $surface === 'institusi'
        ? app(InstitutionDirectoryQuery::class)->paginate(null, ['country_id' => $attributes['country_id'], 'state_id' => $attributes['state_id'], 'area_ids' => $areas], false, [], 1, ['path' => '/institusi', 'query' => []])
        : app(VenueDirectoryQuery::class)->paginate(null, $attributes['country_id'], $attributes['state_id'], $areas);

    expect($page->total())->toBe(1)
        ->and(collect($page->items())->pluck('id')->all())->toBe([(string) $matching->getKey()]);
})->with(['institusi', 'tempat']);
