<?php

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\PlaceLookup\Actions\NormalizeGoogleMapsInputAction;
use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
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

it('exposes authenticated contribution update contracts and permission-gated direct edit media support', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Community institution',
    ]);
    $institution->addMedia(fakeGeneratedImageUpload('context-cover.jpg', 1600, 900))->toMediaCollection('cover');
    $institution->addMedia(fakeGeneratedImageUpload('context-gallery.jpg', 1600, 900))->toMediaCollection('gallery');

    assignInstitutionOwnerForFrontendApi($owner, $institution);

    Sanctum::actingAs($visitor);

    $visitorResponse = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]))->assertOk();

    Sanctum::actingAs($owner);

    $ownerResponse = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]))->assertOk();

    $fields = collect($ownerResponse->json('data.fields'));

    expect($visitorResponse->json('data.can_direct_edit'))->toBeFalse()
        ->and($visitorResponse->json('data.direct_edit_media_fields'))->toBe(['logo', 'cover', 'gallery'])
        ->and($ownerResponse->json('data.can_direct_edit'))->toBeFalse()
        ->and($ownerResponse->json('data.direct_edit_media_fields'))->toBe(['logo', 'cover', 'gallery'])
        ->and($ownerResponse->json('data.current_media.cover.0.url'))->not->toBeNull()
        ->and($ownerResponse->json('data.current_media.gallery.0.url'))->not->toBeNull()
        ->and($fields->pluck('name')->all())->toContain('description', 'social_media')
        ->and($fields->firstWhere('name', 'type')['allowed_values'])->toContain('masjid')
        ->and($ownerResponse->json('data.initial_state.description'))->toBe('Community institution');
});

it('does not grant institution direct edit access from bearer token abilities alone', function () {
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Community institution',
    ]);

    $visitorToken = $visitor->createToken('visitor-device', ['institution.update'])->plainTextToken;

    $response = $this->withToken($visitorToken)
        ->getJson(route('api.client.forms.contributions.suggest', [
            'subjectType' => 'institusi',
            'subject' => $institution->slug,
        ]))->assertOk();

    expect($response->json('data.can_direct_edit'))->toBeFalse()
        ->and($response->json('data.direct_edit_media_fields'))->toBe(['logo', 'cover', 'gallery']);
});

it('allows administrator direct edit access over bearer tokens without token abilities', function () {
    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Community institution',
    ]);

    $owner->assignRole('admin');

    $ownerToken = $owner->createToken('owner-device', [])->plainTextToken;

    $response = $this->withToken($ownerToken)
        ->getJson(route('api.client.forms.contributions.suggest', [
            'subjectType' => 'institusi',
            'subject' => $institution->slug,
        ]))->assertOk();

    expect($response->json('data.can_direct_edit'))->toBeTrue()
        ->and($response->json('data.direct_edit_media_fields'))->toBe(['logo', 'cover', 'gallery'])
        ->and($response->json('data.initial_state.description'))->toBe('Community institution');
});

it('reflects administrator role grants and removals on an existing bearer token', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Community institution',
    ]);

    $token = $user->createToken('institution-role-drift-check', [])->plainTextToken;

    $this->withToken($token)
        ->getJson(route('api.client.forms.contributions.suggest', [
            'subjectType' => 'institusi',
            'subject' => $institution->slug,
        ]))
        ->assertOk()
        ->assertJsonPath('data.can_direct_edit', false);

    $user->assignRole('admin');

    $this->withToken($token)
        ->getJson(route('api.client.forms.contributions.suggest', [
            'subjectType' => 'institusi',
            'subject' => $institution->slug,
        ]))
        ->assertOk()
        ->assertJsonPath('data.can_direct_edit', true);

    $user->removeRole('admin');

    $this->withToken($token)
        ->getJson(route('api.client.forms.contributions.suggest', [
            'subjectType' => 'institusi',
            'subject' => $institution->slug,
        ]))
        ->assertOk()
        ->assertJsonPath('data.can_direct_edit', false);
});

