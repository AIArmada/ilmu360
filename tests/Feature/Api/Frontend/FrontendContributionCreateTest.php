<?php

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3). '/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

it('rejects unsupported files on public contribution update suggestions', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    Sanctum::actingAs($user);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]), [
        'poster' => fakeGeneratedImageUpload('institution-poster.jpg'),
    ], [
        'Accept' => 'application/json',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['files']);
});

it('does not infer country defaults for frontend form contracts', function () {
    $singapore = AddressCountry::query()->firstOrCreate(
        ['iso2' => 'SG'],
        [
            'name' => 'Singapore',
            'iso3' => 'SGP',
        ],
    );

    $submitEvent = $this->withHeader('X-Timezone', 'Asia/Singapore')
        ->getJson(route('api.client.forms.submit-event'))
        ->assertOk()
        ->json('data');

    $submitInstitution = $this->withHeader('X-Timezone', 'Asia/Singapore')
        ->getJson(route('api.client.forms.contributions.institutions'))
        ->assertOk()
        ->json('data');

    $submissionCountryField = collect($submitEvent['fields'])->firstWhere('name', 'submission_country_id');
    $submissionTimezoneField = collect($submitEvent['fields'])->firstWhere('name', 'submission_timezone');
    $submissionTimezoneRule = collect($submitEvent['conditional_rules'] ?? [])->firstWhere('field', 'submission_timezone');
    $institutionTypeField = collect($submitInstitution['fields'])->firstWhere('name', 'type');

    expect(data_get($submitEvent, 'defaults.submission_country_id'))->toBeNull()
        ->and(data_get($submitEvent, 'defaults.submission_timezone'))->toBeNull()
        ->and($submissionCountryField['type'])->toBe('uuid')
        ->and($submissionCountryField['allowed_values'])->toContain((string) $singapore->getKey())
        ->and($submissionTimezoneField['type'])->toBe('string')
        ->and($submissionTimezoneField['required'])->toBeFalse()
        ->and($submissionTimezoneField['options_by_country'][(string) $singapore->getKey()] ?? null)->toBe([])
        ->and($submissionTimezoneRule['required_when']['submission_country_id'] ?? null)->toBe([])
        ->and($institutionTypeField['required'])->toBeFalse()
        ->and($institutionTypeField['allowed_values'])->toContain('masjid', 'surau')
        ->and(data_get($submitInstitution, 'defaults.type'))->toBeNull()
        ->and(data_get($submitInstitution, 'defaults.address.country_id'))->toBeNull();
});

