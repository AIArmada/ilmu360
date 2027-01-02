<?php

use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Models\User;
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
function submitEventEntityAccessPayload(EventTerm $domainTag, EventTerm $disciplineTag, array $overrides = []): array
{
    return array_merge([
        'title' => 'Entity Access Submission',
        'description' => 'Entity access enforcement test.',
        'event_date' => now()->addDays(5)->format('Y-m-d'),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_format' => EventFormat::InPerson->value,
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

it('rejects guest submission when organizer institution is locked to members', function () {
    $lockedInstitution = Institution::factory()->create([
        'allow_public_event_submission' => false,
        'status' => 'verified',
    ]);

    $publicPerson = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventEntityAccessPayload($this->domainTag, $this->disciplineTag, [
            'primary_organizer_id' => $lockedInstitution->id,
            'persons' => [$publicPerson->id],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.primary_organizer_id']);
});

it('rejects guest submission when selected persons include locked person', function () {
    $publicInstitution = Institution::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    $lockedPerson = Person::factory()->create([
        'allow_public_event_submission' => false,
        'status' => 'verified',
    ]);

    setSubmitEventFormState(
        Livewire::test(Create::class),
        submitEventEntityAccessPayload($this->domainTag, $this->disciplineTag, [
            'primary_organizer_id' => $publicInstitution->id,
            'persons' => [$lockedPerson->id],
        ]),
    )
        ->call('submit')
        ->assertHasErrors(['data.persons.0']);

    expect(Event::query()->where('title', 'Entity Access Submission')->exists())->toBeFalse();
});

it('allows authenticated members to submit locked institution and person entities', function () {
    $user = User::factory()->create();

    $lockedInstitution = Institution::factory()->create([
        'allow_public_event_submission' => false,
        'status' => 'verified',
    ]);

    $lockedPerson = Person::factory()->create([
        'allow_public_event_submission' => false,
        'status' => 'verified',
    ]);

    $lockedInstitution->members()->syncWithoutDetaching([$user->id]);
    $lockedPerson->members()->syncWithoutDetaching([$user->id]);

    setSubmitEventFormState(
        Livewire::actingAs($user)->test(Create::class),
        submitEventEntityAccessPayload($this->domainTag, $this->disciplineTag, [
            'title' => 'Member Locked Access Event',
            'primary_organizer_id' => $lockedPerson->id,
            'persons' => [$lockedPerson->id],
            'location_type' => 'institution',
            'location_institution_id' => $lockedInstitution->id,
        ]),
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    $occurrence = submittedOccurrenceByTitle('Member Locked Access Event');
    $event = $occurrence->event;

    expect($event)->not->toBeNull();
    $organizerInvolvement = EventInvolvement::query()
        ->where('event_occurrence_id', $occurrence->getKey())
        ->where('role_code', 'organizer')
        ->first();
    expect($organizerInvolvement?->involveable_id)->toBe((string) $lockedPerson->getKey())
        ->and($event?->institution_id)->toBe($lockedInstitution->id);
});

it('forbids the institution-scoped dashboard submit flow for non-members', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'allow_public_event_submission' => false,
        'status' => 'verified',
    ]);

    $this->actingAs($user)
        ->get('/dashboard/institusi/tambah-majlis?institution='.$institution->id)
        ->assertNotFound();
});

it('removes institution-scoped dashboard submission and ignores the legacy institution query parameter', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    expect(Route::has('dashboard.institutions.submit-event'))->toBeFalse();

    Livewire::withQueryParams(['institution' => $institution->id])
        ->actingAs($user)
        ->test(Create::class)
        ->assertSet('scopedInstitutionId', null);
});

it('rejects tampered web scoped institution submissions and keeps public submissions under moderation', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'allow_public_event_submission' => true,
        'status' => 'verified',
    ]);

    setSubmitEventFormState(
        Livewire::actingAs($user)->test(Create::class),
        submitEventEntityAccessPayload($this->domainTag, $this->disciplineTag, [
            'title' => 'Tampered Scoped Institution Event',
            'primary_organizer_id' => $person->id,
            'persons' => [$person->id],
        ]),
    )
        ->set('data.scoped_institution_id', (string) $institution->getKey())
        ->call('submit')
        ->assertHasErrors(['data.scoped_institution_id']);
});
