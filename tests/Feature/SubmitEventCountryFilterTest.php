<?php

use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Contributions\Services\EntitySubmissionAccess;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Services\SubmitEventOptionsProvider;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

beforeEach(function () {
    fakePrayerTimesApi();
    Cache::flush();


    $this->domainTag = submitEventTerm('domain');
    $this->disciplineTag = submitEventTerm('discipline');
    $this->malaysiaId = testMalaysiaCountryId();
    $this->singaporeId = (string) ensureTestAddressCountry('SG', 'Singapore', 'SGP', ['Asia/Singapore'], '65')->getKey();
});

/**
 * @return array<string, mixed>
 */
function submitEventCountryFilterPayload(EventTerm $domainTag, EventTerm $disciplineTag, array $overrides = []): array
{
    return array_merge([
        'title' => 'Country Filter Submission',
        'description' => 'Country filter enforcement test.',
        'event_date' => now()->addDays(5)->format('Y-m-d'),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->id],
        'discipline_tags' => [$disciplineTag->id],
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.com',
    ], $overrides);
}

function submitEventCountryFilterInstitution(string $countryId, array $overrides = []): Institution
{
    $institution = Institution::factory()->create(array_merge([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ], $overrides));

    syncPrimaryAddressForTest($institution, ['country_id' => $countryId]);

    return $institution->refresh();
}

function submitEventCountryFilterVenue(string $countryId): Venue
{
    $venue = Venue::factory()->create(['status' => 'verified']);

    syncPrimaryAddressForTest($venue, ['country_id' => $countryId]);

    return $venue->refresh();
}

it('filters submit institution and venue queries by country', function () {
    $malaysiaInstitution = submitEventCountryFilterInstitution($this->malaysiaId);
    $singaporeInstitution = submitEventCountryFilterInstitution($this->singaporeId);
    $malaysiaVenue = submitEventCountryFilterVenue($this->malaysiaId);
    $singaporeVenue = submitEventCountryFilterVenue($this->singaporeId);

    $access = app(EntitySubmissionAccess::class);

    expect(array_keys($access->institutionOptions(null, $this->malaysiaId)))
        ->toContain((string) $malaysiaInstitution->getKey())
        ->not->toContain((string) $singaporeInstitution->getKey())
        ->and(array_keys($access->institutionOptions(null, $this->singaporeId)))
        ->toContain((string) $singaporeInstitution->getKey())
        ->not->toContain((string) $malaysiaInstitution->getKey())
        ->and(array_keys($access->venueOptions($this->malaysiaId)))
        ->toContain((string) $malaysiaVenue->getKey())
        ->not->toContain((string) $singaporeVenue->getKey())
        ->and(array_keys($access->venueOptions($this->singaporeId)))
        ->toContain((string) $singaporeVenue->getKey())
        ->not->toContain((string) $malaysiaVenue->getKey())
        ->and($access->institutionBelongsToCountry((string) $singaporeInstitution->getKey(), $this->singaporeId))->toBeTrue()
        ->and($access->institutionBelongsToCountry((string) $singaporeInstitution->getKey(), $this->malaysiaId))->toBeFalse()
        ->and($access->venueBelongsToCountry((string) $singaporeVenue->getKey(), $this->singaporeId))->toBeTrue()
        ->and($access->venueBelongsToCountry((string) $singaporeVenue->getKey(), $this->malaysiaId))->toBeFalse();
});

it('limits submit-event institution and venue options to the selected country', function () {
    $malaysiaInstitution = submitEventCountryFilterInstitution($this->malaysiaId);
    $singaporeInstitution = submitEventCountryFilterInstitution($this->singaporeId);
    $malaysiaVenue = submitEventCountryFilterVenue($this->malaysiaId);
    $singaporeVenue = submitEventCountryFilterVenue($this->singaporeId);

    $malaysiaId = $this->malaysiaId;
    $options = app(SubmitEventOptionsProvider::class);

    /** @var array<string, string> $institutionOptions */
    $institutionOptions = $options->institutionOptions(null, $malaysiaId, null);

    /** @var array<string, string> $venueOptions */
    $venueOptions = $options->venueOptions($malaysiaId);

    expect($institutionOptions)
        ->toHaveKey((string) $malaysiaInstitution->getKey())
        ->not->toHaveKey((string) $singaporeInstitution->getKey())
        ->and($venueOptions)
        ->toHaveKey((string) $malaysiaVenue->getKey())
        ->not->toHaveKey((string) $singaporeVenue->getKey());
});

