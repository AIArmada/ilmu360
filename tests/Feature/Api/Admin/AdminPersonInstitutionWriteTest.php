<?php

use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Organizations\Actions\CreateOrganizationAction;
use AIArmada\Organizations\Models\Organization;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Organizations\Actions\SaveOrganizationAddressAction;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Places\Models\Venue;
use App\Models\User;
use App\Platform\Language\Models\Language;
use Database\Seeders\ScopedMemberRolesSeeder;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 3). '/Support/AdminApiFixtures.php';

beforeEach(function (): void {
    foreach (['parking', 'oku', 'women_section', 'ablution_area'] as $code) {
        FacilityType::factory()->create(['code' => $code, 'name' => Str::headline($code), 'is_active' => true]);
    }
});

it('rejects non-canonical donation channel owner type aliases through the admin api', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();

    Sanctum::actingAs($admin);

    foreach ([Institution::class, Person::class, Event::class, Organization::class, 'institutions', 'persons', 'events', 'organizations'] as $ownerType) {
        $this->postJson('/api/v1/admin/donation-channels', [
            'donatable_type' => $ownerType,
            'donatable_id' => (string) $institution->getKey(),
            'recipient' => 'Donation Recipient',
            'method' => 'bank_account',
            'bank_code' => 'MB2U0227',
            'account_number' => '1234567890',
        ])->assertUnprocessable()->assertJsonValidationErrors('donatable_type');
    }
});

it('accepts the canonical organization owner type through the admin api', function () {
    $admin = adminApiUser('super_admin');
    $organization = CreateOrganizationAction::make()->handle($admin, ['name' => 'Rumah Amal Admin']);

    app(SaveOrganizationAddressAction::class)->handle(
        (string) $admin->getKey(),
        (string) $organization->getKey(),
        ['country_id' => testMalaysiaCountryId(), 'line1' => 'Jalan Amal 1'],
    );

    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/donation-channels', [
        'donatable_type' => 'organization',
        'donatable_id' => (string) $organization->getKey(),
        'recipient' => 'Rumah Amal Admin',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'account_number' => '1234567890',
        'status' => 'pending',
    ])->assertCreated();

    $channel = DonationChannel::query()->findOrFail((string) $createResponse->json('data.record.route_key'));

    expect($channel->donatable_type)->toBe('organization')
        ->and($channel->donatable_id)->toBe((string) $organization->getKey())
        ->and($channel->bank_name)->toBe('Malayan Banking Berhad');
});

it('exposes membership claim review schema and can approve claims through the admin workflow endpoints', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();
    $claimant = User::factory()->create();
    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $claimant->getKey(),
            'status' => 'pending',
        ]);

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/membership-applications/'.$claim->getRouteKey().'/review-schema')
        ->assertOk()
        ->assertJsonPath('data.schema.action', 'review_membership_application')
        ->assertJsonPath('data.schema.conditional_rules.0.field', 'granted_role');

    $this->postJson('/api/v1/admin/membership-applications/'.$claim->getRouteKey().'/review', [
        'action' => 'approve',
        'granted_role' => 'admin',
        'reviewer_note' => 'Approved through admin API.',
    ])->assertOk()
        ->assertJsonPath('data.record.id', $claim->getKey())
        ->assertJsonPath('data.record.status', 'approved');

    expect($claim->fresh()?->status->value)->toBe('approved')
        ->and($claim->fresh()?->granted_role)->toBe('admin')
        ->and($claim->fresh()?->reviewer_id)->toBe($admin->getKey())
        ->and($institution->fresh()->members()->whereKey($claimant->getKey())->exists())->toBeTrue();
});

it('requires a valid granted role when approving a membership claim through the admin api', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();
    $claim = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create(['status' => 'pending']);

    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/admin/membership-applications/'.$claim->getRouteKey().'/review', [
        'action' => 'approve',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['granted_role']);

    expect($claim->fresh()?->status->value)->toBe('pending');
});

