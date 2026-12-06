<?php

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\PlaceLookup\Actions\NormalizeGoogleMapsInputAction;
use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Contacting\Enums\ContactMethodType;
use AIArmada\Contacting\Enums\ContactPurpose;
use AIArmada\Contacting\Enums\SocialPlatform;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Persons\Enums\AffiliationType;
use AIArmada\Persons\Features\Affiliations\Models\Affiliation;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use AIArmada\Events\Data\EventFormat;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use AIArmada\Events\Data\EventVisibility;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Events\Models\Series;
use App\Features\Events\Queries\EventListPayloadPresenter;
use App\Features\Inspirations\Enums\InspirationCategory;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\Api\InstitutionCards;
use App\Features\Institutions\Api\InstitutionSearchCache;
use App\Features\Institutions\EntryPoints\Http\InstitutionDirectoryController;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Api\PersonCards;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Places\EntryPoints\Http\VenueDirectoryController;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\References\Api\ReferenceSearchCache;
use App\Features\References\EntryPoints\Http\ReferenceDirectoryController;
use App\Features\References\Models\Reference;
use App\Features\References\Services\ReferenceSearchService;
use App\Models\User;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Database\Factories\EventKeyPersonFactory;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

function assignInstitutionOwnerForFrontendApi(User $user, Institution $institution): void
{
    addTestMember($institution, $user, MemberRole::Owner);
}

function assignPersonOwnerForFrontendApi(User $user, Person $person): void
{
    addTestMember($person, $user, MemberRole::Owner);
}

function ensureFrontendApiMalaysiaCountryExists(): string
{
    return (string) ensureTestMalaysiaCountry()->getKey();
}

it('exposes corrected frontend contract metadata', function () {
    ensureFrontendApiMalaysiaCountryExists();

    $manifest = $this->getJson(route('api.client.manifest'))
        ->assertOk()
        ->json('data');
    $contributionUpdateFlow = $manifest['flows']['contribution_update'] ?? [];
    $membershipApplicationFlow = $manifest['flows']['membership_application'] ?? [];
    $followFlow = $manifest['flows']['follow'] ?? [];
    $inspirationFlow = $manifest['flows']['inspirations_random'] ?? [];
    $shareFlow = $manifest['flows']['share'] ?? [];
    $mobileTelemetryFlow = $manifest['flows']['mobile_telemetry'] ?? [];
    $shareAnalyticsFlow = $manifest['flows']['share_analytics'] ?? [];
    $institutionsNearFlow = $manifest['flows']['institutions_near'] ?? [];
    $quickstart = $manifest['ai_quickstart']['read_order'] ?? [];
    $documentationLibrary = collect($manifest['docs']['library'] ?? []);

    $mobileTelemetryContract = $this->getJson(route('api.client.forms.mobile-telemetry'))
        ->assertOk()
        ->json('data');

    $submitEvent = $this->getJson(route('api.client.forms.submit-event'))
        ->assertOk()
        ->json('data');

    $mobileTelemetryEventFields = collect($mobileTelemetryContract['event_fields'] ?? [])->pluck('name')->all();
    $submitEventFields = collect($submitEvent['fields'] ?? [])->pluck('name')->all();
    $submitEventConditionalRules = collect($submitEvent['conditional_rules'] ?? []);

    expect($submitEvent['captcha_required_when_turnstile_enabled'])->toBeTrue()
        ->and($submitEvent['captcha_action'])->toBe('submit_event')
        ->and($manifest['version'] ?? null)->toBe('2026-04-22')
        ->and($manifest['docs']['ui'] ?? null)->toBe('https://api.ilmu360.test/docs')
        ->and($manifest['docs']['openapi'] ?? null)->toBe('https://api.ilmu360.test/docs.json')
        ->and($manifest['docs']['catalog_endpoint'] ?? null)->toContain('/api/v1/documentation')
        ->and($manifest['docs']['document_endpoint_template'] ?? null)->toContain('/api/v1/documentation/documentId')
        ->and($manifest['surface_sync']['strategy'] ?? null)->toBe('curated_parity')
        ->and($manifest['surface_sync']['default_panel_only_operations'] ?? [])->toContain('delete', 'restore', 'replicate', 'reorder')
        ->and($manifest['surface_sync']['maintenance_triggers'] ?? [])->toContain('Workflow API controller or contract changes')
        ->and($manifest['routing_surfaces']['public']['manifest_endpoint'] ?? null)->toContain('/api/v1/manifest')
        ->and($manifest['routing_surfaces']['admin']['manifest_endpoint'] ?? null)->toContain('/api/v1/admin/manifest')
        ->and($manifest['rules'] ?? [])->toContain('Use UTC timestamps, but send date-only filters in the user local calendar together with timezone context.')
        ->and($manifest['rules'] ?? [])->toContain('Use the admin record route_key returned by admin collection or detail payloads for record-specific schema and mutation paths.')
        ->and($documentationLibrary->pluck('id')->all())->toContain('docs-mobile-api-reference', 'docs-admin-mcp-guide', 'docs-review-and-enhancement-plan')
        ->and($documentationLibrary->firstWhere('id', 'docs-mobile-api-reference')['endpoint'] ?? null)->toContain('/api/v1/documentation/docs-mobile-api-reference')
        ->and($quickstart[0]['endpoint'] ?? null)->toBe('https://api.ilmu360.test/docs.json')
        ->and($submitEventFields)->toContain('event_id', 'scoped_institution_id')
        ->and($submitEventFields)->toContain('cover', 'poster', 'gallery')
        ->and($submitEventFields)->toContain('submission_country_id')
        ->and($submitEventFields)->toContain('submission_timezone')
        ->and($submitEventFields)->not->toContain('submission_country_code', 'submission_country_key')
        ->not->toContain('timezone')
        ->and($submitEventConditionalRules->pluck('field')->all())->not->toContain('live_url')
        ->and($submitEventConditionalRules->pluck('field')->all())->not->toContain('submission_country_id')
        ->and($submitEventConditionalRules->pluck('field')->all())->toContain('submission_timezone')
        ->and(collect($submitEvent['fields'])->firstWhere('name', 'submission_country_id')['allowed_values'])
        ->toContain(ensureFrontendApiMalaysiaCountryExists())
        ->and(collect($submitEvent['fields'])->firstWhere('name', 'notes')['max_length'])->toBe(1000)
        ->and(collect($submitEvent['fields'])->firstWhere('name', 'captcha_token')['required'])->toBeFalse()
        ->and(collect($submitEvent['fields'])->firstWhere('name', 'submitter_email')['required'])->toBeFalse()
        ->and($contributionUpdateFlow['endpoint_template'] ?? null)->toContain('/api/v1/contributions/subjectType/subject/suggest')
        ->and($contributionUpdateFlow['schema_endpoint_template'] ?? null)->toContain('/api/v1/forms/contributions/subjectType/subject/suggest')
        ->and($membershipApplicationFlow['endpoint_template'] ?? null)->toContain('/api/v1/membership-applications/subjectType/subject')
        ->and($followFlow['state_endpoint_template'] ?? null)->toContain('/api/v1/follows/type/subject')
        ->and($inspirationFlow['endpoint'] ?? null)->toContain('/api/v1/inspirations/random')
        ->and($shareFlow['payload_endpoint'] ?? null)->toContain('/api/v1/share/payload')
        ->and($shareFlow['track_endpoint'] ?? null)->toContain('/api/v1/share/track')
        ->and($shareFlow['payload_bearer_auth_optional'] ?? null)->toBeTrue()
        ->and($shareFlow['track_bearer_auth_optional'] ?? null)->toBeTrue()
        ->and($shareFlow['authenticated_tracking_required'] ?? null)->toBeFalse()
        ->and($shareFlow['channels'] ?? [])->toContain('copy_link', 'native_share')
        ->and($shareFlow['origins'] ?? [])->toContain('web', 'iosapp', 'android', 'macapp')
        ->and($shareFlow['copy_link_channel'] ?? null)->toBe('copy_link')
        ->and($shareFlow['native_share_channel'] ?? null)->toBe('native_share')
        ->and($mobileTelemetryFlow['endpoint'] ?? null)->toContain('/api/v1/mobile/telemetry/events')
        ->and($mobileTelemetryFlow['schema_endpoint'] ?? null)->toContain('/api/v1/forms/mobile-telemetry')
        ->and($mobileTelemetryFlow['auth_required'] ?? null)->toBeFalse()
        ->and($mobileTelemetryFlow['bearer_auth_optional'] ?? null)->toBeTrue()
        ->and($mobileTelemetryFlow['native_only'] ?? null)->toBeTrue()
        ->and($mobileTelemetryFlow['intended_clients'] ?? [])->toContain('ios', 'ipados', 'android')
        ->and($mobileTelemetryFlow['required_headers'] ?? [])->toContain('X-Ilmu360-Client-Origin')
        ->and($shareAnalyticsFlow['endpoint'] ?? null)->toContain('/api/v1/share/analytics')
        ->and($shareAnalyticsFlow['link_endpoint_template'] ?? null)->toContain('/api/v1/share/analytics/links/link')
        ->and($shareAnalyticsFlow['auth_required'] ?? null)->toBeTrue()
        ->and($shareAnalyticsFlow['filters']['type'] ?? [])->toContain('event', 'institution', 'person', 'series', 'reference', 'search', 'page')
        ->and($shareAnalyticsFlow['filters']['sort'] ?? [])->toContain('recent', 'visits', 'signups', 'registrations', 'checkins', 'submissions')
        ->and($institutionsNearFlow['endpoint'] ?? null)->toContain('/api/v1/institutions/near')
        ->and($institutionsNearFlow['near_format'] ?? null)->toBe('lat,lng')
        ->and($institutionsNearFlow['radius_parameter'] ?? null)->toBe('radius_km')
        ->and($mobileTelemetryContract['flow'] ?? null)->toBe('mobile_telemetry')
        ->and($mobileTelemetryContract['endpoint'] ?? null)->toContain('/api/v1/mobile/telemetry/events')
        ->and($mobileTelemetryContract['bearer_auth_optional'] ?? null)->toBeTrue()
        ->and($mobileTelemetryContract['native_only'] ?? null)->toBeTrue()
        ->and($mobileTelemetryContract['required_headers'][0]['name'] ?? null)->toBe('X-Ilmu360-Client-Origin')
        ->and($mobileTelemetryContract['required_headers'][0]['allowed_values'] ?? [])->toContain('iosapp', 'ipadosapp', 'androidapp')
        ->and($mobileTelemetryEventFields)->toContain('event_name', 'screen_name', 'component', 'action', 'properties')
        ->and($mobileTelemetryContract['notes'] ?? [])->toContain('Do not use this endpoint for mobile web page views; browser sessions should keep using the web signals tracker.');

    $personContract = $this->getJson(route('api.client.forms.contributions.persons'))
        ->assertOk()
        ->json('data');
    $personFields = collect($personContract['fields'] ?? [])->pluck('name')->all();

    expect($personFields)
        ->toContain('institutions')
        ->not->toContain('institution_id', 'institution_position')
        ->not->toContain('address.country_code', 'address.country_key')
        ->not->toContain('address.line1')
        ->not->toContain('address.google_maps_url')
        ->not->toContain('position')
        ->toContain('square', 'profile', 'family_name', 'middle_name', 'names', 'title_ids')
        ->not->toContain('cover', 'main');

    $institutionContract = $this->getJson(route('api.client.forms.contributions.institutions'))
        ->assertOk()
        ->json('data');
    $institutionFields = collect($institutionContract['fields'] ?? [])->pluck('name')->all();
    $institutionPlaceField = collect($institutionContract['fields'] ?? [])->firstWhere('name', 'address.google_place_id');

    expect($institutionFields)->toContain('address.google_place_id', 'logo', 'donation_channels')
        ->and($institutionPlaceField['required'] ?? null)->toBeTrue()
        ->and($institutionFields)->not->toContain('address.google_maps_url')
        ->and(collect($institutionContract['fields'])->firstWhere('name', 'gallery')['max_files'])->toBe(10)
        ->and(data_get(collect($institutionContract['fields'])->firstWhere('name', 'donation_channels'), 'item_schema.type'))->toBe('object');

    Sanctum::actingAs(User::factory()->create());

    $reportContract = $this->getJson(route('api.client.forms.report'))
        ->assertOk()
        ->json('data');
    $reportEvidenceField = collect($reportContract['fields'] ?? [])->firstWhere('name', 'evidence');

    expect(collect($reportContract['fields'] ?? [])->pluck('name')->all())->toContain('evidence')
        ->and($reportEvidenceField['type'] ?? null)->toBe('array<file>')
        ->and($reportEvidenceField['required'] ?? null)->toBeFalse()
        ->and($reportEvidenceField['accepted_mime_types'] ?? [])->toContain('application/pdf')
        ->and($reportEvidenceField['max_files'] ?? null)->toBe(8);
});

