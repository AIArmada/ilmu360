<?php

declare(strict_types=1);

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Platform\Directory\EntityRelationSync;
use Illuminate\Validation\ValidationException;

it('preserves explicit private visibility when synchronizing directory contact data', function (): void {
    $person = Person::factory()->create();
    $sync = app(EntityRelationSync::class);

    $sync->syncContactMethods($person, [
        ['type' => 'email', 'value' => 'private@example.test', 'is_public' => 'false', 'is_primary' => 'false'],
    ]);
    $sync->syncSocialMedia($person, [
        ['platform' => 'instagram', 'handle' => 'private_profile', 'is_public' => 'false', 'is_primary' => 'false'],
    ]);

    $contact = $person->contactMethods()->firstOrFail();
    $social = $person->socialProfiles()->firstOrFail();

    expect($contact->is_public)->toBeFalse()
        ->and($contact->is_primary)->toBeFalse()
        ->and($social->is_public)->toBeFalse()
        ->and($social->is_primary)->toBeFalse()
        ->and(fn () => $sync->syncContactMethods($person, [
            ['type' => 'email', 'value' => 'other@example.test', 'is_public' => 'invalid'],
        ]))->toThrow(ValidationException::class)
        ->and($person->contactMethods()->firstOrFail()->value)->toBe('private@example.test');
});

it('clears omitted geographic selections when a directory address changes country', function (): void {
    $institution = Institution::factory()->create();
    $country = AddressCountry::factory()->create(['iso2' => 'XA', 'iso3' => 'XAA']);
    $otherCountry = AddressCountry::factory()->create(['iso2' => 'XB', 'iso3' => 'XBB']);
    $state = State::factory()->create(['country_id' => $country->getKey()]);
    $city = City::factory()->create(['country_id' => $country->getKey(), 'state_id' => $state->getKey()]);
    $sync = app(EntityRelationSync::class);

    $sync->syncAddress($institution, [
        'country_id' => (string) $country->getKey(),
        'state_id' => (string) $state->getKey(),
        'city_id' => (string) $city->getKey(),
        'line1' => 'Original street',
    ]);

    $sync->syncAddress($institution->fresh(), [
        'country_id' => (string) $otherCountry->getKey(),
        'line1' => 'New street',
    ]);

    $address = $institution->fresh()->primaryAddress();

    expect($address->country_id)->toBe((string) $otherCountry->getKey())
        ->and($address->state_id)->toBeNull()
        ->and($address->city_id)->toBeNull();
});