it('rejects an organizer institution from another country', function () {
    $this->seed(EventRoleSeeder::class);

    $singaporeInstitution = submitEventCountryFilterInstitution($this->singaporeId);
    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventCountryFilterPayload($this->domainTag, $this->disciplineTag, [
            'submission_country_id' => $this->malaysiaId,
            'primary_organizer_id' => $singaporeInstitution->id,
            'persons' => [$person->id],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.primary_organizer_id']);
});

it('rejects a location institution from another country', function () {
    $this->seed(EventRoleSeeder::class);

    $organizer = submitEventCountryFilterInstitution($this->malaysiaId);
    $singaporeLocation = submitEventCountryFilterInstitution($this->singaporeId);
    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventCountryFilterPayload($this->domainTag, $this->disciplineTag, [
            'submission_country_id' => $this->malaysiaId,
            'primary_organizer_id' => $organizer->id,
            'location_same_as_institution' => false,
            'location_type' => 'institution',
            'location_institution_id' => $singaporeLocation->id,
            'persons' => [$person->id],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.location_institution_id']);
});

it('rejects a location venue from another country', function () {
    $this->seed(EventRoleSeeder::class);

    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);
    $singaporeVenue = submitEventCountryFilterVenue($this->singaporeId);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventCountryFilterPayload($this->domainTag, $this->disciplineTag, [
            'submission_country_id' => $this->malaysiaId,
            'primary_organizer_id' => $person->id,
            'location_same_as_institution' => false,
            'location_type' => 'venue',
            'location_venue_id' => $singaporeVenue->id,
            'persons' => [$person->id],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.location_venue_id']);
});

it('accepts matching-country organizer and location institutions', function () {
    $this->seed(EventRoleSeeder::class);

    $organizer = submitEventCountryFilterInstitution($this->singaporeId);
    $location = submitEventCountryFilterInstitution($this->singaporeId);
    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventCountryFilterPayload($this->domainTag, $this->disciplineTag, [
            'title' => 'Singapore Institution Event',
            'submission_country_id' => $this->singaporeId,
            'primary_organizer_id' => $organizer->id,
            'location_same_as_institution' => false,
            'location_type' => 'institution',
            'location_institution_id' => $location->id,
            'persons' => [$person->id],
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $event = submittedOccurrenceByTitle('Singapore Institution Event');

    expect($event->event->institution_id)->toBe($location->id)
        ->and($event->locations()->sole()->locationable_id)->toBe((string) $location->id);
});

it('accepts a matching-country location venue', function () {
    $this->seed(EventRoleSeeder::class);

    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);
    $singaporeVenue = submitEventCountryFilterVenue($this->singaporeId);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventCountryFilterPayload($this->domainTag, $this->disciplineTag, [
            'title' => 'Singapore Venue Event',
            'submission_country_id' => $this->singaporeId,
            'primary_organizer_id' => $person->id,
            'location_same_as_institution' => false,
            'location_type' => 'venue',
            'location_venue_id' => $singaporeVenue->id,
            'persons' => [$person->id],
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $event = submittedOccurrenceByTitle('Singapore Venue Event');

    expect($event->locations()->sole()->venue_id)->toBe((string) $singaporeVenue->id);
});

it('clears institution and venue selections that no longer match the country', function () {
    $malaysiaInstitution = submitEventCountryFilterInstitution($this->malaysiaId);
    $malaysiaVenue = submitEventCountryFilterVenue($this->malaysiaId);

    $component = Livewire::test(Create::class);

    setSubmitEventFormState($component, [
        'submission_country_id' => $this->malaysiaId,
        'primary_organizer_kind' => 'institution',
        'primary_organizer_institution_id' => $malaysiaInstitution->id,
        'primary_organizer_id' => $malaysiaInstitution->id,
        'location_same_as_institution' => false,
        'location_type' => 'venue',
        'location_venue_id' => $malaysiaVenue->id,
    ]);

    $component
        ->set('data.submission_country_id', $this->singaporeId)
        ->assertSet('data.primary_organizer_institution_id', null)
        ->assertSet('data.primary_organizer_id', null)
        ->assertSet('data.location_venue_id', null);
});

it('keeps institution selections that match the new country', function () {
    $singaporeInstitution = submitEventCountryFilterInstitution($this->singaporeId);

    $component = Livewire::test(Create::class);

    setSubmitEventFormState($component, [
        'submission_country_id' => $this->malaysiaId,
        'primary_organizer_kind' => 'institution',
        'primary_organizer_institution_id' => $singaporeInstitution->id,
        'primary_organizer_id' => $singaporeInstitution->id,
    ]);

    $component
        ->set('data.submission_country_id', $this->singaporeId)
        ->assertSet('data.primary_organizer_institution_id', (string) $singaporeInstitution->getKey())
        ->assertSet('data.primary_organizer_id', (string) $singaporeInstitution->getKey());
});
