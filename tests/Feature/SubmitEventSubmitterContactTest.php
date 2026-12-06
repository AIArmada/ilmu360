<?php

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Livewire\Livewire;

beforeEach(function () {
    fakePrayerTimesApi();

    $this->seed(EventRoleSeeder::class);

    $this->domainTag = submitEventTerm('domain');
    $this->disciplineTag = submitEventTerm('discipline');
});

/**
 * @return array<string, mixed>
 */
function submitEventContactPayload(EventTerm $domainTag, EventTerm $disciplineTag, array $overrides = []): array
{
    return array_merge([
        'title' => 'Submitter Contact Submission',
        'description' => 'Submitter contact validation test.',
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
    ], $overrides);
}

function submitEventContactEntities(): array
{
    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    return [$institution, $person];
}

it('rejects guest submissions with an invalid phone number', function () {
    [$institution, $person] = submitEventContactEntities();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventContactPayload($this->domainTag, $this->disciplineTag, [
            'primary_organizer_id' => $institution->id,
            'persons' => [$person->id],
            'submitter_email' => 'guest@example.com',
            'submitter_phone' => 'bukan-nombor',
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.submitter_phone']);
});

it('rejects guest submissions with an invalid email address', function () {
    [$institution, $person] = submitEventContactEntities();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventContactPayload($this->domainTag, $this->disciplineTag, [
            'primary_organizer_id' => $institution->id,
            'persons' => [$person->id],
            'submitter_email' => 'bukan-email',
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.submitter_email']);
});

it('requires guests to provide an email or a phone number', function () {
    [$institution, $person] = submitEventContactEntities();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventContactPayload($this->domainTag, $this->disciplineTag, [
            'primary_organizer_id' => $institution->id,
            'persons' => [$person->id],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.submitter_email', 'data.submitter_phone']);
});

it('accepts guest submissions with a valid phone number and no email', function () {
    [$institution, $person] = submitEventContactEntities();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventContactPayload($this->domainTag, $this->disciplineTag, [
            'title' => 'Phone Only Contact Event',
            'primary_organizer_id' => $institution->id,
            'persons' => [$person->id],
            'submitter_phone' => '+60123456789',
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    expect(EventOccurrence::query()->where('title', 'Phone Only Contact Event')->exists())->toBeTrue();
});

it('rejects api submissions with an invalid phone number', function () {
    [$institution, $person] = submitEventContactEntities();
    $domainTag = submitEventTerm('domain');

    $this->postJson(route('api.client.submit-event.store'), [
        'title' => 'API Invalid Phone Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'physical',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $institution->getKey(),
        'persons' => [$person->getKey()],
        'submission_country_id' => ensureTestMalaysiaCountry()->getKey(),
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.test',
        'submitter_phone' => '12',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['submitter_phone']);
});