it('normalizes event update context to public organizer values and exposes lookup metadata', function () {
    $user = User::factory()->create();
    $startsAt = now()->addDays(3)->setTime(20, 15);
    $endsAt = now()->addDays(3)->setTime(21, 30);
    $institution = Institution::factory()->create([
        'type' => 'masjid',
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'title' => 'API Contract Event',
        'slug' => 'api-contract-event',
        'status' => 'approved',
        'institution_id' => $institution->getKey(),
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'delivery_mode' => 'in_person',
        'visibility' => 'public',
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
    ]);

    withGlobalOwnerContext(fn () => $event->setPrimaryOrganizer($institution));

    Sanctum::actingAs($user);

    $response = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]))->assertOk();

    $initialStateKeys = array_keys($response->json('data.initial_state'));
    $fields = collect($response->json('data.fields'));
    $fieldNames = $fields->pluck('name')->all();

    expect($response->json('data.initial_state.primary_organizer_id'))->toBe((string) $institution->getKey())
        ->and($response->json('data.initial_state.event_date'))->toBe($event->fresh()->starts_at?->timezone('Asia/Kuala_Lumpur')->toDateString())
        ->and($response->json('data.initial_state.custom_time'))->toBe($event->fresh()->starts_at?->timezone('Asia/Kuala_Lumpur')->format('H:i'))
        ->and($fields->firstWhere('name', 'primary_organizer_id')['type'])->toBe('uuid')
        ->and($fields->firstWhere('name', 'language_ids')['catalog'])->toContain('/api/v1/catalogs/languages')
        ->and($fields->firstWhere('name', 'person_ids')['catalog'])->toContain('/api/v1/catalogs/submit-persons')
        ->and($fieldNames)->toContain(
            'event_date',
            'prayer_time',
            'custom_time',
            'end_time',
            'primary_organizer_id',
            'location_same_as_institution',
            'location_type',
            'location_institution_id',
            'location_venue_id',
        )
        ->and($fieldNames)->not->toContain('starts_at', 'ends_at', 'institution_id', 'venue_id', 'timing_mode', 'prayer_reference', 'prayer_offset', 'prayer_display_text', 'primary_organizer_kind', 'primary_organizer_institution_id', 'primary_organizer_person_id')
        ->and($initialStateKeys)->not->toContain('starts_at', 'ends_at', 'institution_id', 'venue_id', 'timing_mode', 'prayer_reference', 'prayer_offset', 'prayer_display_text', 'primary_organizer_kind', 'primary_organizer_institution_id', 'primary_organizer_person_id');
});

it('exposes event media fields for visitors and maintainers', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $institution = Institution::factory()->create([
        'type' => 'masjid',
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => $institution->getKey(),
        'starts_at' => now()->addDays(4)->setTime(20, 0),
        'ends_at' => now()->addDays(4)->setTime(21, 0),
    ]);

    withGlobalOwnerContext(fn () => $event->setPrimaryOrganizer($institution));

    $event->addMedia(UploadedFile::fake()->image('context-cover.jpg', 1600, 900))->toMediaCollection('cover');
    $event->addMedia(UploadedFile::fake()->image('context-poster.jpg', 1200, 1600))->toMediaCollection('poster');
    $event->addMedia(UploadedFile::fake()->image('context-gallery.jpg', 1600, 900))->toMediaCollection('gallery');

    assignInstitutionOwnerForFrontendApi($owner, $institution);

    Sanctum::actingAs($visitor);

    $visitorResponse = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]))->assertOk();

    Sanctum::actingAs($owner);

    $ownerResponse = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]))->assertOk();

    expect($visitorResponse->json('data.can_direct_edit'))->toBeFalse()
        ->and($visitorResponse->json('data.direct_edit_media_fields'))->toBe(['cover', 'poster', 'gallery'])
        ->and($ownerResponse->json('data.can_direct_edit'))->toBeFalse()
        ->and($ownerResponse->json('data.direct_edit_media_fields'))->toBe(['cover', 'poster', 'gallery'])
        ->and($ownerResponse->json('data.current_media.cover.0.url'))->not->toBeNull()
        ->and($ownerResponse->json('data.current_media.poster.0.url'))->not->toBeNull()
        ->and($ownerResponse->json('data.current_media.gallery.0.thumb_url'))->not->toBeNull();
});

it('accepts helper-shaped event timing updates on public contribution suggestions', function () {
    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'type' => 'masjid',
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => $institution->getKey(),
        'starts_at' => now()->addDays(2)->setTime(19, 0),
        'ends_at' => now()->addDays(2)->setTime(20, 0),
    ]);

    withGlobalOwnerContext(fn () => $event->setPrimaryOrganizer($institution));

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $targetDate = now()->addDays(5)->toDateString();

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]), [
        'event_date' => $targetDate,
        'prayer_time' => 'lain_waktu',
        'custom_time' => '20:15',
        'end_time' => '21:30',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $event = $event->fresh();

    expect($event->starts_at?->timezone('Asia/Kuala_Lumpur')->toDateString())->toBe($targetDate)
        ->and($event->starts_at?->timezone('Asia/Kuala_Lumpur')->format('H:i'))->toBe('20:15')
        ->and($event->ends_at?->timezone('Asia/Kuala_Lumpur')->format('H:i'))->toBe('21:30');
});