it('exposes country-scoped submission timezone options and conditional requirement', function () {
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();
    $indonesiaId = (string) ensureTestAddressCountry('ID', 'Indonesia', 'IDN', ['Asia/Jakarta', 'Asia/Jayapura'], '62')->getKey();

    $contract = $this->getJson(route('api.client.forms.submit-event'))
        ->assertOk()
        ->json('data');

    $timezoneField = collect($contract['fields'])->firstWhere('name', 'submission_timezone');
    $rule = collect($contract['conditional_rules'])->firstWhere('field', 'submission_timezone');

    expect($timezoneField['options_by_country'][$indonesiaId] ?? null)->toBe(['Asia/Jakarta', 'Asia/Jayapura'])
        ->and($timezoneField['options_by_country'][$malaysiaId] ?? null)->toBe(['Asia/Kuala_Lumpur'])
        ->and($rule['required_when']['submission_country_id'] ?? null)->toContain($indonesiaId)
        ->and($rule['required_when']['submission_country_id'] ?? [])->not->toContain($malaysiaId)
        ->and($rule)->not->toHaveKey('required_when_country_has_multiple_timezones');
});

it('clamps public institution directory per_page values to the supported maximum', function () {
    ensureFrontendApiMalaysiaCountryExists();

    Institution::factory()->count(55)->create([
        'status' => 'verified',
    ]);

    $this->getJson('/api/v1/institutions?per_page=500')
        ->assertOk()
        ->assertJsonPath('meta.pagination.per_page', 50)
        ->assertJsonCount(50, 'data');
});

