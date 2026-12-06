<?php

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3).'/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

it('submits events with media through the frontend api', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $domainTag = submitEventTerm('domain');
    $person = Person::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    Sanctum::actingAs($user);

    $response = $this->post(route('api.client.submit-event.store'), [
        'title' => 'Frontend API Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'in_person',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $institution->getKey(),
        'persons' => [$person->getKey()],
        'submission_country_id' => ensureFrontendApiMalaysiaCountryExists(),
        'cover' => fakeGeneratedImageUpload('cover.jpg', 1600, 900),
        'poster' => fakeGeneratedImageUpload('poster.jpg', 1200, 1600),
        'gallery' => [fakeGeneratedImageUpload('gallery.jpg')],
    ], [
        'Accept' => 'application/json',
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.occurrence.title', 'Frontend API Event');

    $event = submittedOccurrenceByTitle('Frontend API Event');

    expect($event->getMedia('cover'))->toHaveCount(1)
        ->and($event->getMedia('poster'))->toHaveCount(1)
        ->and($event->getMedia('gallery'))->toHaveCount(1);
});

it('rejects frontend event submission cover and poster uploads with invalid aspect ratios', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    $this->post(route('api.client.submit-event.store'), [
        'title' => 'Invalid Ratio API Event',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'in_person',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'primary_organizer_id' => $institution->getKey(),
        'submission_country_id' => ensureFrontendApiMalaysiaCountryExists(),
        'submitter_name' => 'Guest User',
        'submitter_email' => 'guest@example.com',
        'cover' => fakeGeneratedImageUpload('cover-invalid.jpg', 1200, 800),
        'poster' => fakeGeneratedImageUpload('poster-invalid.jpg', 1600, 900),
    ], [
        'Accept' => 'application/json',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cover', 'poster']);
});

it('requires explicit country input and resolves the frontend event timezone', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $domainTag = submitEventTerm('domain');
    $person = Person::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    Sanctum::actingAs($user);

    $payload = [
        'title' => 'Frontend API Timezone Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'lain_waktu',
        'custom_time' => '20:15',
        'event_format' => 'in_person',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $institution->getKey(),
        'persons' => [$person->getKey()],
    ];

    $this->postJson(route('api.client.submit-event.store'), $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['submission_country_id']);

    $this->postJson(route('api.client.submit-event.store'), array_merge($payload, [
        'submission_country_id' => ensureFrontendApiMalaysiaCountryExists(),
    ]))
        ->assertCreated()
        ->assertJsonPath('data.event.title', 'Frontend API Timezone Event');

    $event = withGlobalOwnerContext(fn () => Event::query()->where('title', 'Frontend API Timezone Event')->firstOrFail());

    expect($event->timezone)->toBe('Asia/Kuala_Lumpur')
        ->and($event->starts_at?->timezone('Asia/Kuala_Lumpur')->format('H:i'))->toBe('20:15');
});

it('accepts any valid submission country uuid for frontend event submissions', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $domainTag = submitEventTerm('domain');
    $person = Person::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    $disabledCountryId = (string) ensureTestAddressCountry('SG', 'Singapore', 'SGP', ['Asia/Singapore'], '65')->getKey();

    syncPrimaryAddressForTest($institution, ['country_id' => $disabledCountryId]);

    $payload = [
        'title' => 'Frontend API Invalid Country Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'in_person',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $institution->getKey(),
        'persons' => [$person->getKey()],
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.test',
    ];

    $this->postJson(route('api.client.submit-event.store'), array_merge($payload, [
        'submission_country_id' => 'not-a-uuid',
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['submission_country_id']);

    $this->postJson(route('api.client.submit-event.store'), array_merge($payload, [
        'submission_country_id' => $disabledCountryId,
    ]))
        ->assertCreated()
        ->assertJsonPath('data.occurrence.title', 'Frontend API Invalid Country Event');

    $malaysianInstitution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    $this->postJson(route('api.client.submit-event.store'), array_merge($payload, [
        'title' => 'Frontend API Mismatched Country Event',
        'submission_country_id' => $disabledCountryId,
        'primary_organizer_id' => $malaysianInstitution->getKey(),
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['primary_organizer_id']);
});

it('requires guest event submissions to include email or phone', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $domainTag = submitEventTerm('domain');
    $person = Person::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    $this->postJson(route('api.client.submit-event.store'), [
        'title' => 'Guest Frontend API Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'in_person',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $institution->getKey(),
        'persons' => [$person->getKey()],
        'submission_country_id' => ensureFrontendApiMalaysiaCountryExists(),
        'submitter_name' => 'Guest Submitter',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['submitter_email', 'submitter_phone']);
});

it('allows online frontend event submissions without a live url', function () {
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $domainTag = submitEventTerm('domain');

    $this->postJson(route('api.client.submit-event.store'), [
        'title' => 'Online Frontend API Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'online',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $institution->getKey(),
        'submission_country_id' => ensureFrontendApiMalaysiaCountryExists(),
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.test',
    ])
        ->assertCreated()
        ->assertJsonPath('data.occurrence.title', 'Online Frontend API Event');

    expect(submittedOccurrenceByTitle('Online Frontend API Event')->links()->where('link_type', 'streaming')->exists())->toBeFalse();
});

it('requires a physical location for person-organized physical event submissions', function () {
    $person = Person::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $domainTag = submitEventTerm('domain');

    $this->postJson(route('api.client.submit-event.store'), [
        'title' => 'Person Physical Event',
        'description' => 'API description',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'event_date' => now()->addDay()->toDateString(),
        'prayer_time' => 'selepas_maghrib',
        'event_format' => 'in_person',
        'visibility' => 'public',
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'languages' => [languageId('ms')],
        'domain_tags' => [$domainTag->getKey()],
        'primary_organizer_id' => $person->getKey(),
        'submission_country_id' => ensureFrontendApiMalaysiaCountryExists(),
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.test',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['location_type']);
});