it('allows direct contribution updates to clear nullable institution fields', function () {
    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Old description',
    ]);

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]), [
        'description' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    expect($institution->fresh()->description)->toBeNull();
});

it('blocks direct api contribution updates while any pending request exists', function () {
    $owner = User::factory()->create();
    $otherProposer = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'description' => 'Old description',
    ]);

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->getKey(),
        'proposer_id' => $otherProposer->getKey(),
        'status' => ContributionRequestStatus::Pending,
    ]);

    Sanctum::actingAs($owner);

    $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subject' => $institution->slug,
    ]))
        ->assertOk()
        ->assertJsonPath('data.pending_update_blocked', true);

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subject' => $institution->slug,
    ]), [
        'description' => 'New description',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['data'])
        ->assertJsonPath('errors.data.0', __('A contribution request for this record is already pending. Please wait for it to be reviewed before submitting another.'));

    expect($institution->fresh()->description)->toBe('Old description')
        ->and(ContributionRequest::query()
            ->where('entity_type', $institution->getMorphClass())
            ->where('entity_id', $institution->getKey())
            ->count())->toBe(1);
});

it('exposes speaker media fields for visitors and maintainers', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $visitor = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $person->addMedia(UploadedFile::fake()->image('context-avatar.jpg', 1200, 1200))->toMediaCollection('avatar');
    $person->addMedia(UploadedFile::fake()->image('context-square.jpg', 1200, 1200))->toMediaCollection('square');
    $person->addMedia(UploadedFile::fake()->image('context-gallery.jpg', 1600, 900))->toMediaCollection('gallery');

    assignPersonOwnerForFrontendApi($owner, $person);

    Sanctum::actingAs($visitor);

    $visitorResponse = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]))->assertOk();

    Sanctum::actingAs($owner);

    $ownerResponse = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]))->assertOk();

    expect($visitorResponse->json('data.can_direct_edit'))->toBeFalse()
        ->and($visitorResponse->json('data.direct_edit_media_fields'))->toBe(['avatar', 'square', 'profile', 'gallery'])
        ->and($ownerResponse->json('data.can_direct_edit'))->toBeFalse()
        ->and($ownerResponse->json('data.direct_edit_media_fields'))->toBe(['avatar', 'square', 'profile', 'gallery'])
        ->and($ownerResponse->json('data.current_media.avatar.0.url'))->not->toBeNull()
        ->and($ownerResponse->json('data.current_media.square.0.url'))->not->toBeNull()
        ->and($ownerResponse->json('data.current_media.gallery.0.thumb_url'))->not->toBeNull();
});

it('allows direct institution gallery uploads on public contribution update suggestions', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]), [
        'gallery' => [fakeGeneratedImageUpload('institution-gallery.jpg', 1600, 900)],
    ], [
        'Accept' => 'application/json',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    expect($institution->fresh()?->getMedia('gallery'))->toHaveCount(1);
});

it('accepts SVG institution logos on public contribution update suggestions', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="120" height="120"><rect width="120" height="120" fill="#185aa0"/></svg>';

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]), [
        'logo' => UploadedFile::fake()->createWithContent('institution-logo.svg', $svg),
    ], [
        'Accept' => 'application/json',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    expect($institution->fresh()?->getMedia('logo'))->toHaveCount(1);
});