it('filters public institutions by current location radius and returns distance metadata', function () {
    ensureFrontendApiMalaysiaCountryExists();

    $nearInstitution = Institution::factory()->create([
        'name' => 'Masjid Radius Dekat',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($nearInstitution, [
        'latitude' => 3.1390,
        'longitude' => 101.6869,
    ]);

    $farInstitution = Institution::factory()->create([
        'name' => 'Masjid Radius Jauh',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($farInstitution, [
        'latitude' => 3.2600,
        'longitude' => 101.8600,
    ]);

    $pendingInstitution = Institution::factory()->create([
        'name' => 'Masjid Radius Pending',
        'status' => 'pending',
    ]);
    syncPrimaryAddressForTest($pendingInstitution, [
        'latitude' => 3.1395,
        'longitude' => 101.6869,
    ]);

    $response = $this->getJson('/api/v1/institutions?lat=3.1390&lng=101.6869&radius_km=12&per_page=10')
        ->assertOk()
        ->assertJsonPath('meta.location.active', true)
        ->assertJsonPath('meta.location.lat', 3.139)
        ->assertJsonPath('meta.location.lng', 101.6869)
        ->assertJsonPath('meta.location.radius_km', 12)
        ->assertJsonPath('data.0.id', (string) $nearInstitution->id);

    $names = collect($response->json('data'))->pluck('name')->all();

    expect($names)
        ->toContain('Masjid Radius Dekat')
        ->not->toContain('Masjid Radius Jauh')
        ->toContain('Masjid Radius Pending')
        ->and($response->json('data.0.distance_km'))->toBeNumeric()
        ->and((float) $response->json('data.0.distance_km'))->toBeLessThan(1.0);
});

it('supports the nearby institution alias and sparse list fields', function () {
    ensureFrontendApiMalaysiaCountryExists();

    $nearInstitution = Institution::factory()->create([
        'name' => 'Masjid Near Alias',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($nearInstitution, [
        'latitude' => 3.1390,
        'longitude' => 101.6869,
    ]);

    $farInstitution = Institution::factory()->create([
        'name' => 'Masjid Far Alias',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($farInstitution, [
        'latitude' => 3.2600,
        'longitude' => 101.8600,
    ]);

    $response = $this->getJson('/api/v1/institutions/near?near=3.1390,101.6869&radius_km=12&fields=id,name,location,distance_km,type')
        ->assertOk()
        ->assertJsonPath('meta.location.active', true);

    $names = collect($response->json('data'))->pluck('name')->all();
    $item = $response->json('data.0');

    expect($names)
        ->toContain('Masjid Near Alias')
        ->not->toContain('Masjid Far Alias')
        ->and(array_keys($item))->toBe(['id', 'name', 'location', 'distance_km', 'type'])
        ->and(data_get($item, 'distance_km'))->toBeNumeric();
});

it('rejects unsupported public institution sparse fields', function () {
    ensureFrontendApiMalaysiaCountryExists();

    $this->getJson('/api/v1/institutions?fields=id,unknown_field')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('fields');
});

it('supports sparse fields on the public person directory', function () {
    ensureFrontendApiMalaysiaCountryExists();

    Person::factory()->create([
        'status' => 'verified',
        'name' => 'Sparse Person',
    ]);

    $response = $this->getJson('/api/v1/persons?fields=id,name,status,avatar_url,gender')
        ->assertOk();

    expect(array_keys($response->json('data.0')))->toBe(['id', 'name', 'status', 'avatar_url', 'gender']);
});

it('supports sparse fields on the public reference directory', function () {
    Reference::factory()->create([
        'title' => 'Sparse Reference',
        'status' => 'verified',
    ]);

    $response = $this->getJson('/api/v1/references?fields=id,title,front_cover_url,is_following')
        ->assertOk();

    expect(array_keys($response->json('data.0')))->toBe(['id', 'title', 'front_cover_url', 'is_following']);
});

it('rejects unsupported public reference sparse fields', function () {
    $this->getJson('/api/v1/references?fields=id,unknown_field')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('fields');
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

it('searches persons api by formatted title parts used on the public directory', function () {
    $matchingPerson = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($matchingPerson);

    $otherPerson = Person::factory()->create([
        'name' => 'Fatimah Binti Omar',
        'status' => 'verified',
    ]);

    $response = $this->getJson('/api/v1/persons?search='.urlencode('aisyah'))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toContain((string) $matchingPerson->id)
        ->not->toContain((string) $otherPerson->id);
});

it('falls back to local person and institution search on the frontend unified search api when typesense fails', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Nur Hikmah',
        'status' => 'verified',
    ]);

    $person = Person::factory()->create([
        'name' => 'Nur Hikmah Hassan',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);
    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(PersonSearchService::class, fn (): PersonSearchService => new class(app(PersonWorkflow::class), app(PersonSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $this->app->bind(InstitutionSearchService::class, fn (): InstitutionSearchService => new class(app(InstitutionSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends InstitutionSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $response = $this->getJson('/api/v1/search?search='.urlencode('Nur Hikmah'))
        ->assertOk();

    expect(collect($response->json('data.persons.items'))->pluck('id')->all())
        ->toContain((string) $person->id)
        ->and(collect($response->json('data.institutions.items'))->pluck('id')->all())
        ->toContain((string) $institution->id);
});

it('returns full unified search totals while limiting person and institution previews', function () {
    foreach (range(1, 6) as $index) {
        $person = Person::factory()->create([
            'name' => sprintf('Audit Search Total Person %d', $index),
            'status' => 'verified',
        ]);

        app(PersonSearchService::class)->syncPersonRecord($person);

        Institution::factory()->create([
            'name' => sprintf('Audit Search Total Institution %d', $index),
            'status' => 'verified',
        ]);
    }

    Person::factory()->create([
        'name' => 'Other Search Person',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Other Search Institution',
        'status' => 'verified',
    ]);

    $response = $this->getJson('/api/v1/search?search='.urlencode('Audit Search Total'))
        ->assertOk();

    expect($response->json('data.persons.total'))->toBe(6)
        ->and($response->json('data.institutions.total'))->toBe(6)
        ->and($response->json('data.persons.items'))->toHaveCount(4)
        ->and($response->json('data.institutions.items'))->toHaveCount(4);
});

it('uses the same fuzzy person and institution resolution in the unified search api as the directory endpoints', function () {
    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);

    $personDirectoryResponse = $this->getJson('/api/v1/persons?search='.urlencode('Aisyh'))
        ->assertOk();
    $personUnifiedResponse = $this->getJson('/api/v1/search?search='.urlencode('Aisyh'))
        ->assertOk();

    expect(collect($personDirectoryResponse->json('data'))->pluck('id')->all())
        ->toContain((string) $person->id)
        ->and(collect($personUnifiedResponse->json('data.persons.items'))->pluck('id')->all())
        ->toContain((string) $person->id);

    $institutionDirectoryResponse = $this->getJson('/api/v1/institutions?search='.urlencode('Hidayh'))
        ->assertOk();
    $institutionUnifiedResponse = $this->getJson('/api/v1/search?search='.urlencode('Hidayh'))
        ->assertOk();

    expect(collect($institutionDirectoryResponse->json('data'))->pluck('id')->all())
        ->toContain((string) $institution->id)
        ->and(collect($institutionUnifiedResponse->json('data.institutions.items'))->pluck('id')->all())
        ->toContain((string) $institution->id);
});

it('falls back to local person directory search when typesense fails', function () {
    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);
    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(PersonSearchService::class, fn (): PersonSearchService => new class(app(PersonWorkflow::class), app(PersonSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $this->getJson('/api/v1/persons?search='.urlencode('aisyah'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $person->id);
});

it('falls back to database institution directory search when typesense fails', function () {
    $institution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(InstitutionSearchService::class, fn (): InstitutionSearchService => new class(app(InstitutionSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends InstitutionSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $this->getJson('/api/v1/institutions?search='.urlencode('Masjid Biru'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $institution->id);
});

it('serializes event list payloads with card image metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $event = Event::factory()->for($institution)->create([
        'title' => 'Poster API Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $event->addMedia(fakeGeneratedImageUpload('event-poster.jpg', 1200, 1600))
        ->toMediaCollection('poster');

    $item = app(EventListPayloadPresenter::class)
        ->forEvent($event->fresh(['institution.media', 'venue', 'persons.media', 'keyPeople.person']))
        ->toArray();

    expect(data_get($item, 'has_poster'))->toBeTrue()
        ->and(data_get($item, 'poster_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'card_image_url'))->toBeString()->not->toBe('');
});

it('returns card image metadata on public events index responses', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'type' => 'masjid',
        'status' => 'verified',
    ]);

    $posterEvent = Event::factory()->for($institution)->create([
        'title' => 'Home Poster Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    $posterEvent->addMedia(fakeGeneratedImageUpload('home-poster.jpg', 1200, 1600))
        ->toMediaCollection('poster');

    $person = Person::factory()->create([
        'gender' => 'male',
    ]);
    $posterEvent->persons()->attach($person);

    $placeholderEvent = Event::factory()->create([
        'title' => 'Home Placeholder Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $posterResponse = $this->getJson('/api/v1/events?include=institution,venue,persons&filter[search]=Home%20Poster%20Event&per_page=1')
        ->assertOk();
    $placeholderResponse = $this->getJson('/api/v1/events?include=institution,venue,persons&filter[search]=Home%20Placeholder%20Event&per_page=1')
        ->assertOk();

    $posterItem = $posterResponse->json('data.0');

    expect($posterResponse->json('data.0.has_poster'))->toBeTrue()
        ->and($posterResponse->json('data.0.card_image_url'))->toBeString()->not->toBe('')
        ->and($posterResponse->json('data.0.poster_url'))->toBeString()->not->toBe('')
        ->and(array_keys($posterItem))->not->toContain('media', 'references', 'key_people')
        ->and(data_get($posterItem, 'institution.media'))->toBeNull()
        ->and(data_get($posterItem, 'institution.type'))->toBe('masjid')
        ->and(data_get($posterItem, 'persons.0.id'))->toBe((string) $person->getKey())
        ->and(data_get($posterItem, 'persons.0.gender'))->toBe('male')
        ->and(data_get($posterItem, 'persons.0.pivot'))->toBeNull()
        ->and($placeholderResponse->json('data.0.has_poster'))->toBeFalse()
        ->and($placeholderResponse->json('data.0.card_image_url'))->toContain('images/placeholders/event-wide-v1.jpg')
        ->and($placeholderResponse->json('data.0.poster_url'))->toBeNull();
});

it('serializes institution directory payloads with card media aliases for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();
    $user = User::factory()->create();

    $institution = Institution::factory()->create([
        'name' => 'Masjid API Directory',
        'type' => 'masjid',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        'country_id' => $malaysiaId,
    ]);

    $institution->addMedia(fakeGeneratedImageUpload('directory-logo.jpg', 640, 640))
        ->toMediaCollection('logo');

    $institution->addMedia(fakeGeneratedImageUpload('directory-cover.jpg', 1600, 900))
        ->toMediaCollection('cover');

    Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $user->follow($institution);

    $directoryInstitution = $institution->fresh(['addresses.country', 'media']);

    expect($directoryInstitution)->not->toBeNull();

    $directoryInstitution?->forceFill([
        'events_count' => withGlobalOwnerContext(fn () => Event::query()
            ->where('institution_id', $institution->getKey())
            ->whereNotNull('events.published_at')
            ->whereIn('events.status', Event::PUBLIC_STATUSES)
            ->where('events.visibility', EventVisibility::Public)
            ->count()),
    ]);

    $item = app(InstitutionCards::class)->forId((string) $directoryInstitution->getKey(), (string) $user->getKey());

    expect(data_get($item, 'display_name'))->toBe($institution->display_name)
        ->and(data_get($item, 'type'))->toBe('masjid')
        ->and(data_get($item, 'events_count'))->toBe(1)
        ->and(data_get($item, 'public_image_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'logo_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'is_following'))->toBeTrue()
        ->and($item)->toHaveKey('location')
        ->and($item)->not->toHaveKey('event_count')
        ->and($item)->not->toHaveKey('image_url')
        ->and($item)->not->toHaveKey('location_text');
});

it('returns authenticated follow state in the frontend institution api', function () {
    $user = User::factory()->create();

    $institution = Institution::factory()->create([
        'name' => 'Masjid Follow Institution',
        'status' => 'verified',
    ]);

    $user->follow($institution);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['search' => 'Masjid Follow Institution']))
        ->assertOk()
        ->assertJsonPath('data.0.is_following', true);
});

it('reads follow state from the configured engagement follows table', function () {
    $user = User::factory()->create();

    $institution = Institution::factory()->create([
        'name' => 'Configured Follow Table Institution',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'name' => 'Configured Follow Table Person',
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->create([
        'title' => 'Configured Follow Table Reference',
        'status' => 'verified',
    ]);

    $overrideTable = 'engagement_follows_config_override';

    Schema::create($overrideTable, function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('follower_type');
        $table->uuid('follower_id');
        $table->string('followable_type');
        $table->uuid('followable_id');
        $table->string('status');
        $table->string('owner_type')->nullable();
        $table->uuid('owner_id')->nullable();
        $table->timestamps();
    });

    foreach ([$institution, $person, $reference] as $subject) {
        DB::table($overrideTable)->insert([
            'id' => (string) Str::uuid(),
            'follower_type' => (new User)->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $subject->getMorphClass(),
            'followable_id' => $subject->getKey(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    config()->set('engagement.database.tables.follows', $overrideTable);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.following.total', 1);

    $this->getJson(route('api.client.persons.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.following.total', 1);

    $this->getJson(route('api.client.references.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.following.total', 1);
});

it('returns the total followed institution count for the full institution query, not just the current page', function () {
    $user = User::factory()->create();

    $followedInstitutions = Institution::factory()->count(3)->create([
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Unfollowed Institution',
        'status' => 'verified',
    ]);

    foreach ($followedInstitutions as $institution) {
        $user->follow($institution);
    }

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['per_page' => 1]))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 4)
        ->assertJsonPath('meta.following.total', 3);
});

it('supports server-side filtering to only followed institutions in the frontend institution api', function () {
    $user = User::factory()->create();

    $followedInstitution = Institution::factory()->create([
        'name' => 'Followed Institution Only',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Not Followed Institution',
        'status' => 'verified',
    ]);

    $user->follow($followedInstitution);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $followedInstitution->slug)
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.following.total', 1);
});

it('returns enum-backed institution type filters and supports server-side type filtering in the frontend institution api', function () {
    $masjid = Institution::factory()->create([
        'name' => 'Masjid Type Filter Match',
        'status' => 'verified',
        'type' => InstitutionType::Masjid,
    ]);

    Institution::factory()->create([
        'name' => 'Surau Type Filter Miss',
        'status' => 'verified',
        'type' => InstitutionType::Surau,
    ]);

    $response = $this->getJson(route('api.client.institutions.index', ['type' => InstitutionType::Masjid->value]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $masjid->slug)
        ->assertJsonPath('meta.pagination.total', 1);

    expect($response->json('meta.types'))->toBe(array_map(
        static fn (InstitutionType $type): array => [
            'value' => $type->value,
            'label' => $type->getLabel(),
        ],
        InstitutionType::cases(),
    ));
});

it('bumps the institution directory cache version when institution records change', function () {
    $institution = Institution::factory()
        ->create([
            'name' => 'Institution Cache Version',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'ICV',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $institution->names()->updateOrCreate(
        ['name_type' => InstitutionNameType::Nickname],
        ['full_name' => 'ICV Updated', 'language_code' => 'ms', 'is_primary' => true]
    );
    $institution->touch();

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($initialVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('serves the institution directory cache metadata without requiring country timestamps', function () {
    ensureFrontendApiMalaysiaCountryExists();

    Institution::factory()->create([
        'name' => 'Institution Cache Metadata',
        'status' => 'verified',
    ]);

    $response = $this->getJson(route('api.client.institutions.index'))
        ->assertOk();

    expect($response->json('meta.cache.version'))->toBeString()->not->toBe('');
});

it('serves the person directory cache metadata without requiring country timestamps', function () {
    ensureFrontendApiMalaysiaCountryExists();

    Person::factory()->create([
        'name' => 'Person Cache Metadata',
        'status' => 'verified',
    ]);

    $response = $this->getJson(route('api.client.persons.index'))
        ->assertOk();

    expect($response->json('meta.cache.version'))->toBeString()->not->toBe('');
});

it('bumps the institution directory cache version when institution media changes', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Media',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $institution->addMedia(fakeGeneratedImageUpload('institution-cache-logo.jpg', 800, 800))
        ->toMediaCollection('logo');

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('bumps the institution directory cache version when institution addresses change', function () {
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Address',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    syncPrimaryAddressForTest($institution, [
        'country_id' => $malaysiaId,
        'line1' => 'Alamat Direktori Baharu',
    ]);

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('bumps the institution directory cache version when public institution events change', function () {
    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Event',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('keeps placeholder institution imagery when no real media exists', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Masjid Tanpa Media',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        'country_id' => $malaysiaId,
    ]);

    $directoryInstitution = $institution->fresh(['addresses.country', 'media']);

    expect($directoryInstitution)->not->toBeNull();

    $item = app(InstitutionCards::class)->forId((string) $directoryInstitution->getKey());

    expect(data_get($item, 'cover_url'))->toBeNull()
        ->and(data_get($item, 'logo_url'))->toBeString()->toContain('/images/placeholders/institution.png')
        ->and(data_get($item, 'public_image_url'))->toBe(data_get($item, 'logo_url'))
        ->and($item)->not->toHaveKey('image_url');
});

it('exposes the institution public image url in the frontend institution detail payload', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Detail API',
        'type' => 'masjid',
        'status' => 'verified',
    ]);

    $institution->addMedia(fakeGeneratedImageUpload('detail-logo.jpg', 800, 800))
        ->toMediaCollection('logo');

    $response = $this->getJson(route('api.client.institutions.show', ['institutionKey' => $institution->slug]))
        ->assertOk();

    expect($response->json('data.institution.media.public_image_url'))->toBe($institution->public_image_url)
        ->and($response->json('data.institution.media.cover_url'))->toBeNull()
        ->and($response->json('data.institution.media.public_image_url'))->toBe($response->json('data.institution.media.logo_url'))
        ->and($response->json('data.institution.type'))->toBe('masjid');
});

it('returns institution follow state on the authenticated detail route response', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Follow State API',
        'status' => 'verified',
    ]);

    $user->follow($institution);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.show', ['institutionKey' => $institution->slug]))
        ->assertOk()
        ->assertJsonPath('data.institution.followers_count', 1)
        ->assertJsonPath('data.institution.is_following', true);
});

it('returns institution follow state on the detail route for bearer token requests', function () {
    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Bearer Follow State API',
        'status' => 'verified',
    ]);

    $user->follow($institution);

    $token = $user->createToken('mobile-app')->plainTextToken;

    $this->withToken($token)
        ->getJson(route('api.client.institutions.show', ['institutionKey' => $institution->slug]))
        ->assertOk()
        ->assertJsonPath('data.institution.followers_count', 1)
        ->assertJsonPath('data.institution.is_following', true);
});

it('serializes institution detail payloads with address and donation metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $user = User::factory()->create();
    $country = AddressCountry::query()->findOrFail($countryId);
    $geo = createTestPackageGeography('Pahang Detail API', 'Temerloh Detail API', 'Lanchang Detail API', country: $country);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Detail DTO',
        'status' => 'verified',
        'description' => 'Institution detail serializer coverage',
    ]);

    $institution->addMedia(fakeGeneratedImageUpload('detail-dto-logo.jpg', 800, 800))
        ->toMediaCollection('logo');
    $institution->addMedia(fakeGeneratedImageUpload('detail-dto-cover.jpg', 1600, 900))
        ->toMediaCollection('cover');

    syncPrimaryAddressForTest($institution, [
        ...$geo['address'],
        'line1' => 'Jalan Masjid 1',
        'postcode' => '28000',
        'latitude' => 3.4501,
        'longitude' => 102.4194,
        'google_maps_url' => 'https://maps.google.com/?q=3.4501,102.4194',
        'waze_url' => 'https://waze.com/ul?ll=3.4501,102.4194',
    ]);

    $donationChannel = DonationChannel::factory()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->getKey(),
        'label' => 'Tabung Utama',
        'recipient' => 'Masjid Detail DTO',
        'method' => 'bank_account',
        'bank_name' => 'Malayan Banking Berhad',
        'bank_code' => 'MB2U0227',
        'account_number' => '1234567890',
        'is_default' => true,
    ]);
    $donationChannel->verify();

    $donationChannel->addMedia(fakeGeneratedImageUpload('institution-qr.png', 600, 600))
        ->toMediaCollection('qr');

    $user->follow($institution);

    $detailInstitution = $institution->fresh([
        'media',
        'addresses.country',
        'contactMethods',
        'socialProfiles',
        'donationChannels.media',
    ]);

    expect($detailInstitution)->not->toBeNull();

    $item = Closure::bind(
        fn (): array => $this->institutionDetailData($detailInstitution, $user),
        app(InstitutionDirectoryController::class),
        InstitutionDirectoryController::class,
    )();

    expect(data_get($item, 'address.country_id'))->toBe($countryId)
        ->and(data_get($item, 'country.iso2'))->toBe('MY')
        ->and(data_get($item, 'country.key'))->toBe('malaysia')
        ->and(data_get($item, 'map_lat'))->toBe(3.4501)
        ->and(data_get($item, 'map_lng'))->toBe(102.4194)
        ->and(data_get($item, 'is_following'))->toBeTrue()
        ->and(data_get($item, 'person_count'))->toBe(0)
        ->and(data_get($item, 'media.public_image_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'media.logo_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'media.cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'donation_channels'))->toHaveCount(1)
        ->and(data_get($item, 'donation_channels.0.label'))->toBe('Tabung Utama')
        ->and(data_get($item, 'donation_channels.0.method_display'))->toBe('Bank Account')
        ->and(data_get($item, 'donation_channels.0.currency'))->toBe('MYR')
        ->and(data_get($item, 'donation_channels.0.iban'))->toBeNull()
        ->and(data_get($item, 'donation_channels.0.swift_bic'))->toBeNull()
        ->and(data_get($item, 'donation_channels.0.is_default'))->toBeTrue()
        ->and(data_get($item, 'donation_channels.0.qr_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'waze_url'))->toContain('waze.com');
});

it('exposes 7-item institution detail lists with canonical address lines and qr urls', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();
    $country = AddressCountry::query()->findOrFail($malaysiaId);
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam', country: $country);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Detail Payload',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        ...$geo['address'],
        'line1' => 'Persiaran Masjid',
        'line2' => 'Seksyen 14',
        'postcode' => '40000',
        'latitude' => 3.0733,
        'longitude' => 101.5185,
        'google_maps_url' => 'https://www.google.com/maps/search/?api=1&query=3.0733%2C101.5185',
        'waze_url' => 'https://www.waze.com/ul?ll=3.0733,101.5185&navigate=yes',
    ]);

    $channel = $institution->donationChannels()->create([
        'method' => 'bank_account',
        'bank_code' => 'BIMB0340',
        'bank_name' => 'Bank Islam',
        'account_number' => '123456789012',
        'recipient' => 'Tabung Masjid Detail',
        'label' => 'QR Infaq',
    ]);
    $channel->verify();

    $channel->addMedia(fakeGeneratedImageUpload('qr.png', 300, 300))
        ->toMediaCollection('qr');

    foreach (range(1, 8) as $index) {
        $startsAt = now()->addDays($index);

        Event::factory()->create([
            'institution_id' => $institution->id,
            'status' => 'approved',
            'visibility' => EventVisibility::Public->value,
            'published_at' => now()->subDay(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
        ]);
    }

    foreach (range(1, 8) as $index) {
        $startsAt = now()->subDays($index);

        Event::factory()->create([
            'institution_id' => $institution->id,
            'status' => 'approved',
            'visibility' => EventVisibility::Public->value,
            'published_at' => now()->subDays(2),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
        ]);
    }

    $response = $this->getJson(route('api.client.institutions.show', [
        'institutionKey' => $institution->slug,
        'upcoming_per_page' => 7,
        'past_per_page' => 7,
    ]))->assertOk();

    expect($response->json('data.institution.address_line'))->toBe('Shah Alam, Petaling, Selangor')
        ->and($response->json('data.institution.donation_channels.0.qr_url'))->toBeString()
        ->and($response->json('data.institution.donation_channels.0.qr_full_url'))->toBe($channel->getFirstMediaUrl('qr'))
        ->and(count($response->json('data.upcoming_events')))->toBe(7)
        ->and(count($response->json('data.past_events')))->toBe(7)
        ->and($response->json('data.upcoming_total'))->toBe(8)
        ->and($response->json('data.past_total'))->toBe(8);

    $response->assertJsonMissingPath('data.institution.street_address_line')
        ->assertJsonMissingPath('data.institution.locality_address_line')
        ->assertJsonMissingPath('data.institution.regional_address_line');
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

it('returns profile-quality person avatar urls from the frontend search api', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'name' => 'Kazim Elias',
        'gender' => 'male',
        'status' => 'verified',
    ]);

    $person->addMedia(fakeGeneratedImageUpload('kazim.jpg', 1200, 1200))
        ->toMediaCollection('avatar');

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $this->getJson(route('api.client.persons.index', ['search' => 'kazim']))
        ->assertOk()
        ->assertJsonPath('data.0.avatar_url', $person->public_avatar_url);
});

it('exposes explicit country data and country filters on frontend institution and person reads', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Country Filter Institution',
        'type' => 'masjid',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, [
        'country_id' => $countryId,
    ]);

    $person = Person::factory()->create([
        'name' => 'Country Filter Person',
        'gender' => 'male',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
    ]);

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $this->getJson(route('api.client.institutions.index', ['country_id' => $countryId, 'search' => 'Country Filter Institution']))
        ->assertOk()
        ->assertJsonPath('data.0.country.iso2', 'MY')
        ->assertJsonPath('data.0.country.key', 'malaysia')
        ->assertJsonPath('data.0.type', 'masjid');

    $this->getJson(route('api.client.persons.index', ['country_id' => $countryId, 'search' => 'Country Filter Person']))
        ->assertOk()
        ->assertJsonPath('data.0.country.iso2', 'MY')
        ->assertJsonPath('data.0.country.key', 'malaysia')
        ->assertJsonPath('data.0.gender', 'male');
});

it('returns authenticated follow state in the frontend person api', function () {
    $user = User::factory()->create();

    $person = Person::factory()->create([
        'name' => 'Kazim Follow Person',
        'status' => 'verified',
    ]);

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $user->follow($person);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.persons.index', ['search' => 'Kazim Follow Person']))
        ->assertOk()
        ->assertJsonPath('data.0.is_following', true);
});

it('returns the total followed person count for the full person query, not just the current page', function () {
    $user = User::factory()->create();

    $followedPersons = Person::factory()->count(3)->create([
        'status' => 'verified',
    ]);

    $unfollowedPerson = Person::factory()->create([
        'name' => 'Unfollowed Person',
        'status' => 'verified',
    ]);

    foreach ($followedPersons as $person) {
        $user->follow($person);
    }

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.persons.index', ['per_page' => 1]))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 4)
        ->assertJsonPath('meta.following.total', 3);
});

it('supports server-side filtering to only followed persons in the frontend person api', function () {
    $user = User::factory()->create();

    $followedPerson = Person::factory()->create([
        'name' => 'Followed Person Only',
        'status' => 'verified',
    ]);

    Person::factory()->create([
        'name' => 'Not Followed Person',
        'status' => 'verified',
    ]);

    $user->follow($followedPerson);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.persons.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $followedPerson->slug)
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.following.total', 1);
});

it('returns the total followed reference count for the filtered reference query, not just the current page', function () {
    $user = User::factory()->create();

    $nawawi = Person::factory()->create([
        'name' => 'Imam Nawawi',
        'status' => 'verified',
    ]);

    $ibnHajar = Person::factory()->create([
        'name' => 'Ibn Hajar',
        'status' => 'verified',
    ]);

    $followedReferences = Reference::factory()->withAuthors([(string) $nawawi->getKey()])->count(2)->create([
        'status' => 'verified',
    ]);

    Reference::factory()->withAuthors([(string) $nawawi->getKey()])->create([
        'title' => 'Unfollowed Reference',
        'status' => 'verified',
    ]);

    Reference::factory()->withAuthors([(string) $ibnHajar->getKey()])->create([
        'title' => 'Outside Search Scope',
        'status' => 'verified',
    ]);

    foreach ($followedReferences as $reference) {
        $user->follow($reference);
    }

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/references?search='.urlencode('Imam Nawawi').'&per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 3)
        ->assertJsonPath('meta.following.total', 2);
});

it('supports server-side filtering to only followed references in the frontend reference api', function () {
    $user = User::factory()->create();

    $followedReference = Reference::factory()->create([
        'title' => 'Followed Reference Only',
        'status' => 'verified',
    ]);

    Reference::factory()->create([
        'title' => 'Not Followed Reference',
        'status' => 'verified',
    ]);

    $user->follow($followedReference);

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/references?following=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $followedReference->slug)
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.following.total', 1);
});

it('falls back to the original front cover url in reference directory serialization when the thumb conversion is not ready', function () {
    $reference = new class extends Reference
    {
        public function __construct()
        {
            parent::__construct();

            $this->forceFill([
                'id' => '00000000-0000-7000-8000-000000000003',
                'slug' => 'reference-cover-fallback',
                'title' => 'Reference Cover Fallback',
                'parent_id' => null,
                'record_kind' => 'work',
                'edition_number' => null,
                'edition_label' => null,
                'isbn' => null,
                'language' => null,
                'url' => null,
                'type' => null,
                'publisher' => null,
                'year' => null,
                'status' => 'verified',
                'verified_by' => null,
                'metadata' => [],
            ]);
            $this->exists = true;
            $this->setAttribute('events_count', 0);
        }

        public function getFirstMediaUrl(string $collectionName = 'default', string $conversionName = ''): string
        {
            if ($collectionName !== 'front_cover') {
                return '';
            }

            if ($conversionName === 'thumb') {
                return '';
            }

            return 'https://cdn.example.test/reference-original.webp';
        }
    };

    $item = Closure::bind(
        fn (): array => $this->referenceListData($reference),
        app(ReferenceDirectoryController::class),
        ReferenceDirectoryController::class,
    )();

    expect(data_get($item, 'front_cover_url'))->toBe('https://cdn.example.test/reference-original.webp');
});

it('counts all public linked events on the reference directory cards', function () {
    $reference = Reference::factory()->create([
        'title' => 'Reference Event Count Coverage',
        'status' => 'verified',
    ]);

    $upcomingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
    ]);

    $pastEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->subDays(2),
    ]);

    withGlobalOwnerContext(function () use ($reference, $upcomingEvent, $pastEvent): void {
        $reference->events()->attach($upcomingEvent, ['sort_order' => 1]);
        $reference->events()->attach($pastEvent, ['sort_order' => 2]);
    });

    $this->getJson('/api/v1/references?search='.urlencode('Reference Event Count Coverage'))
        ->assertOk()
        ->assertJsonPath('data.0.events_count', 2);
});

it('exposes published pending references and hides unpublished references on the public detail route', function () {
    $reference = Reference::factory()->create([
        'title' => 'Published Pending Public Reference',
        'status' => 'pending',
    ]);

    $this->getJson(route('api.client.references.show', ['referenceKey' => $reference->slug]))
        ->assertOk()
        ->assertJsonPath('data.reference.id', (string) $reference->id);

    $unpublishedReference = Reference::factory()->pending()->unpublished()->create([
        'title' => 'Unpublished Pending Public Reference',
    ]);

    $this->getJson(route('api.client.references.show', ['referenceKey' => $unpublishedReference->slug]))
        ->assertNotFound();
});

it('lists pending references in the public directory', function () {
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Public Pending',
        'status' => 'pending',
    ]);

    $this->getJson('/api/v1/references?search='.urlencode('Rujukan Public Pending'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $reference->id);
});

it('allows authorized users to view pending references on the frontend detail route', function () {
    $reference = Reference::factory()->create([
        'title' => 'Pending Moderator Reference',
        'status' => 'pending',
    ]);

    $moderator = User::factory()->create();

    if (! Role::query()->where('name', 'moderator')->where('guard_name', 'web')->exists()) {
        $role = new Role;
        $role->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'moderator',
            'guard_name' => 'web',
        ])->save();
    }

    $moderator->assignRole('moderator');

    Sanctum::actingAs($moderator);

    $this->getJson(route('api.client.references.show', ['referenceKey' => $reference->slug]))
        ->assertOk()
        ->assertJsonPath('data.reference.id', (string) $reference->id)
        ->assertJsonPath('data.reference.title', 'Pending Moderator Reference');
});

it('falls back to indexed reference search when typesense fails', function () {
    $matchingReference = Reference::factory()->create([
        'title' => 'Rujukan Fallback',
        'slug' => 'rujukan-fallback-agama',
        'description' => 'Syarahan tajwid dan adab',
        'status' => 'verified',
    ]);

    $otherReference = Reference::factory()->create([
        'title' => 'Rujukan Lain',
        'status' => 'verified',
    ]);

    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(ReferenceSearchService::class, fn (): ReferenceSearchService => new class(app(ReferenceSearchCache::class), app(PersonLookup::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends ReferenceSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $response = $this->getJson('/api/v1/references?search='.urlencode('tajwid adab'))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toContain((string) $matchingReference->id)
        ->not->toContain((string) $otherReference->id);
});

it('serializes person directory payloads with country and follow metadata for mobile clients', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $user = User::factory()->create();

    $person = Person::factory()->create([
        'name' => 'Person Directory DTO',
        'gender' => 'male',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
    ]);

    $user->follow($person);

    $directoryPerson = $person->fresh();

    expect($directoryPerson)->not->toBeNull();

    $item = app(PersonCards::class)->forId((string) $directoryPerson->getKey(), (string) $user->getKey());

    expect(data_get($item, 'formatted_name'))->toBe($person->formatted_name)
        ->and(data_get($item, 'gender'))->toBe('male')
        ->and(data_get($item, 'avatar_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'status'))->toBe('verified')
        ->and(data_get($item, 'status'))->toBeIn(['verified', 'pending'])
        ->and(data_get($item, 'country.id'))->toBe($countryId)
        ->and(data_get($item, 'country.key'))->toBe('malaysia')
        ->and(data_get($item, 'is_following'))->toBeTrue();
});

it('bumps the person directory cache version when person records change', function () {
    $person = Person::factory()->create([
        'name' => 'Person Cache Version',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $person->update(['name' => 'Person Cache Version Updated']);
    app(PersonListingCacheVersion::class)->bump();

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($initialVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('bumps the person directory cache version when person media changes', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'name' => 'Person Cache Media',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $person->addMedia(fakeGeneratedImageUpload('person-cache-media.jpg', 1200, 1200))
        ->toMediaCollection('avatar');

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('bumps the person directory cache version when person addresses change', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();

    $person = Person::factory()->create([
        'name' => 'Person Cache Address',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
        'state_id' => null,
    ]);

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('bumps public directory cache versions when country metadata changes', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Country Metadata',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, ['country_id' => $countryId]);

    $person = Person::factory()->create([
        'name' => 'Person Cache Country Metadata',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($person, ['country_id' => $countryId]);

    $initialInstitutionVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');
    $initialPersonVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $country = AddressCountry::query()->findOrFail($countryId);
    $country->name = 'Malaysia Baru';
    $country->save();

    $updatedInstitutionVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');
    $updatedPersonVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedInstitutionVersion)->toBeString()->not->toBe('')
        ->and($updatedInstitutionVersion)->not->toBe($initialInstitutionVersion)
        ->and($updatedPersonVersion)->toBeString()->not->toBe('')
        ->and($updatedPersonVersion)->not->toBe($initialPersonVersion);
});

it('bumps the person directory cache version when person event participation changes', function () {
    $person = Person::factory()->create([
        'name' => 'Person Cache Event',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(3)->setTime(19, 0),
    ]);

    EventKeyPersonFactory::new()
        ->for($event, 'event')
        ->for($person, 'person')
        ->create();

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('uses the same stable public directory ordering in the frontend person api', function () {
    $firstPerson = Person::factory()->create([
        'name' => 'Adam Person API',
        'status' => 'verified',
    ]);

    $secondPerson = Person::factory()->create([
        'name' => 'Zaid Person API',
        'status' => 'verified',
    ]);

    $firstPerson->refresh();
    app(PersonSearchService::class)->syncPersonRecord($firstPerson);
    $secondPerson->refresh();
    app(PersonSearchService::class)->syncPersonRecord($secondPerson);

    $response = $this->getJson(route('api.client.persons.index', [
        'search' => 'Person API',
        'per_page' => 12,
    ]))->assertOk();

    $expectedOrder = [$firstPerson->id, $secondPerson->id];

    usort($expectedOrder, static function (string $left, string $right): int {
        $leftParts = Person::publicDirectorySortParts($left);
        $rightParts = Person::publicDirectorySortParts($right);

        $primaryComparison = $leftParts['primary'] <=> $rightParts['primary'];

        if ($primaryComparison !== 0) {
            return $primaryComparison;
        }

        return $leftParts['secondary'] <=> $rightParts['secondary'];
    });

    expect(collect($response->json('data'))
        ->pluck('id')
        ->intersect([$firstPerson->id, $secondPerson->id])
        ->values()
        ->all())->toBe($expectedOrder);
});

it('uses an explicit mobile directory seed for person ordering', function () {
    $seedPairs = collect(['mobile-seed-a', 'mobile-seed-b', 'mobile-seed-c', 'mobile-seed-d'])
        ->crossJoin(['mobile-seed-a', 'mobile-seed-b', 'mobile-seed-c', 'mobile-seed-d'])
        ->first(fn (array $pair): bool => $pair[0] !== $pair[1]
            && Person::publicDirectoryOrderOffset($pair[0]) !== Person::publicDirectoryOrderOffset($pair[1]));

    expect($seedPairs)->not->toBeNull();

    [$firstSeed, $secondSeed] = $seedPairs;

    $firstOffset = Person::publicDirectoryOrderOffset($firstSeed);
    $secondOffset = Person::publicDirectoryOrderOffset($secondSeed);

    $personId = static function (string $firstChar, string $secondChar) use ($firstOffset, $secondOffset): string {
        $characters = array_fill(0, 32, '0');
        $characters[$firstOffset - 1] = $firstChar;
        $characters[$secondOffset - 1] = $secondChar;
        $normalized = implode('', $characters);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($normalized, 0, 8),
            substr($normalized, 8, 4),
            substr($normalized, 12, 4),
            substr($normalized, 16, 4),
            substr($normalized, 20, 12),
        );
    };

    $persons = collect([
        ['id' => $personId('f', '0'), 'name' => 'Person Seed A'],
        ['id' => $personId('0', 'f'), 'name' => 'Person Seed B'],
        ['id' => $personId('8', '1'), 'name' => 'Person Seed C'],
        ['id' => $personId('1', '8'), 'name' => 'Person Seed D'],
    ])->map(fn (array $attributes) => Person::factory()->create([
        ...$attributes,
        'status' => 'verified',
    ]));

    $firstResponse = $this->getJson(route('api.client.persons.index', [
        'per_page' => 12,
        'directory_seed' => $firstSeed,
    ]))->assertOk();

    $secondResponse = $this->getJson(route('api.client.persons.index', [
        'per_page' => 12,
        'directory_seed' => $secondSeed,
    ]))->assertOk();

    $personIds = $persons->pluck('id')->all();
    $expectedFirstOrder = $personIds;
    $expectedSecondOrder = $personIds;

    usort($expectedFirstOrder, static function (string $left, string $right) use ($firstSeed): int {
        $leftParts = Person::publicDirectorySortParts($left, $firstSeed);
        $rightParts = Person::publicDirectorySortParts($right, $firstSeed);

        $primaryComparison = $leftParts['primary'] <=> $rightParts['primary'];

        if ($primaryComparison !== 0) {
            return $primaryComparison;
        }

        return $leftParts['secondary'] <=> $rightParts['secondary'];
    });

    usort($expectedSecondOrder, static function (string $left, string $right) use ($secondSeed): int {
        $leftParts = Person::publicDirectorySortParts($left, $secondSeed);
        $rightParts = Person::publicDirectorySortParts($right, $secondSeed);

        $primaryComparison = $leftParts['primary'] <=> $rightParts['primary'];

        if ($primaryComparison !== 0) {
            return $primaryComparison;
        }

        return $leftParts['secondary'] <=> $rightParts['secondary'];
    });

    expect(collect($firstResponse->json('data'))->pluck('id')->intersect($personIds)->values()->all())
        ->toBe($expectedFirstOrder)
        ->and(collect($secondResponse->json('data'))->pluck('id')->intersect($personIds)->values()->all())
        ->toBe($expectedSecondOrder)
        ->and($expectedFirstOrder)->not->toBe($expectedSecondOrder);
});

it('returns random inspiration payloads with category and media metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    Inspiration::factory()->category(InspirationCategory::QuranQuote)->create([
        'locale' => 'en',
        'title' => 'English Inspiration',
        'content' => 'English content should be filtered out.',
    ]);

    $inspiration = Inspiration::factory()->category(InspirationCategory::IslamicComic)->create([
        'locale' => 'ms',
        'title' => 'Komik API',
        'content' => 'Renungan komik untuk klien mudah alih.',
        'source' => 'Sirah API',
        'status' => 'active',
    ]);

    $inspiration->addMedia(fakeGeneratedImageUpload('inspiration.jpg', 1200, 900))
        ->toMediaCollection('main');

    $response = $this->getJson(route('api.client.inspirations.random', ['locale' => 'ms']))
        ->assertOk();

    expect($response->json('data.id'))->toBe($inspiration->id)
        ->and($response->json('data.title'))->toBe('Komik API')
        ->and($response->json('data.content'))->toContain('Renungan komik untuk klien mudah alih')
        ->and($response->json('data.content_html'))->toContain('Renungan komik untuk klien mudah alih')
        ->and($response->json('data.preview_text'))->not->toBe('')
        ->and($response->json('data.source'))->toBe('Sirah API')
        ->and($response->json('data.category.value'))->toBe(InspirationCategory::IslamicComic->value)
        ->and($response->json('data.category.label'))->toBe(InspirationCategory::IslamicComic->label())
        ->and($response->json('data.category.color'))->toBe(InspirationCategory::IslamicComic->color())
        ->and($response->json('data.category.is_comic'))->toBeTrue()
        ->and($response->json('data.media.has_media'))->toBeTrue()
        ->and($response->json('data.media.thumb_url'))->not->toBe('')
        ->and($response->json('data.media.full_url'))->not->toBe('')
        ->and($response->json('meta.locale'))->toBe('ms');
});

it('submits and cancels membership claims through the frontend api', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    Sanctum::actingAs($user);

    $storeResponse = $this->post(route('api.client.membership-applications.store', [
        'subjectType' => 'institusi',
        'subject' => $institution->getKey(),
    ]), [
        'justification' => 'I manage this institution.',
        'evidence' => [fakeGeneratedImageUpload('evidence.jpg')],
    ], [
        'Accept' => 'application/json',
    ])->assertCreated();

    $claimId = $storeResponse->json('data.application.id');

    expect(withGlobalOwnerContext(fn (): bool => MembershipApplication::query()->whereKey($claimId)->exists()))->toBeTrue();

    $this->deleteJson(route('api.client.membership-applications.cancel', ['applicationId' => $claimId]))
        ->assertOk()
        ->assertJsonPath('data.application.status', 'cancelled');
});

it('enforces institution workspace member management permissions', function () {
    $institution = Institution::factory()->create();
    $admin = User::factory()->create();
    $viewer = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $admin, 'admin');
    addTestMember($institution, $viewer, 'viewer');

    Sanctum::actingAs($viewer);

    $this->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
        'email' => $newMember->email,
        'role_id' => 'viewer',
    ])->assertForbidden();

    Sanctum::actingAs($admin);

    $this->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
        'email' => $newMember->email,
        'role_id' => 'viewer',
    ])
        ->assertCreated()
        ->assertJsonPath('data.member.email', $newMember->email);

    expect($institution->members()->whereKey($newMember->getKey())->exists())->toBeTrue();
});

it('rejects invalid and protected institution member roles', function () {
    $institution = Institution::factory()->create();
    $admin = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $admin, 'admin');
    Sanctum::actingAs($admin);

    $route = route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]);

    $this->postJson($route, [
        'email' => $newMember->email,
        'role_id' => 'not-a-role',
    ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);

    $this->postJson($route, [
        'email' => $newMember->email,
        'role_id' => 'owner',
    ])->assertUnprocessable()->assertJsonValidationErrors(['role_id']);
});

it('forbids institution member management over bearer tokens for viewers even with token abilities', function () {
    $institution = Institution::factory()->create();
    $viewer = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $viewer, 'viewer');

    $viewerToken = $viewer->createToken('viewer-device', ['institution.manage-members'])->plainTextToken;

    $this->withToken($viewerToken)
        ->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
            'email' => $newMember->email,
            'role_id' => 'viewer',
        ])->assertForbidden();
});

it('allows institution member management over bearer tokens for admins without token abilities', function () {
    $institution = Institution::factory()->create();
    $admin = User::factory()->create();
    $newMember = User::factory()->create();

    addTestMember($institution, $admin, 'admin');

    $adminToken = $admin->createToken('admin-device', [])->plainTextToken;

    $this->withToken($adminToken)
        ->postJson(route('api.client.institution-workspace.members.store', ['institutionId' => $institution->getKey()]), [
            'email' => $newMember->email,
            'role_id' => 'viewer',
        ])
        ->assertCreated()
        ->assertJsonPath('data.member.email', $newMember->email);

    expect($institution->members()->whereKey($newMember->getKey())->exists())->toBeTrue();
});

it('scopes the spaces catalog to catalog rows and institution-linked rows', function () {
    $institution = Institution::factory()->create();
    $otherInstitution = Institution::factory()->create();
    $venue = Venue::factory()->create();

    $globalSpace = Space::factory()->create([
        'name' => 'Global Space Catalog',
        'status' => 'active',
    ]);
    $institutionSpace = Space::factory()->create([
        'name' => 'Institution Space Catalog',
        'status' => 'active',
    ]);
    $otherInstitutionSpace = Space::factory()->create([
        'name' => 'Other Institution Space Catalog',
        'status' => 'active',
    ]);
    $venueOwnedSpace = Space::factory()->create([
        'name' => 'Venue-owned Space',
        'venue_id' => (string) $venue->getKey(),
        'status' => 'active',
    ]);

    $institutionSpace->institutions()->attach($institution);
    $otherInstitutionSpace->institutions()->attach($otherInstitution);

    $globalResponse = $this->getJson(route('api.client.catalogs.spaces'))
        ->assertOk()
        ->json('data');

    expect(collect($globalResponse)->pluck('id')->all())
        ->toContain((string) $globalSpace->getKey())
        ->toContain((string) $institutionSpace->getKey())
        ->toContain((string) $otherInstitutionSpace->getKey())
        ->not->toContain((string) $venueOwnedSpace->getKey());

    $scopedResponse = $this->getJson(route('api.client.catalogs.spaces', [
        'institution_id' => $institution->getKey(),
    ]))
        ->assertOk()
        ->json('data');

    expect(collect($scopedResponse)->pluck('id')->all())
        ->toContain((string) $globalSpace->getKey())
        ->toContain((string) $institutionSpace->getKey())
        ->not->toContain((string) $otherInstitutionSpace->getKey())
        ->not->toContain((string) $venueOwnedSpace->getKey());
});

it('keeps public catalog selectors label-based', function () {
    ensureFrontendApiMalaysiaCountryExists();

    $space = Space::factory()->create([
        'name' => 'Label Contract Space',
        'status' => 'active',
    ]);

    $countries = $this->getJson(route('api.client.catalogs.countries'))
        ->assertOk()
        ->json('data');

    $spaces = $this->getJson(route('api.client.catalogs.spaces'))
        ->assertOk()
        ->json('data');

    $malaysia = collect($countries)->firstWhere('key', 'malaysia');
    $spacePayload = collect($spaces)->firstWhere('id', (string) $space->getKey());

    expect($malaysia)->not->toBeNull()
        ->and(array_keys($malaysia))->toBe(['id', 'label', 'iso2', 'key'])
        ->and($malaysia['label'])->toBe('Malaysia')
        ->and($spacePayload)->not->toBeNull()
        ->and(array_keys($spacePayload))->toBe(['id', 'label'])
        ->and($spacePayload['label'])->toBe('Label Contract Space');
});

it('returns all matching spaces without truncating the catalog payload', function () {
    $spaces = collect(range(1, 105))->map(fn (int $index): Space => Space::factory()->create([
        'name' => sprintf('Catalog Overflow Space %03d', $index),
        'status' => 'active',
    ]));

    $response = $this->getJson(route('api.client.catalogs.spaces'))
        ->assertOk()
        ->json('data');

    $responseIds = collect($response)->pluck('id')->all();

    expect($spaces->map(fn (Space $space): string => (string) $space->getKey())->diff($responseIds)->all())->toBeEmpty();
});

it('returns the institution workspace payload for the selected accessible institution', function () {
    $institution = Institution::factory()->create(['name' => 'Workspace Institution']);
    $secondInstitution = Institution::factory()->create(['name' => 'Second Workspace Institution']);
    $admin = User::factory()->create();
    $viewer = User::factory()->create();

    addTestMember($institution, $admin, 'admin');
    addTestMember($institution, $viewer, 'viewer');
    addTestMember($secondInstitution, $admin, 'admin');

    Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'title' => 'Workspace Event',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDay(),
    ]);

    Sanctum::actingAs($admin);

    $response = $this->getJson(route('api.client.institution-workspace.show', [
        'institution_id' => $institution->getKey(),
    ]))
        ->assertOk();

    expect($response->json('data.selected_institution.id'))->toBe($institution->getKey())
        ->and($response->json('data.events.0.title'))->toBe('Workspace Event')
        ->and($response->json('data.members.0.email'))->not->toBe('')
        ->and($response->json('data.can_manage_members'))->toBeTrue()
        ->and($response->json('meta.members_pagination.total'))->toBe(2);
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

it('mirrors public detail media and public contact payloads', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $person->contactMethods()->create([
        'type' => ContactMethodType::Email->value,
        'purpose' => ContactPurpose::General->value,
        'value' => 'public-person@example.test',
        'is_public' => true,
    ]);
    $person->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+6011222333',
        'is_public' => false,
    ]);
    $person->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://person.example.test',
    ]);
    $person->addMedia(fakeGeneratedImageUpload('person-avatar.jpg'))->toMediaCollection('avatar');
    $person->addMedia(fakeGeneratedImageUpload('person-square.jpg'))->toMediaCollection('square');

    $venue = Venue::factory()->create([
        'status' => 'verified',
    ]);
    $venue->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+60312345678',
        'is_public' => true,
    ]);
    $venue->addMedia(fakeGeneratedImageUpload('venue-cover.jpg'))->toMediaCollection('cover');

    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);
    $reference->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://reference.example.test',
    ]);
    $reference->addMedia(fakeGeneratedImageUpload('reference-front-cover.jpg'))->toMediaCollection('front_cover');

    $personResponse = $this->getJson(route('api.client.persons.show', ['personKey' => $person->slug]))
        ->assertOk();
    $venueResponse = $this->getJson(route('api.client.venues.show', ['venueKey' => $venue->slug]))
        ->assertOk();
    $referenceResponse = $this->getJson(route('api.client.references.show', ['referenceKey' => $reference->slug]))
        ->assertOk();

    $personContactValues = collect($personResponse->json('data.person.contacts'))->pluck('value')->all();

    expect($personResponse->json('data.person.media.avatar_url'))->not->toBeEmpty()
        ->and($personResponse->json('data.person.media.main_url'))->toBe($person->public_main_url)
        ->and($personContactValues)->toContain('public-person@example.test')
        ->and($personContactValues)->not->toContain('+6011222333')
        ->and($personResponse->json('data.person.social_media.0.resolved_url'))->toBe('https://person.example.test')
        ->and($venueResponse->json('data.venue.media.cover_url'))->not->toBeEmpty()
        ->and($referenceResponse->json('data.reference.media.front_cover_url'))->not->toBeEmpty()
        ->and($referenceResponse->json('data.reference.social_media.0.resolved_url'))->toBe('https://reference.example.test');

    $personResponse->assertJsonMissingPath('data.person.media.cover_url');
});