it('exposes admin person write schema and can create and update persons through the api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/people/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.schema.resource_key', 'people')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.slug_behavior', 'auto_managed')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/people')
        ->json('data.schema');

    $personFields = collect($schema['fields'] ?? [])->pluck('name')->all();

    expect(collect($schema['catalogs'] ?? [])->pluck('field')->all())
        ->toContain('address.country_id')
        ->toContain('address.area_assignments.administrative_district', 'address.area_assignments.administrative_subdivision')
        ->and($personFields)->toContain('address.country_id')
        ->and($personFields)->toContain('address.area_assignments')
        ->and($personFields)->not->toContain('address.country_code', 'address.country_key')
        ->and(collect($schema['conditional_rules'] ?? [])->pluck('field')->all())->not->toContain('address.country_id');

    $createResponse = $this->postJson('/api/v1/admin/people', [
        'name' => 'Admin API Created Person',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertCreated();

    $personRouteKey = (string) $createResponse->json('data.record.route_key');
    $person = Person::query()->findOrFail($personRouteKey);

    expect($person->name)->toBe('Admin API Created Person')
        ->and($person->slug)->toBe('admin-api-created-person-my')
        ->and($person->status)->toBe('verified')
        ->and($person->allow_public_event_submission)->toBeTrue();

    $this->putJson('/api/v1/admin/people/'.$personRouteKey, [
        'name' => 'Admin API Updated Person',
        'gender' => 'male',
        'status' => 'verified',
        'allow_public_event_submission' => true,
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Updated Person');
});

it('requires explicit country and still prohibits detailed address fields when creating persons through the admin api', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/admin/people', [
        'name' => 'Admin API Missing Person Country',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors([
            'address.country_id',
        ]);

    $this->postJson('/api/v1/admin/people', [
        'name' => 'Admin API Invalid Person Address',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Alamat Lama',
            'google_maps_url' => 'https://maps.google.com/?q=1,1',
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors([
            'address.line1',
            'address.google_maps_url',
        ]);
});

it('returns fresh person address data on admin GET requests after updates', function () {
    $this->seed(ScopedMemberRolesSeeder::class);

    $firstFixtures = ensureAdminApiSubdistrictFixtures();
    $secondFixtures = ensureAdminApiSubdistrictFixtures();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/people', [
        'name' => 'Admin API Address Freshness Person',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [
            'country_id' => $firstFixtures['country_id'],
            'state_id' => $firstFixtures['state_id'],
            'area_assignments' => [
                'administrative_district' => $firstFixtures['district_area_id'],
                'administrative_subdivision' => $firstFixtures['subdivision_area_id'],
            ],
        ],
    ])->assertCreated();

    $personRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->getJson('/api/v1/admin/people/'.$personRouteKey)
        ->assertOk()
        ->assertJsonPath('data.record.attributes.address.country_id', $firstFixtures['country_id'])
        ->assertJsonMissingPath('data.record.attributes.address.line1')
        ->assertJsonMissingPath('data.record.attributes.address.google_maps_url')
        ->assertJsonPath('data.record.attributes.address.area_assignments.administrative_district', $firstFixtures['district_area_id'])
        ->assertJsonPath('data.record.attributes.address.area_assignments.administrative_subdivision', $firstFixtures['subdivision_area_id']);

    $this->putJson('/api/v1/admin/people/'.$personRouteKey, [
        'name' => 'Admin API Address Freshness Person',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [
            'country_id' => $secondFixtures['country_id'],
            'state_id' => $secondFixtures['state_id'],
            'area_assignments' => [
                'administrative_district' => $secondFixtures['district_area_id'],
                'administrative_subdivision' => $secondFixtures['subdivision_area_id'],
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.address.country_id', $secondFixtures['country_id'])
        ->assertJsonMissingPath('data.record.attributes.address.line1')
        ->assertJsonMissingPath('data.record.attributes.address.google_maps_url')
        ->assertJsonPath('data.record.attributes.address.area_assignments.administrative_district', $secondFixtures['district_area_id'])
        ->assertJsonPath('data.record.attributes.address.area_assignments.administrative_subdivision', $secondFixtures['subdivision_area_id']);

    $this->getJson('/api/v1/admin/people/'.$personRouteKey)
        ->assertOk()
        ->assertJsonPath('data.record.attributes.address.country_id', $secondFixtures['country_id'])
        ->assertJsonMissingPath('data.record.attributes.address.line1')
        ->assertJsonMissingPath('data.record.attributes.address.google_maps_url')
        ->assertJsonPath('data.record.attributes.address.area_assignments.administrative_district', $secondFixtures['district_area_id'])
        ->assertJsonPath('data.record.attributes.address.area_assignments.administrative_subdivision', $secondFixtures['subdivision_area_id']);

    $person = Person::findOrFail($personRouteKey);
    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $this->getJson('/api/v1/admin/people?search=Admin%20API%20Address%20Freshness%20Person')
        ->assertOk()
        ->assertJsonPath('data.0.attributes.address.country_id', $secondFixtures['country_id'])
        ->assertJsonMissingPath('data.0.attributes.address.line1')
        ->assertJsonMissingPath('data.0.attributes.address.google_maps_url')
        ->assertJsonPath('data.0.attributes.address.area_assignments.administrative_district', $secondFixtures['district_area_id'])
        ->assertJsonPath('data.0.attributes.address.area_assignments.administrative_subdivision', $secondFixtures['subdivision_area_id']);
});

it('surfaces person update semantics and collection rules through the admin api schema', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/people', [
        'name' => 'Admin API Person Schema Surface',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertCreated();

    $schema = $this->getJson('/api/v1/admin/people/schema?operation=update&recordKey='.$createResponse->json('data.record.route_key'))
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('address'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('address'), 'mutation_semantics'))->toBe('deep_merge_when_present_visible_fields_only')
        ->and(data_get($fields->get('address'), 'clear_semantics.empty_object'))->toBe('invalid_without_country')
        ->and(data_get($fields->get('address'), 'prohibited_nested_fields'))->toContain('line1', 'google_maps_url')
        ->and(data_get($fields->get('address.country_id'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('address.country_id'), 'required_when_parent_present_on_update'))->toBeTrue()
        ->and(data_get($fields->get('language_ids'), 'collection_semantics.submitted_array'))->toBe('replace_relation_sync')
        ->and(data_get($fields->get('contactMethods'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('social_media'), 'input_normalization.handle_platforms'))->toContain('x')
        ->and(data_get($fields->get('social_media'), 'input_normalization.platform_aliases'))->toBeNull();
});

it('replaces person collections and still requires an explicit country when mutating address data through the admin api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $languageMalay = Language::where('code', 'ms')->first() ?? Language::query()->create([
        'code' => 'ms',
        'name' => 'Malay',
        'native' => 'Bahasa Melayu',
        'dir' => 'ltr',
    ]);

    $languageEnglish = Language::where('code', 'en')->first() ?? Language::query()->create([
        'code' => 'en',
        'name' => 'English',
        'native' => 'English',
        'dir' => 'ltr',
    ]);

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/people', [
        'name' => 'Admin API Person Collections',
        'gender' => 'male',
        'status' => 'verified',
        'language_ids' => [$languageMalay->id],
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
        'contactMethods' => [[
            'type' => 'phone',
            'value' => '0311111111',
            'purpose' => 'general',
            'is_public' => true,
        ]],
        'social_media' => [[
            'platform' => 'website',
            'url' => 'https://example.test/persons/admin-api-person-collections',
        ], [
            'platform' => 'instagram',
            'handle' => 'asal_penceramah',
        ]],
    ])->assertCreated();

    $personRouteKey = (string) $createResponse->json('data.record.route_key');
    $person = withGlobalOwnerContext(
        fn (): Person => Person::query()->with(['contactMethods', 'socialProfiles', 'languages'])->findOrFail($personRouteKey),
    );
    $originalContactIds = $person->contactMethods->modelKeys();
    $originalSocialMediaIds = $person->socialProfiles->modelKeys();

    $this->putJson('/api/v1/admin/people/'.$personRouteKey, [
        'name' => 'Admin API Person Collections',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['address.country_id']);

    $this->putJson('/api/v1/admin/people/'.$personRouteKey, [
        'name' => 'Admin API Person Collections Updated',
        'gender' => 'male',
        'status' => 'verified',
        'language_ids' => [$languageEnglish->id],
        'contactMethods' => [[
            'type' => 'whatsapp',
            'value' => '+60123456789',
            'purpose' => 'support',
            'is_public' => false,
        ]],
        'social_media' => [[
            'platform' => 'facebook',
            'url' => 'https://facebook.com/admin-api-person-collections-updated',
        ]],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Person Collections Updated')
        ->assertJsonPath('data.record.attributes.contacts.0.type', 'whatsapp')
        ->assertJsonPath('data.record.attributes.social_media.0.platform', 'facebook')
        ->assertJsonPath('data.record.attributes.social_media.0.handle', 'admin-api-person-collections-updated')
        ->assertJsonPath('data.record.attributes.social_media.0.url', 'https://facebook.com/admin-api-person-collections-updated');

    $person = withGlobalOwnerContext(
        fn (): Person => $person->refresh()->load(['contactMethods', 'socialProfiles', 'languages']),
    );

    expect($person->languages->pluck('id')->all())->toEqual([$languageEnglish->id])
        ->and($person->contactMethods)->toHaveCount(1)
        ->and($person->contactMethods->first()?->getRawOriginal('type'))->toBe('whatsapp')
        ->and($person->contactMethods->first()?->getRawOriginal('purpose'))->toBe('support')
        ->and(collect($person->contactMethods->modelKeys())->intersect($originalContactIds)->all())->toBeEmpty()
        ->and($person->socialProfiles)->toHaveCount(1)
        ->and($person->socialProfiles->first()?->getRawOriginal('platform'))->toBe('facebook')
        ->and($person->socialProfiles->first()?->handle)->toBe('admin-api-person-collections-updated')
        ->and($person->socialProfiles->first()?->url)->toBe('https://facebook.com/admin-api-person-collections-updated')
        ->and(collect($person->socialProfiles->modelKeys())->intersect($originalSocialMediaIds)->all())->toBeEmpty();

    $this->putJson('/api/v1/admin/people/'.$personRouteKey, [
        'name' => 'Admin API Person Collections Updated',
        'gender' => 'male',
        'status' => 'verified',
        'language_ids' => null,
        'contactMethods' => null,
        'social_media' => [],
    ])->assertOk();

    $person = withGlobalOwnerContext(
        fn (): Person => $person->refresh()->load(['contactMethods', 'socialProfiles', 'languages']),
    );

    expect($person->languages)->toBeEmpty()
        ->and($person->contactMethods)->toBeEmpty()
        ->and($person->socialProfiles)->toBeEmpty();
});

it('allows sparse venue address updates without resending the existing country through the admin api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/venues', [
        'name' => 'Admin API Sparse Venue Country',
        'type' => 'dewan',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Alamat Asal',
        ],
    ])->assertCreated();

    $venueRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->putJson('/api/v1/admin/venues/'.$venueRouteKey, [
        'name' => 'Admin API Sparse Venue Country',
        'type' => 'dewan',
        'status' => 'verified',
        'address' => [
            'line1' => 'Alamat Terkini Tanpa Country',
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.address.country_id', ensureAdminApiMalaysiaCountryExists())
        ->assertJsonPath('data.record.attributes.address.line1', 'Alamat Terkini Tanpa Country');

    expect(Venue::query()->findOrFail($venueRouteKey)->primaryAddress()?->country_id)->toBe(ensureAdminApiMalaysiaCountryExists())
        ->and(Venue::query()->findOrFail($venueRouteKey)->primaryAddress()?->line1)->toBe('Alamat Terkini Tanpa Country');
});

it('exposes admin institution write schema and can create and update institutions through the api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institutionSchema = $this->getJson('/api/v1/admin/institutions/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.schema.resource_key', 'institutions')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/institutions')
        ->json('data.schema');

    $statusField = collect($institutionSchema['fields'] ?? [])->firstWhere('name', 'status');

    expect(collect($institutionSchema['fields'] ?? [])->pluck('name')->all())
        ->toContain('address.country_id')
        ->and(collect($institutionSchema['fields'] ?? [])->pluck('name')->all())->not->toContain('address.country_code', 'address.country_key')
        ->and(collect($institutionSchema['conditional_rules'] ?? [])->pluck('field')->all())->not->toContain('address.country_id')
        ->and(data_get($statusField, 'allowed_values'))->toBe(['pending', 'verified', 'rejected', 'inactive'])
        ->and(data_get($institutionSchema, 'defaults.status'))->toBe('pending');

    $createResponse = $this->postJson('/api/v1/admin/institutions', [
        'name' => 'Admin API Institution',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertCreated();

    $institutionRouteKey = (string) $createResponse->json('data.record.route_key');
    $institution = Institution::query()->findOrFail($institutionRouteKey);

    expect($institution->display_name)->toBe('Admin API Institution')
        ->and($institution->status)->toBe(InstitutionStatus::Verified)
        ->and($institution->allow_public_event_submission)->toBeTrue();

    $this->putJson('/api/v1/admin/institutions/'.$institutionRouteKey, [
        'name' => 'Admin API Institution Updated',
        'type' => 'masjid',
        'status' => 'pending',
        'allow_public_event_submission' => true,
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Institution Updated');

    $this->putJson('/api/v1/admin/institutions/'.$institutionRouteKey, [
        'name' => 'Admin API Institution Updated',
        'type' => 'masjid',
        'status' => 'unverified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);
});

it('preserves institution address line1 when sparse map fields are updated through the admin api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/institutions', [
        'name' => 'Admin API Sparse Institution',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Alamat Asal Institusi',
        ],
    ])->assertCreated();

    $institutionRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->putJson('/api/v1/admin/institutions/'.$institutionRouteKey, [
        'name' => 'Admin API Sparse Institution',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'google_maps_url' => 'https://example.com/maps/institution',
            'latitude' => 3.123456,
            'longitude' => 101.654321,
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.address.line1', 'Alamat Asal Institusi')
        ->assertJsonPath('data.record.attributes.address.google_maps_url', fn (string $url): bool => str_contains($url, 'google.com/maps/search'))
        ->assertJsonPath('data.record.attributes.address.latitude', fn (mixed $latitude): bool => (float) $latitude === 3.123456)
        ->assertJsonPath('data.record.attributes.address.longitude', fn (mixed $longitude): bool => (float) $longitude === 101.654321);

    $institution = Institution::query()->findOrFail($institutionRouteKey);

    expect($institution->primaryAddress())->not->toBeNull()
        ->and($institution->primaryAddress()?->line1)->toBe('Alamat Asal Institusi')
        ->and($institution->primaryAddress()?->google_maps_url)->toContain('google.com/maps/search')
        ->and((float) $institution->primaryAddress()?->latitude)->toBe(3.123456)
        ->and((float) $institution->primaryAddress()?->longitude)->toBe(101.654321);
});

it('surfaces institution update semantics and nested item schemas through the admin api schema', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/institutions', [
        'name' => 'Admin API Institution Schema Surface',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertCreated();

    $schema = $this->getJson('/api/v1/admin/institutions/schema?operation=update&recordKey='.$createResponse->json('data.record.route_key'))
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');
    $contactItemFields = collect(data_get($fields->get('contactMethods'), 'item_schema.fields', []))->keyBy('name');
    $socialMediaItemFields = collect(data_get($fields->get('social_media'), 'item_schema.fields', []))->keyBy('name');

    expect(data_get($fields->get('address'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('address'), 'mutation_semantics'))->toBe('deep_merge_when_present')
        ->and(data_get($fields->get('address'), 'clear_semantics.empty_object'))->toBe('preserve_existing_when_record_has_address')
        ->and(data_get($fields->get('address.country_id'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('address.country_id'), 'required_on_update'))->toBeFalse()
        ->and(data_get($fields->get('contactMethods'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('contactMethods'), 'collection_semantics.submitted_array'))->toBe('replace_collection')
        ->and($contactItemFields->keys()->all())->toContain('type', 'value', 'purpose', 'is_public', 'sort_order')
        ->and(data_get($contactItemFields->get('value'), 'used_for_types'))->toContain('phone', 'whatsapp', 'email')
        ->and(data_get($fields->get('social_media'), 'collection_semantics.empty_array'))->toBe('clear_collection')
        ->and(data_get($fields->get('social_media'), 'input_normalization.handle_platforms'))->toContain('x')
        ->and(data_get($fields->get('social_media'), 'input_normalization.platform_aliases'))->toBeNull()
        ->and(data_get($fields->get('social_media'), 'input_normalization.canonical_storage.identifier_field'))->toBe('handle')
        ->and($socialMediaItemFields->keys()->all())->toContain('platform', 'handle', 'url', 'sort_order')
        ->and(data_get($fields->get('social_media'), 'item_schema.at_least_one_of'))->toBe(['handle', 'url']);
});

it('treats empty institution address objects as a no-op when the record already has an address', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/institutions', [
        'name' => 'Admin API Institution Empty Address',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Alamat Tidak Patut Hilang',
        ],
    ])->assertCreated();

    $institutionRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->putJson('/api/v1/admin/institutions/'.$institutionRouteKey, [
        'name' => 'Admin API Institution Empty Address',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.address.country_id', ensureAdminApiMalaysiaCountryExists())
        ->assertJsonPath('data.record.attributes.address.line1', 'Alamat Tidak Patut Hilang');

    expect(Institution::query()->findOrFail($institutionRouteKey)->primaryAddress()?->line1)->toBe('Alamat Tidak Patut Hilang');
});

it('replaces institution contacts and social media collections and canonicalizes handle urls through the admin api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/institutions', [
        'name' => 'Admin API Institution Collections',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
        'contactMethods' => [
            [
                'type' => 'phone',
                'value' => '0311111111',
                'purpose' => 'general',
                'is_public' => true,
            ],
            [
                'type' => 'email',
                'value' => 'asal@example.test',
                'purpose' => 'admin',
                'is_public' => false,
            ],
        ],
        'social_media' => [
            [
                'platform' => 'website',
                'url' => 'https://example.test/institutions/admin-api-institution-collections',
            ],
            [
                'platform' => 'instagram',
                'handle' => 'asal_handle',
            ],
        ],
    ])->assertCreated();

    $institutionRouteKey = (string) $createResponse->json('data.record.route_key');
    $institution = withGlobalOwnerContext(
        fn (): Institution => Institution::query()->with(['contactMethods', 'socialProfiles'])->findOrFail($institutionRouteKey),
    );
    $originalContactIds = $institution->contactMethods->modelKeys();
    $originalSocialMediaIds = $institution->socialProfiles->modelKeys();

    $this->putJson('/api/v1/admin/institutions/'.$institutionRouteKey, [
        'name' => 'Admin API Institution Collections Updated',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
        'contactMethods' => [
            [
                'type' => 'whatsapp',
                'value' => '+60123456789',
                'purpose' => 'support',
                'is_public' => false,
            ],
        ],
        'social_media' => [
            [
                'platform' => 'facebook',
                'url' => 'https://facebook.com/admin-api-institution-collections-updated',
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Institution Collections Updated')
        ->assertJsonPath('data.record.attributes.contacts.0.type', 'whatsapp')
        ->assertJsonPath('data.record.attributes.social_media.0.platform', 'facebook')
        ->assertJsonPath('data.record.attributes.social_media.0.handle', 'admin-api-institution-collections-updated')
        ->assertJsonPath('data.record.attributes.social_media.0.url', 'https://facebook.com/admin-api-institution-collections-updated');

    $institution = withGlobalOwnerContext(
        fn (): Institution => $institution->refresh()->load(['contactMethods', 'socialProfiles']),
    );

    $replacedContactIds = $institution->contactMethods->modelKeys();
    $replacedSocialMediaIds = $institution->socialProfiles->modelKeys();

    expect($institution->contactMethods)->toHaveCount(1)
        ->and($institution->contactMethods->first()?->getRawOriginal('type'))->toBe('whatsapp')
        ->and($institution->contactMethods->first()?->getRawOriginal('purpose'))->toBe('support')
        ->and(collect($replacedContactIds)->intersect($originalContactIds)->all())->toBeEmpty()
        ->and($institution->socialProfiles)->toHaveCount(1)
        ->and($institution->socialProfiles->first()?->getRawOriginal('platform'))->toBe('facebook')
        ->and($institution->socialProfiles->first()?->handle)->toBe('admin-api-institution-collections-updated')
        ->and($institution->socialProfiles->first()?->url)->toBe('https://facebook.com/admin-api-institution-collections-updated')
        ->and(collect($replacedSocialMediaIds)->intersect($originalSocialMediaIds)->all())->toBeEmpty();

    $this->putJson('/api/v1/admin/institutions/'.$institutionRouteKey, [
        'name' => 'Admin API Institution Collections Updated',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
        'contactMethods' => null,
        'social_media' => [],
    ])->assertOk();

    $institution = withGlobalOwnerContext(
        fn (): Institution => $institution->refresh()->load(['contactMethods', 'socialProfiles']),
    );

    expect($institution->contactMethods)->toBeEmpty()
        ->and($institution->socialProfiles)->toBeEmpty();
});

it('exposes institution contacts and social_media in admin-get-record response', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/institutions', [
        'name' => 'Admin API Get Record Contacts Institution',
        'type' => 'masjid',
        'status' => 'verified',
        'address' => ['country_id' => ensureAdminApiMalaysiaCountryExists()],
        'contactMethods' => [
            ['type' => 'email', 'value' => 'get-record@example.test', 'purpose' => 'general', 'is_public' => true],
        ],
        'social_media' => [
            ['platform' => 'facebook', 'url' => 'https://facebook.com/get-record-institution'],
        ],
    ])->assertCreated();

    $institutionRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->getJson('/api/v1/admin/institutions/'.$institutionRouteKey)
        ->assertOk()
        ->assertJsonPath('data.record.attributes.contacts.0.type', 'email')
        ->assertJsonPath('data.record.attributes.contacts.0.value', 'get-record@example.test')
        ->assertJsonPath('data.record.attributes.social_media.0.platform', 'facebook')
        ->assertJsonPath('data.record.attributes.social_media.0.handle', 'get-record-institution')
        ->assertJsonPath('data.record.attributes.social_media.0.url', 'https://facebook.com/get-record-institution');
});