it('stages proposed institution media and reviewer notes until a different reviewer approves', function (string $role) {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $contributor = User::factory()->create();
    $reviewer = User::factory()->create();
    $reviewer->assignRole('admin');
    $institution = Institution::factory()->create(['status' => 'verified']);
    $institution->addMedia(fakeGeneratedImageUpload('published-cover.jpg', 1600, 900))->toMediaCollection('cover');
    $publishedCoverId = $institution->getFirstMedia('cover')?->getKey();

    match ($role) {
        'owner' => assignInstitutionOwnerForFrontendApi($contributor, $institution),
        'moderator', 'admin' => $contributor->assignRole(Role::findOrCreate($role, 'web')),
        default => null,
    };

    Sanctum::actingAs($contributor);

    $response = $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]), [
        'cover' => fakeGeneratedImageUpload('new-cover.jpg', 1600, 900),
        'proposer_note' => 'The current cover is out of date.',
    ], [
        'Accept' => 'application/json',
    ])
        ->assertCreated()
        ->assertJsonPath('data.mode', 'review')
        ->assertJsonPath('data.request.proposer_note', 'The current cover is out of date.');

    $request = ContributionRequest::query()->findOrFail($response->json('data.request.id'));
    expect($request->getMedia('pending_media'))->toHaveCount(1)
        ->and($institution->fresh()->getFirstMedia('cover')?->getKey())->toBe($publishedCoverId);

    $approveUrl = route('api.client.contributions.approve', ['requestId' => $request->getKey()]);
    $this->postJson($approveUrl)->assertForbidden();

    Sanctum::actingAs($reviewer);
    $this->postJson($approveUrl)->assertOk();

    expect($request->fresh()->getMedia('pending_media'))->toBeEmpty()
        ->and($institution->fresh()->getFirstMedia('cover')?->getKey())->not->toBe($publishedCoverId);
})->with(['visitor', 'owner', 'moderator', 'admin']);

it('rejects partially filled donation channels on public contribution update suggestions', function () {
    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    Sanctum::actingAs($owner);

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->slug,
    ]), [
        'donation_channels' => [
            [
                'recipient' => 'Jawatankuasa Masjid',
                'method' => 'bank_account',
                'bank_code' => 'MB2U0227',
                'bank_name' => 'Malayan Banking Berhad',
                'account_number' => '12345678',
            ],
            [
                'recipient' => 'Jawatankuasa Surau',
                'method' => 'ewallet',
                'ewallet_provider' => 'unsupported',
            ],
        ],
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['donation_channels.1.ewallet_provider', 'donation_channels.1.ewallet_handle']);

    expect($institution->fresh()->donationChannels()->count())->toBe(0);
});

it('documents donation channel item fields in the institution suggest contract', function () {
    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    Sanctum::actingAs($owner);

    $contract = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => ContributionSubjectType::Institution->publicRouteSegment(),
        'subject' => $institution->slug,
    ]))->assertOk()->json('data');

    $field = collect($contract['fields'])->firstWhere('name', 'donation_channels');
    $itemFields = collect(data_get($field, 'item_schema.fields', []))->keyBy('name');

    expect(data_get($field, 'item_schema.type'))->toBe('object')
        ->and($itemFields->keys()->all())->toContain('recipient', 'method', 'currency', 'bank_name', 'bank_code', 'account_number', 'iban', 'swift_bic', 'routing_code', 'is_default')
        ->and(data_get($itemFields->get('duitnow_type'), 'allowed_values'))->toBe(['business', 'mobile'])
        ->and(data_get($itemFields->get('ewallet_provider'), 'allowed_values'))->toContain('bigpay');
});

it('stores donation channels on mobile institution contributions', function () {
    $user = User::factory()->create();
    ensureFrontendApiMalaysiaCountryExists();
    config()->set('services.google.maps_api_key', 'test-maps-key');
    config()->set('services.google.places_enabled', true);
    config()->set('services.google.place_link_resolution_enabled', true);
    config()->set('services.google.places_server_api_key', 'test-server-key');

    Http::fake([
        'https://places.googleapis.com/v1/places/*' => Http::response([
            'id' => 'api_place_donation',
            'name' => 'places/api_place_donation',
            'displayName' => ['text' => 'Masjid Donasi API'],
            'primaryType' => 'mosque',
            'types' => ['mosque', 'place_of_worship'],
            'formattedAddress' => 'Jalan Donasi, Malaysia',
            'addressComponents' => [
                ['longText' => 'Malaysia', 'shortText' => 'MY', 'types' => ['country', 'political']],
            ],
            'location' => ['latitude' => 3.14, 'longitude' => 101.68],
        ], 200),
    ]);

    Sanctum::actingAs($user);

    $this->postJson(route('api.client.contributions.institutions.store'), [
        'type' => 'masjid',
        'name' => 'Masjid Donasi API',
        'address' => ['google_place_id' => 'api_place_donation'],
        'donation_channels' => [[
            'label' => 'Tabung API',
            'recipient' => 'Masjid Donasi API',
            'method' => 'bank_account',
            'bank_code' => 'MB2U0227',
            'account_number' => '1234567890',
        ]],
    ])->assertCreated();

    $institution = Institution::query()->where('name', 'Masjid Donasi API')->firstOrFail();
    $channel = $institution->donationChannels()->firstOrFail();

    expect($channel->label)->toBe('Tabung API')
        ->and($channel->currency)->toBe('MYR')
        ->and($channel->status)->toBe(DonationChannelStatus::Pending)
        ->and($channel->account_number)->toBe('1234567890');
});