it('creates institution contribution requests through the frontend api', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    ensureFrontendApiMalaysiaCountryExists();
    config()->set('services.google.maps_api_key', 'test-maps-key');
    config()->set('services.google.places_enabled', true);
    config()->set('services.google.place_link_resolution_enabled', true);
    config()->set('services.google.places_server_api_key', 'test-server-key');
    Http::fake([
        'https://places.googleapis.com/v1/places/*' => Http::response([
            'id' => 'api_place_verified',
            'name' => 'places/api_place_verified',
            'displayName' => ['text' => 'Sultan Salahuddin Centre'],
            'primaryType' => 'mosque',
            'types' => ['mosque', 'tourist_attraction', 'place_of_worship', 'establishment'],
            'formattedAddress' => 'Jalan API, Malaysia',
            'addressComponents' => [
                ['longText' => 'Malaysia', 'shortText' => 'MY', 'types' => ['country', 'political']],
            ],
            'location' => ['latitude' => 3.139, 'longitude' => 101.6869],
            'websiteUri' => 'https://93.184.216.34/',
            'internationalPhoneNumber' => '+60 3-1234 5678',
            'googleMapsLinks' => [
                'placeUri' => 'https://maps.google.com/?cid=123456789',
            ],
        ], 200),
        'https://93.184.216.34/*' => Http::response(
            '<html><a href="https://www.facebook.com/masjidapi/">Facebook</a></html>',
            200,
            ['Content-Type' => 'text/html; charset=UTF-8'],
        ),
    ]);

    Sanctum::actingAs($user);

    $this->postJson(route('api.client.contributions.institutions.store'), [
        'description' => '<p>Institution description</p>',
        'logo' => fakeGeneratedImageUpload('institution-logo.jpg', 640, 640),
        'address' => [
            'google_place_id' => 'api_place_verified',
        ],
    ])
        ->assertCreated()
        ->assertJsonPath('message', __('Thank you. Your institution submission has been received. We will notify you if it is approved or rejected.'))
        ->assertJsonPath('data.institution.name', 'Sultan Salahuddin Centre');

    $institution = Institution::query()->where('name', 'Sultan Salahuddin Centre')->firstOrFail();

    expect($institution->status)->toBe(InstitutionStatus::Pending)
        ->and($institution->type)->toBe(InstitutionType::Masjid)
        ->and($institution->members()->whereKey($user->id)->exists())->toBeFalse()
        ->and(ContributionRequest::query()->where('entity_id', $institution->getKey())->exists())->toBeTrue()
        ->and($institution->getMedia('logo'))->toHaveCount(1)
        ->and($institution->primaryAddress()?->google_place_id)->toBe('api_place_verified')
        ->and($institution->primaryAddress()?->google_cid)->toBe('123456789')
        ->and($institution->primaryAddress()?->latitude)->toBe(3.139)
        ->and($institution->primaryAddress()?->longitude)->toBe(101.6869)
        ->and($institution->primaryAddress()?->formatted_address)->toBe('Jalan API, Malaysia')
        ->and(data_get($institution->primaryAddress()?->metadata, 'google_places.resource_name'))->toBe('places/api_place_verified')
        ->and($institution->contactMethods()->where('type', 'website')->value('value'))->toBe('https://93.184.216.34/')
        ->and($institution->contactMethods()->where('type', 'phone')->value('value'))->toBe('+60312345678')
        ->and($institution->socialProfiles()->where('platform', 'facebook')->value('handle'))->toBe('masjidapi');

    Http::assertSent(fn ($request): bool => str_starts_with((string) $request->url(), 'https://places.googleapis.com/v1/places/api_place_verified')
        && $request->hasHeader('X-Goog-FieldMask', '*')
        && $request->hasHeader('X-Goog-Api-Key', 'test-server-key'));
});