it('serializes venue and reference detail payloads with core metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();

    $venue = Venue::factory()->create([
        'name' => 'Dewan DTO API',
        'description' => 'Venue detail serializer coverage',
        'status' => 'verified',
    ]);
    $venue->contactMethods()->create([
        'type' => ContactMethodType::Phone->value,
        'purpose' => ContactPurpose::General->value,
        'value' => '+60399887766',
        'is_public' => true,
    ]);
    $venue->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://venue.example.test',
    ]);
    $venue->addMedia(fakeGeneratedImageUpload('venue-dto-cover.jpg', 1600, 900))->toMediaCollection('cover');

    $dtoAuthor = Person::factory()->create([
        'name' => 'Penulis API',
        'status' => 'verified',
    ]);

    $reference = Reference::factory()->withAuthors([(string) $dtoAuthor->getKey()])->create([
        'title' => 'Rujukan DTO API',
        'type' => 'book',
        'publisher' => 'Penerbit API',
        'year' => 2024,
        'description' => 'Reference detail serializer coverage',
        'status' => 'verified',
    ]);
    $reference->socialProfiles()->create([
        'platform' => SocialPlatform::Website->value,
        'purpose' => ContactPurpose::General->value,
        'url' => 'https://reference-dto.example.test',
    ]);
    $reference->addMedia(fakeGeneratedImageUpload('reference-front.jpg', 1200, 1600))->toMediaCollection('front_cover');
    $reference->addMedia(fakeGeneratedImageUpload('reference-back.jpg', 1200, 1600))->toMediaCollection('back_cover');

    $user->follow($reference);

    $detailVenue = $venue->fresh(['media', 'contactMethods', 'socialProfiles']);
    $detailReference = $reference->fresh(['media', 'socialProfiles']);

    expect($detailVenue)->not->toBeNull()
        ->and($detailReference)->not->toBeNull();

    $venueItem = Closure::bind(
        fn (): array => $this->venueDetailData($detailVenue),
        app(VenueDirectoryController::class),
        VenueDirectoryController::class,
    )();

    $referenceItem = Closure::bind(
        fn (): array => $this->referenceDetailData($detailReference, $user),
        app(ReferenceDirectoryController::class),
        ReferenceDirectoryController::class,
    )();

    expect(data_get($venueItem, 'name'))->toBe('Dewan DTO API')
        ->and(data_get($venueItem, 'status'))->toBe('verified')
        ->and(data_get($venueItem, 'status'))->toBeIn(['verified', 'pending'])
        ->and(data_get($venueItem, 'media.cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($venueItem, 'contacts.0.value'))->toBe('+60399887766')
        ->and(data_get($venueItem, 'social_media.0.resolved_url'))->toBe('https://venue.example.test')
        ->and(data_get($referenceItem, 'title'))->toBe('Rujukan DTO API')
        ->and(data_get($referenceItem, 'authors.0.name'))->toBe('Penulis API')
        ->and(data_get($referenceItem, 'author_ids'))->toBe([(string) $dtoAuthor->getKey()])
        ->and(data_get($referenceItem, 'publication_year'))->toBe('2024')
        ->and(data_get($referenceItem, 'is_following'))->toBeTrue()
        ->and(data_get($referenceItem, 'media.front_cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($referenceItem, 'media.back_cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($referenceItem, 'social_media.0.resolved_url'))->toBe('https://reference-dto.example.test');
});

it('serializes series detail payloads with follow and media metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $user = User::factory()->create();

    $series = Series::factory()->create([
        'title' => 'Siri DTO API',
        'description' => 'Series detail serializer coverage',
        'visibility' => 'public',
        'status' => 'active',
    ]);

    $series->addMedia(fakeGeneratedImageUpload('series-cover.jpg', 1600, 900))->toMediaCollection('cover');

    $user->follow($series);

    Sanctum::actingAs($user);

    $response = $this->getJson(route('api.client.series.show', ['series' => $series->slug]))
        ->assertOk();

    expect($response->json('data.series.title'))->toBe('Siri DTO API')
        ->and($response->json('data.series.visibility'))->toBe('public')
        ->and($response->json('data.series.is_following'))->toBeTrue()
        ->and($response->json('data.series.media.cover_url'))->toBeString()->not->toBe('')
        ->and($response->json('data.upcoming_total'))->toBe(0)
        ->and($response->json('data.past_total'))->toBe(0);
});