it('returns only region address keys in the person suggest context state', function () {
    $owner = User::factory()->create();
    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $country = AddressCountry::query()->findOrFail($countryId);
    $geo = createTestPackageGeography('Negeri Konteks Penceramah API', 'Daerah Konteks Penceramah API', null, country: $country);

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
        'state_id' => (string) $geo['state']->getKey(),
        'area_assignments' => ['administrative_district' => (string) $geo['district']->getKey()],
        'line1' => 'Jalan Lama 1',
        'line2' => 'Taman Lama',
        'postcode' => '50000',
        'latitude' => 3.139,
        'longitude' => 101.6869,
        'google_maps_url' => 'https://maps.google.com/?q=3.1390,101.6869',
        'google_place_id' => 'person-suggest-place',
        'waze_url' => 'https://waze.com/ul?ll=3.1390,101.6869',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    Sanctum::actingAs($owner);

    $response = $this->getJson(route('api.client.forms.contributions.suggest', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]))->assertOk();

    expect($response->json('data.initial_state.address'))->toBe([
        'country_id' => $countryId,
        'area_assignments' => [
            'administrative_district' => (string) $geo['district']->getKey(),
        ],
    ]);
});

it('rejects unchanged person region-only address round trips as validation errors', function () {
    $owner = User::factory()->create();
    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $country = AddressCountry::query()->findOrFail($countryId);
    $geo = createTestPackageGeography('Negeri Pusing Balik Penceramah API', 'Daerah Pusing Balik Penceramah API', null, country: $country);

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
        'state_id' => (string) $geo['state']->getKey(),
        'area_assignments' => ['administrative_district' => (string) $geo['district']->getKey()],
        'line1' => 'Alamat Warisan',
        'google_maps_url' => 'https://maps.google.com/?q=3.1390,101.6869',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    Sanctum::actingAs($owner);

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]), [
        'address' => [
            'country_id' => $countryId,
            'area_assignments' => [
                'administrative_district' => (string) $geo['district']->getKey(),
            ],
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['data']);

    $person = $person->fresh('addresses');
    expect($person?->primaryAddress()?->line1)->toBe('Alamat Warisan')
        ->and($person?->primaryAddress()?->google_maps_url)->toBe('https://maps.google.com/?q=3.1390,101.6869');
});

it('preserves hidden person address details during region-only direct updates', function () {
    $owner = User::factory()->create();
    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $country = AddressCountry::query()->findOrFail($countryId);
    $geo = createTestPackageGeography('Negeri Kekal Butiran Penceramah API', 'Daerah Kekal Butiran Penceramah API', null, country: $country);
    $updatedDistrict = createTestAddressArea('Daerah Baharu Penceramah API', 2, $geo['area_state_link']->addressArea, $country);

    $person = Person::factory()->create([
        'name' => 'Penceramah Lama API',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
        'state_id' => (string) $geo['state']->getKey(),
        'area_assignments' => ['administrative_district' => (string) $geo['district']->getKey()],
        'line1' => 'Alamat Warisan',
        'google_maps_url' => 'https://maps.google.com/?q=3.1390,101.6869',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]), [
        'name' => 'Penceramah Dikemas Kini API',
        'address' => [
            'country_id' => $countryId,
            'area_assignments' => [
                'administrative_district' => (string) $updatedDistrict->getKey(),
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $person = $person->fresh('addresses');

    $expectedGoogleMapsUrl = app(NormalizeGoogleMapsInputAction::class)->handle([
        'google_maps_url' => 'https://maps.google.com/?q=3.1390,101.6869',
    ])['google_maps_url'];

    expect($person?->name)->toBe('Penceramah Dikemas Kini API')
        ->and($person?->primaryAddress()?->areaAssignments()->where('role', 'administrative_district')->first()?->address_area_id)->toBe((string) $updatedDistrict->getKey())
        ->and($person?->primaryAddress()?->areaAssignments()->where('role', 'administrative_subdivision')->first()?->address_area_id)->toBeNull()
        ->and($person?->primaryAddress()?->line1)->toBe('Alamat Warisan')
        ->and($person?->primaryAddress()?->google_maps_url)->toBe($expectedGoogleMapsUrl);
});

it('allows direct person avatar uploads on public contribution update suggestions', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]), [
        'avatar' => fakeGeneratedImageUpload('person-avatar.jpg', 1200, 1200),
    ], [
        'Accept' => 'application/json',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $person = $person->fresh(['media']);

    expect($person?->hasMedia('avatar'))->toBeTrue()
        ->and($person?->public_avatar_url)->not->toBe('');
});

it('allows direct person square uploads on public contribution update suggestions', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $squareUpload = fakeGeneratedImageUpload('person-square.png', 1200, 1200);

    $owner = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]), [
        'square' => $squareUpload,
    ], [
        'Accept' => 'application/json',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $person = $person->fresh(['media']);

    expect($person?->hasMedia('square'))->toBeTrue()
        ->and($person?->getFirstMediaUrl('square'))->not->toBe('');
});

