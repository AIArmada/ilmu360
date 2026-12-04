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

it('preserves directory relations when replacement payloads are malformed', function (): void {
    $person = Person::factory()->create();
    $country = AddressCountry::factory()->create(['iso2' => 'XC', 'iso3' => 'XCC']);
    $sync = app(EntityRelationSync::class);
    $sync->syncAddress($person, ['country_id' => (string) $country->getKey(), 'line1' => 'Existing street']);
    $sync->syncContactMethods($person, [['type' => 'email', 'value' => 'existing@example.test']]);
    $sync->syncSocialMedia($person, [['platform' => 'instagram', 'handle' => 'existing']]);

    expect(fn () => $sync->syncAddress($person, 'invalid'))->toThrow(ValidationException::class)
        ->and(fn () => $sync->syncContactMethods($person, true))->toThrow(ValidationException::class)
        ->and(fn () => $sync->syncSocialMedia($person, 'invalid'))->toThrow(ValidationException::class)
        ->and($person->fresh()->primaryAddress()?->line1)->toBe('Existing street')
        ->and($person->contactMethods()->count())->toBe(1)
        ->and($person->socialProfiles()->count())->toBe(1);
});

it('rolls back directory edits when a later relation replacement fails', function (string $kind): void {
    $actor = App\Models\User::factory()->create();
    $data = ['name' => 'Changed name', 'contactMethods' => 'invalid'];

    $record = match ($kind) {
        'institution' => Institution::factory()->create(['name' => 'Original name']),
        'person' => Person::factory()->create(['name' => 'Original name']),
        'venue' => App\Features\Places\Models\Venue::factory()->create(['name' => 'Original name']),
    };

    $save = fn () => match ($kind) {
        'institution' => app(App\Features\Institutions\Actions\SaveInstitutionAction::class)->handle($data, $actor, $record),
        'person' => app(App\Features\Persons\Actions\SavePersonAction::class)->handle($data, $actor, $record),
        'venue' => app(App\Features\Places\Actions\Venues\SaveVenueAction::class)->handle($data, $record),
    };

    expect($save)->toThrow(ValidationException::class)
        ->and($record->refresh()->name)->toBe('Original name');
})->with(['institution', 'person', 'venue']);

it('rolls back reference edits when a later social replacement fails', function (): void {
    $reference = App\Features\References\Models\Reference::factory()->create(['title' => 'Original title']);

    expect(fn () => app(App\Features\References\Actions\SaveReferenceAction::class)->handle([
        'title' => 'Changed title',
        'social_media' => 'invalid',
    ], $reference))->toThrow(ValidationException::class)
        ->and($reference->refresh()->title)->toBe('Original title');
});

it('rejects invalid coordinates and nested relation rows without replacing directory data', function (): void {
    $person = Person::factory()->create();
    $country = AddressCountry::factory()->create(['iso2' => 'XD', 'iso3' => 'XDD']);
    $sync = app(EntityRelationSync::class);
    $address = ['country_id' => (string) $country->getKey(), 'line1' => 'Original street', 'latitude' => 3.0, 'longitude' => 101.0];
    $sync->syncAddress($person, $address);
    $sync->syncContactMethods($person, [['type' => 'email', 'value' => 'original@example.test']]);
    $sync->syncSocialMedia($person, [['platform' => 'instagram', 'handle' => 'original']]);

    foreach (['invalid', 91, INF, NAN] as $latitude) {
        expect(fn () => $sync->syncAddress($person, [...$address, 'latitude' => $latitude]))->toThrow(ValidationException::class);
    }

    expect(fn () => $sync->syncContactMethods($person, ['invalid']))->toThrow(ValidationException::class)
        ->and(fn () => $sync->syncSocialMedia($person, ['invalid']))->toThrow(ValidationException::class)
        ->and((float) $person->fresh()->primaryAddress()->latitude)->toBe(3.0)
        ->and($person->contactMethods()->count())->toBe(1)
        ->and($person->socialProfiles()->count())->toBe(1);
});