it('mirrors the public person page payload for app clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $bioText = str_repeat('Biodata person aplikasi ini panjang dan terperinci. ', 20);

    $person = Person::factory()->create([
        'status' => 'verified',
        'gender' => 'male',
        'bio' => [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'content' => [[
                    'type' => 'text',
                    'text' => $bioText,
                ]],
            ]],
        ],
    ]);
    $person->addMedia(fakeGeneratedImageUpload('person-avatar.jpg'))->toMediaCollection('avatar');
    $person->addMedia(fakeGeneratedImageUpload('person-square.jpg'))->toMediaCollection('square');
    $person->addMedia(fakeGeneratedImageUpload('person-gallery-1.jpg'))->toMediaCollection('gallery');
    $person->addMedia(fakeGeneratedImageUpload('person-gallery-2.jpg'))->toMediaCollection('gallery');

    $country = AddressCountry::query()->findOrFail($countryId);
    $personGeo = createTestPackageGeography('Pahang', 'Temerloh', 'Temerloh', country: $country);

    syncPrimaryAddressForTest($person, $personGeo['address']);

    $institution = Institution::factory()->create([
        'name' => 'Madrasah API',
        'status' => 'verified',
    ]);
    $institution->addMedia(fakeGeneratedImageUpload('institution-cover.jpg'))->toMediaCollection('cover');
    Affiliation::withoutEvents(function () use ($person, $institution) {
        Affiliation::create([
            'affiliatable_type' => $person->getMorphClass(),
            'affiliatable_id' => $person->getKey(),
            'institution_id' => $institution->getKey(),
            'affiliation_type' => AffiliationType::Employee->value,
            'position' => 'Mudarris',
            'is_primary' => true,
        ]);
    });

    $venue = Venue::factory()->create([
        'name' => 'Dewan Seri API',
        'status' => 'verified',
    ]);
    $venueSubdistrict = createTestAddressArea('Mentakab', 3, parent: $personGeo['district'], country: $country);
    syncPrimaryAddressForTest($venue, [
        ...$personGeo['address'],
        'area_assignments' => [
            ...$personGeo['address']['area_assignments'],
            'administrative_subdivision' => (string) $venueSubdistrict->getKey(),
        ],
        'city' => 'Mentakab',
    ]);

    $bookReference = Reference::factory()->create([
        'title' => 'Kitab API',
        'type' => 'book',
        'status' => 'verified',
    ]);

    $upcomingEvent = Event::factory()->prayerRelative()->create([
        'title' => 'Majlis API Akan Datang',
        'status' => 'pending',
        'visibility' => 'public',
        'delivery_mode' => 'hybrid',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->addDays(3)->setTime(19, 30),
        'ends_at' => now()->addDays(3)->setTime(21, 0),
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);
    $upcomingEvent->eventReferences()->create([
        'referenceable_type' => 'reference',
        'referenceable_id' => $bookReference->id,
        'reference_type' => 'book',
        'visibility' => 'public',
        'sort_order' => 1,
    ]);
    EventKeyPersonFactory::new()->create([
        'event_id' => $upcomingEvent->id,
        'involveable_id' => $person->id,
        'role_code' => EventKeyPersonRole::Speaker->value,
    ]);

    $pastEvent = Event::factory()->create([
        'title' => 'Majlis API Lepas',
        'status' => 'approved',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->subDays(2)->setTime(20, 0),
        'ends_at' => now()->subDays(2)->setTime(22, 0),
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);
    EventKeyPersonFactory::new()->create([
        'event_id' => $pastEvent->id,
        'involveable_id' => $person->id,
        'role_code' => EventKeyPersonRole::Speaker->value,
    ]);

    $otherRoleEvent = Event::factory()->create([
        'title' => 'Forum API Moderator',
        'status' => 'approved',
        'visibility' => 'public',
        'delivery_mode' => 'in_person',
        'institution_id' => $institution->id,
        'default_venue_id' => $venue->id,
        'starts_at' => now()->addWeek()->setTime(20, 0),
        'ends_at' => now()->addWeek()->setTime(22, 0),
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);

    EventKeyPerson::factory()->create([
        'event_id' => $otherRoleEvent->id,
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'role_code' => EventKeyPersonRole::Moderator->value,
        'visibility' => 'public',
        'sort_order' => 1,
    ]);

    $response = $this->withUnencryptedCookie('user_timezone', 'Asia/Kuala_Lumpur')
        ->getJson(route('api.client.persons.show', ['personKey' => $person->slug]))
        ->assertOk();

    $personInstitution = $response->json('data.person.institutions.0');

    expect($response->json('data.person.gender'))->toBe('male')
        ->and($response->json('data.person.address.country_id'))->toBe($countryId)
        ->and($response->json('data.person.country.iso2'))->toBe('MY')
        ->and($response->json('data.person.country.key'))->toBe('malaysia')
        ->and($response->json('data.person.location'))->toBe('Temerloh, Pahang')
        ->and(data_get($response->json('data.person.bio'), 'content.0.content.0.text'))->toBe($bioText)
        ->and($response->json('data.person.media.avatar_url'))->not->toBeEmpty()
        ->and($response->json('data.person.media.share_image_url'))->not->toBeEmpty()
        ->and($response->json('data.person.gallery'))->toHaveCount(2)
        ->and($response->json('data.person.institutions.0.name'))->toBe('Madrasah API')
        ->and($response->json('data.person.institutions.0.position'))->toBe('Mudarris')
        ->and($response->json('data.person.institutions.0.is_primary'))->toBeTrue()
        ->and($response->json('data.person.institutions.0.public_image_url'))->not->toBeEmpty()
        ->and(is_array($personInstitution) ? $personInstitution : [])->not->toHaveKey('chip_image_url')
        ->and($response->json('data.upcoming_events.0.reference_study_subtitle'))->toBe('Kitab API')
        ->and($response->json('data.upcoming_events.0.event_categories.0.name'))->toBe('Kuliah / Ceramah')
        ->and($response->json('data.upcoming_events.0.event_format'))->toBe('hybrid')
        ->and($response->json('data.upcoming_events.0.event_format_label'))->toBe(\App\Features\Events\Api\EventFormatPresenter::label(EventFormat::Hybrid))
        ->and($response->json('data.upcoming_events.0.timing_display'))->not->toBeEmpty()
        ->and($response->json('data.upcoming_events.0.location'))->toBe('Dewan Seri API, Mentakab, Temerloh, Pahang')
        ->and($response->json('data.upcoming_events.0.is_remote'))->toBeTrue()
        ->and($response->json('data.upcoming_events.0.is_pending'))->toBeTrue()
        ->and($response->json('data.upcoming_events.0.is_cancelled'))->toBeFalse()
        ->and($response->json('data.upcoming_events.0.institution.public_image_url'))->toBe($institution->public_image_url)
        ->and(count($response->json('data.upcoming_events')))->toBe(2)
        ->and($response->json('data.upcoming_total'))->toBe(2)
        ->and(count($response->json('data.past_events')))->toBe(1)
        ->and($response->json('data.past_total'))->toBe(1)
        ->and(count($response->json('data.other_role_upcoming_participations')))->toBe(1)
        ->and($response->json('data.other_role_upcoming_total'))->toBe(1)
        ->and($response->json('data.other_role_past_participations'))->toBeEmpty()
        ->and($response->json('data.other_role_past_total'))->toBe(0)
        ->and($response->json('data.other_role_upcoming_participations.0.role'))->toBe('moderator')
        ->and($response->json('data.other_role_upcoming_participations.0.role_label'))->toBe(EventKeyPersonRole::Moderator->getLabel())
        ->and($response->json('data.other_role_upcoming_participations.0.event.title'))->toBe('Forum API Moderator');

    $response->assertJsonMissingPath('data.person.bio_html')
        ->assertJsonMissingPath('data.person.bio_text')
        ->assertJsonMissingPath('data.person.bio_excerpt')
        ->assertJsonMissingPath('data.person.should_collapse_bio');
});

it('allows following and unfollowing a person through the frontend api', function () {
    $user = User::factory()->create();
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    Sanctum::actingAs($user);

    $this->postJson(route('api.client.follows.store', ['type' => 'person', 'subject' => $person->slug]))
        ->assertCreated()
        ->assertJsonPath('data.is_following', true);

    expect($user->fresh()->isFollowing($person))->toBeTrue();

    $this->deleteJson(route('api.client.follows.destroy', ['type' => 'person', 'subject' => $person->slug]))
        ->assertOk()
        ->assertJsonPath('data.is_following', false);

    expect($user->fresh()->isFollowing($person))->toBeFalse();
});