it('allows direct person gallery uploads on public contribution update suggestions', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]), [
        'gallery' => [fakeGeneratedImageUpload('person-gallery.jpg', 1200, 1200)],
    ], [
        'Accept' => 'application/json',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    expect($person->fresh()?->getMedia('gallery'))->toHaveCount(1);
});

it('rejects unsupported person media files on public contribution update suggestions', function () {
    $owner = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    assignPersonOwnerForFrontendApi($owner, $person);
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'penceramah',
        'subject' => $person->slug,
    ]), [
        'poster' => fakeGeneratedImageUpload('person-poster.jpg'),
    ], [
        'Accept' => 'application/json',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['files']);
});

it('maps public event organizer values back to persistence classes during direct updates', function () {
    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'type' => 'masjid',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'starts_at' => now()->setTimezone('Asia/Kuala_Lumpur')->startOfDay()->addHours(10)->utc(),
        'ends_at' => now()->setTimezone('Asia/Kuala_Lumpur')->startOfDay()->addHours(12)->utc(),
        'timezone' => 'Asia/Kuala_Lumpur',
        'timing_mode' => TimingMode::Absolute->value,
        'prayer_reference' => null,
        'prayer_offset' => null,
        'live_url' => 'https://live.example.test/watch',
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'gender' => 'all',
        'age_group' => ['all_ages'],
        'delivery_mode' => 'in_person',
        'visibility' => 'public',
    ]);

    withGlobalOwnerContext(fn () => $event->setPrimaryOrganizer($institution));

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->postJson(route('api.client.contributions.suggest.store', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]), [
        'primary_organizer_id' => $person->getKey(),
        'live_url' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    expect($event->fresh()->live_url)->toBeNull();
});

it('allows direct event cover, poster, and gallery uploads on public contribution update suggestions', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => $institution->getKey(),
    ]);

    withGlobalOwnerContext(fn () => $event->setPrimaryOrganizer($institution));

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    $owner->assignRole('admin');
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]), [
        'cover' => fakeGeneratedImageUpload('event-cover.jpg', 1600, 900),
        'poster' => fakeGeneratedImageUpload('event-poster.jpg', 1200, 1600),
        'gallery' => [fakeGeneratedImageUpload('event-gallery.jpg', 1200, 800)],
    ], [
        'Accept' => 'application/json',
    ])
        ->assertOk()
        ->assertJsonPath('data.mode', 'direct_edit');

    $event = $event->fresh(['media']);

    expect($event?->getMedia('cover'))->toHaveCount(1)
        ->and($event?->getMedia('poster'))->toHaveCount(1)
        ->and($event?->getMedia('gallery'))->toHaveCount(1);
});

it('rejects direct event cover and poster uploads with invalid aspect ratios', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $owner = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $event = Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'institution_id' => $institution->getKey(),
    ]);

    withGlobalOwnerContext(fn () => $event->setPrimaryOrganizer($institution));

    assignInstitutionOwnerForFrontendApi($owner, $institution);
    Sanctum::actingAs($owner);

    $this->post(route('api.client.contributions.suggest.store', [
        'subjectType' => 'majlis',
        'subject' => $event->slug,
    ]), [
        'cover' => fakeGeneratedImageUpload('event-cover-invalid.jpg', 1200, 800),
        'poster' => fakeGeneratedImageUpload('event-poster-invalid.jpg', 1600, 900),
    ], [
        'Accept' => 'application/json',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['cover', 'poster']);
});