it('rejects institution api contributions without a verified Maps place', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);

    $this->postJson(route('api.client.contributions.institutions.store'), [
        'type' => 'masjid',
        'name' => 'Unverified API Institution',
        'address' => [],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['address.google_place_id']);

    config()->set('services.google.maps_api_key', 'test-maps-key');
    config()->set('services.google.places_enabled', true);
    config()->set('services.google.place_link_resolution_enabled', true);
    config()->set('services.google.places_server_api_key', 'test-server-key');
    Http::fake([
        'https://places.googleapis.com/v1/places/*' => Http::response([
            'id' => 'a-different-place',
            'addressComponents' => [['longText' => 'Malaysia', 'shortText' => 'MY', 'types' => ['country']]],
            'location' => ['latitude' => 3.139, 'longitude' => 101.6869],
        ], 200),
    ]);

    $this->postJson(route('api.client.contributions.institutions.store'), [
        'type' => 'masjid',
        'name' => 'Forged API Institution',
        'address' => ['google_place_id' => 'requested-place'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['address.google_place_id']);

    expect(Institution::query()->whereIn('name', ['Unverified API Institution', 'Forged API Institution'])->exists())->toBeFalse();
});

it('requires an explicit institution type when Google Maps cannot infer one', function () {
    $user = User::factory()->create();
    ensureFrontendApiMalaysiaCountryExists();
    config()->set('services.google.maps_api_key', 'test-maps-key');
    config()->set('services.google.places_enabled', true);
    config()->set('services.google.place_link_resolution_enabled', true);
    config()->set('services.google.places_server_api_key', 'test-server-key');
    Http::fake([
        'https://places.googleapis.com/v1/places/*' => Http::response([
            'id' => 'unclassified_place',
            'displayName' => ['text' => 'Pondok Selera'],
            'primaryType' => 'restaurant',
            'types' => ['restaurant', 'food', 'establishment'],
            'addressComponents' => [
                ['longText' => 'Malaysia', 'shortText' => 'MY', 'types' => ['country', 'political']],
            ],
            'location' => ['latitude' => 3.139, 'longitude' => 101.6869],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $this->postJson(route('api.client.contributions.institutions.store'), [
        'address' => ['google_place_id' => 'unclassified_place'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['type']);

    expect(Institution::query()->where('name', 'Pondok Selera')->exists())->toBeFalse();
});

it('creates person contribution requests with explicit country and institution fields', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $institution = Institution::factory()->create();
    $singaporeId = (string) ensureTestAddressCountry('SG', 'Singapore', 'SGP', ['Asia/Singapore'], '65')->getKey();

    Sanctum::actingAs($user);

    $this->withHeader('X-Timezone', 'Asia/Singapore')
        ->postJson(route('api.client.contributions.persons.store'), [
            'name' => 'Frontend API Scoped Country Person',
            'gender' => 'male',
            'middle_name' => 'Abdul',
            'family_name' => 'Rahman',
            'square' => fakeGeneratedImageUpload('speaker-square.jpg', 640, 640),
            'profile' => fakeGeneratedImageUpload('speaker-profile.jpg', 600, 800),
            'institutions' => [[
                'institution_id' => (string) $institution->getKey(),
                'position' => 'Ustaz',
                'is_primary' => true,
            ]],
            'address' => [
                'country_id' => $singaporeId,
                'state_id' => null,
            ],
        ])->assertCreated()
        ->assertJsonPath('data.person.name', 'Frontend API Scoped Country Person');

    $person = Person::query()
        ->with(['addresses', 'institutions'])
        ->where('name', 'Frontend API Scoped Country Person')
        ->firstOrFail();

    expect($person->primaryAddress()?->country_id)->toBe($singaporeId)
        ->and($person->middle_name)->toBe('Abdul')
        ->and($person->family_name)->toBe('Rahman')
        ->and($person->institutions->firstWhere('id', $institution->getKey())?->pivot?->position)->toBe('Ustaz')
        ->and($person->institutions->firstWhere('id', $institution->getKey())?->pivot?->is_primary)->toBeTruthy()
        ->and($person->slug)->toEndWith('-sg')
        ->and($person->getMedia('square'))->toHaveCount(1)
        ->and($person->getMedia('profile'))->toHaveCount(1)
        ->and(ContributionRequest::query()->where('entity_id', $person->getKey())->exists())->toBeTrue();
});

it('applies the contribution update media constraints to frontend creation', function () {
    Sanctum::actingAs(User::factory()->create());

    $this->postJson(route('api.client.contributions.institutions.store'), [
        'address' => ['google_place_id' => 'api_place_verified'],
        'cover' => fakeGeneratedImageUpload('institution-cover.jpg', 600, 600),
        'gallery' => array_fill(0, 11, fakeGeneratedImageUpload('institution-gallery.jpg', 320, 240)),
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['cover', 'gallery']);

    $this->postJson(route('api.client.contributions.persons.store'), [
        'name' => 'Frontend API Invalid Person Photos',
        'gender' => 'male',
        'address' => ['country_id' => ensureFrontendApiMalaysiaCountryExists()],
        'square' => fakeGeneratedImageUpload('speaker-square.jpg', 600, 800),
        'profile' => fakeGeneratedImageUpload('speaker-profile.jpg', 640, 640),
        'contactMethods' => [['type' => 'invalid', 'value' => 'invalid']],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['square', 'profile', 'contactMethods.0.type']);
});

it('requires explicit country and still prohibits detailed address fields when creating persons through the frontend api', function () {
    $user = User::factory()->create();

    Sanctum::actingAs($user);

    $this->postJson(route('api.client.contributions.persons.store'), [
        'name' => 'Frontend API Missing Person Country',
        'gender' => 'male',
        'address' => [
            'state_id' => null,
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['address.country_id']);

    $this->postJson(route('api.client.contributions.persons.store'), [
        'name' => 'Frontend API Invalid Person Address',
        'gender' => 'male',
        'address' => [
            'country_id' => ensureFrontendApiMalaysiaCountryExists(),
            'line1' => 'Alamat Lama',
            'google_maps_url' => 'https://maps.google.com/?q=1,1',
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors([
            'address.line1',
            'address.google_maps_url',
        ]);
});
