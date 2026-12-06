<?php

use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\References\Models\Reference;
use App\Models\User;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3).'/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
});

it('exposes corrected frontend contract metadata', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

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
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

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
