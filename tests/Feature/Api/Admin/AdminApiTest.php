<?php

use AIArmada\Authz\Features\Authorization\Models\Role;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\EventChangeSeverity;
use App\Features\Events\Api\RegistrationScope;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3).'/Support/AdminApiFixtures.php';

beforeEach(function (): void {
    foreach (['parking', 'oku', 'women_section', 'ablution_area'] as $code) {
        FacilityType::factory()->create(['code' => $code, 'name' => Str::headline($code), 'is_active' => true]);
    }
});

it('rejects users without admin panel access from the admin api manifest', function () {
    $user = User::factory()->create();

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/admin/manifest')
        ->assertForbidden();
});

it('lists accessible admin resources for privileged users', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $response = $this->getJson('/api/v1/admin/manifest')
        ->assertOk();

    $documentationLibrary = collect($response->json('data.docs.library') ?? []);

    expect($response->json('data.version'))->toBe('2026-04-21')
        ->and($response->json('data.docs.ui'))->toBe('https://api.ilmu360.test/docs')
        ->and($response->json('data.docs.openapi'))->toBe('https://api.ilmu360.test/docs.json')
        ->and($response->json('data.docs.catalog_endpoint'))->toContain('/api/v1/documentation')
        ->and($response->json('data.docs.document_endpoint_template'))->toContain('/api/v1/documentation/documentId')
        ->and($documentationLibrary->pluck('id')->all())->toContain('docs-admin-mcp-guide', 'docs-general-mcp-guide', 'docs-technical-documentation')
        ->and($response->json('data.surface_sync.strategy'))->toBe('curated_parity')
        ->and($response->json('data.surface_sync.default_panel_only_operations'))->toContain('delete', 'restore', 'replicate', 'reorder')
        ->and($response->json('data.surface_sync.workflow_first_capabilities'))->toContain('event moderation', 'contribution review')
        ->and($response->json('data.workflow_actions.moderate_event.mcp_schema_tool'))->toBe('admin-get-event-moderation-schema')
        ->and($response->json('data.workflow_actions.moderate_event.mcp_tool'))->toBe('admin-moderate-event')
        ->and($response->json('data.workflow_actions.triage_report.mcp_schema_tool'))->toBe('admin-get-report-triage-schema')
        ->and($response->json('data.workflow_actions.triage_report.mcp_tool'))->toBe('admin-triage-report')
        ->and($response->json('data.workflow_actions.review_contribution_request.mcp_schema_tool'))->toBe('admin-get-contribution-request-review-schema')
        ->and($response->json('data.workflow_actions.review_contribution_request.mcp_tool'))->toBe('admin-review-contribution-request')
        ->and($response->json('data.workflow_actions.review_membership_application.mcp_schema_tool'))->toBe('admin-get-membership-application-review-schema')
        ->and($response->json('data.workflow_actions.review_membership_application.mcp_tool'))->toBe('admin-review-membership-application')
        ->and($response->json('data.write_workflow.discover_resources'))->toContain('/api/v1/admin/manifest')
        ->and($response->json('data.rules'))->toContain('Use the admin record route_key returned by admin collection or detail payloads for record-specific paths.');

    $resourceKeys = collect($response->json('data.resources'))->pluck('key')->all();

    expect($resourceKeys)->toContain('people', 'events', 'inspirations', 'institutions', 'references', 'reports', 'series', 'spaces', 'venues', 'donation-channels', 'address-countries', 'address-areas');
});

it('allows viewer-role users who can access the admin panel to reach the admin api manifest', function () {
    $viewer = adminApiUser('viewer');

    Sanctum::actingAs($viewer);

    $this->getJson('/api/v1/admin/manifest')
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'resources' => [
                    ['key'],
                ],
            ],
        ]);
});

it('does not elevate admin manifest access from bearer token abilities alone', function () {
    $nonAdmin = User::factory()->create();
    $nonAdminToken = $nonAdmin->createToken('non-admin-device', ['admin.manifest'])->plainTextToken;

    $this->withToken($nonAdminToken)
        ->getJson('/api/v1/admin/manifest')
        ->assertForbidden();
});

it('uses the authenticated token user roles for admin manifest access without token abilities', function () {
    $viewer = adminApiUser('viewer');
    $viewerToken = $viewer->createToken('viewer-device', [])->plainTextToken;

    $this->withToken($viewerToken)
        ->getJson('/api/v1/admin/manifest')
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'resources' => [
                    ['key'],
                ],
            ],
        ]);
});

it('reflects global admin role grants and removals on an existing bearer token', function () {
    setPermissionsTeamId(null);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    if (! Role::query()->where('name', 'viewer')->where('guard_name', 'web')->exists()) {
        $roleRecord = new Role;
        $roleRecord->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'viewer',
            'guard_name' => 'web',
        ])->save();
    }

    $user = User::factory()->create();
    $token = $user->createToken('role-drift-check', [])->plainTextToken;

    $this->withToken($token)
        ->getJson('/api/v1/admin/manifest')
        ->assertForbidden();

    $user->assignRole('viewer');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->withToken($token)
        ->getJson('/api/v1/admin/manifest')
        ->assertOk();

    $user->syncRoles([]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->withToken($token)
        ->getJson('/api/v1/admin/manifest')
        ->assertForbidden();
});

it('returns admin person resource metadata and records', function () {
    $admin = adminApiUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Admin API Person',
    ]);
    $personRouteKey = (string) $person->getRouteKey();

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/people/meta')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'people')
        ->assertJsonPath('data.resource.pages.index', true)
        ->assertJsonPath('data.resource.abilities.view_any', true)
        ->assertJsonPath('data.resource.write_support.schema', true)
        ->assertJsonPath('data.resource.api_routes.collection', '/api/v1/admin/people')
        ->assertJsonPath('data.resource.api_routes.schema', '/api/v1/admin/people/schema')
        ->assertJsonPath('data.resource.filters.0.key', 'status')
        ->assertJsonPath('data.resource.filters.0.options.verified', 'Verified')
        ->assertJsonPath('data.resource.filters.1.key', 'has_events')
        ->assertJsonPath('data.resource.mcp_tools.get_record_actions.tool', 'admin-get-record-actions')
        ->assertJsonPath('data.resource.mcp_tools.create.arguments.validate_only', false)
        ->assertJsonPath('data.resource.mcp_tools.update.arguments.validate_only', false);

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $this->getJson('/api/v1/admin/people?search=Admin%20API%20Person')
        ->assertOk()
        ->assertJsonPath('data.0.id', $person->getKey())
        ->assertJsonPath('data.0.title', 'Admin API Person')
        ->assertJsonPath('data.0.abilities.view', true);

    $this->getJson('/api/v1/admin/people/'.$personRouteKey)
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'people')
        ->assertJsonPath('data.record.route_key', $personRouteKey)
        ->assertJsonPath('data.record.attributes.name', 'Admin API Person')
        ->assertJsonPath('data.record.abilities.view', true);
});

it('redacts tracked property write keys in admin api payloads', function () {
    $admin = adminApiUser('super_admin');
    $trackedProperty = TrackedProperty::query()
        ->withoutOwnerScope()
        ->whereNull('owner_type')
        ->whereNull('owner_id')
        ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
        ->first();

    expect($trackedProperty)->not->toBeNull();

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/tracked-properties?search='.urlencode((string) $trackedProperty?->name))
        ->assertOk()
        ->assertJsonPath('meta.resource.key', 'tracked-properties')
        ->assertJsonPath('data.0.id', (string) $trackedProperty?->getKey())
        ->assertJsonPath('data.0.attributes.write_key', 'present');

    $this->getJson('/api/v1/admin/tracked-properties/'.$trackedProperty?->getRouteKey())
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'tracked-properties')
        ->assertJsonPath('data.record.route_key', (string) $trackedProperty?->getRouteKey())
        ->assertJsonPath('data.record.attributes.write_key', 'present');
});

it('filters admin person records by explicit query parameters', function () {
    $admin = adminApiUser('super_admin');

    $personWithEvents = Person::factory()->create([
        'name' => 'Alpha Verified Person',
        'status' => 'verified',
    ]);

    $personWithoutEvents = Person::factory()->create([
        'name' => 'Beta Inactive Person',
        'status' => 'inactive',
    ]);

    $pendingPerson = Person::factory()->create([
        'name' => 'Gamma Pending Person',
        'status' => 'pending',
    ]);

    Event::factory()->create([
        'title' => 'Person Filter Event',
    ])->persons()->attach($personWithEvents->getKey());

    Sanctum::actingAs($admin);

    $verifiedResponse = $this->getJson('/api/v1/admin/people?filter[status]=verified')
        ->assertOk();

    $verifiedIds = collect($verifiedResponse->json('data'))->pluck('id')->all();

    expect($personWithEvents->getKey())->toBeIn($verifiedIds)
        ->and($personWithoutEvents->getKey())->not->toBeIn($verifiedIds)
        ->and($pendingPerson->getKey())->not->toBeIn($verifiedIds);

    $inactiveResponse = $this->getJson('/api/v1/admin/people?filter[status]=inactive')
        ->assertOk();

    $inactiveIds = collect($inactiveResponse->json('data'))->pluck('id')->all();

    expect($personWithoutEvents->getKey())->toBeIn($inactiveIds);

    $hasEventsResponse = $this->getJson('/api/v1/admin/people?filter[has_events]=true')
        ->assertOk();

    $hasEventsIds = collect($hasEventsResponse->json('data'))->pluck('id')->all();

    expect($personWithEvents->getKey())->toBeIn($hasEventsIds)
        ->and($personWithoutEvents->getKey())->not->toBeIn($hasEventsIds);
});

it('uses the richer person institution and reference search behavior on the admin api', function () {
    $admin = adminApiUser('super_admin');

    $matchingPerson = Person::factory()->create([
        'name' => 'Admin API Decorated Person',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'Admin API Other Person',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($matchingPerson);
    app(PersonSearchService::class)->syncPersonRecord($otherPerson);

    $matchingInstitution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
            'status' => 'verified',
        ]);

    $matchingInstitution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);
    Institution::factory()->create([
        'name' => 'Pusat Pengajian An-Nur',
        'status' => 'verified',
    ]);

    $matchingReference = Reference::factory()->create([
        'title' => 'Rujukan Tajwid',
        'description' => 'Syarahan tajwid dan adab',
        'status' => 'verified',
    ]);
    Reference::factory()->create([
        'title' => 'Rujukan Lain',
        'status' => 'verified',
    ]);

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/people?search='.urlencode('Decorated Person'))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', (string) $matchingPerson->getKey());

    $this->getJson('/api/v1/admin/institutions?search='.urlencode('Masjid Biru'))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', (string) $matchingInstitution->getKey());

    $this->getJson('/api/v1/admin/references?search='.urlencode('tajwid adab'))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('data.0.id', (string) $matchingReference->getKey());
});

it('filters admin event records by explicit query parameters', function () {
    $admin = adminApiUser('super_admin');

    $draftOnlineEvent = Event::factory()->create([
        'title' => 'Admin API Draft Online Event',
        'status' => 'draft',
        'delivery_mode' => EventFormat::Online,
        'visibility' => EventVisibility::Public,
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);

    $approvedPhysicalEvent = Event::factory()->create([
        'title' => 'Admin API Approved Physical Event',
        'status' => 'approved',
        'delivery_mode' => EventFormat::InPerson,
        'visibility' => EventVisibility::Private,
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);

    $cancelledHybridEvent = Event::factory()->create([
        'title' => 'Admin API Cancelled Hybrid Event',
        'status' => 'cancelled',
        'delivery_mode' => EventFormat::Hybrid,
        'visibility' => EventVisibility::Unlisted,
        'event_category_ids' => [eventCategoryId('komuniti_kebajikan')],
    ]);

    Sanctum::actingAs($admin);

    $metaResponse = $this->getJson('/api/v1/admin/events/meta')
        ->assertOk();

    expect(collect($metaResponse->json('data.resource.filters'))->pluck('key')->all())
        ->toContain('status', 'visibility', 'event_format', 'event_category_ids', 'timing_mode', 'prayer_reference');

    $draftResponse = $this->getJson('/api/v1/admin/events?filter[status]=draft')
        ->assertOk();

    expect($draftResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($draftResponse->json('data'))->pluck('route_key')->all())->toContain($draftOnlineEvent->getRouteKey())
        ->and(collect($draftResponse->json('data'))->pluck('route_key')->all())->not->toContain($approvedPhysicalEvent->getRouteKey())
        ->and(collect($draftResponse->json('data'))->pluck('route_key')->all())->not->toContain($cancelledHybridEvent->getRouteKey());

    $onlineResponse = $this->getJson('/api/v1/admin/events?filter[event_format]=online')
        ->assertOk();

    expect($onlineResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($onlineResponse->json('data'))->pluck('route_key')->all())->toContain($draftOnlineEvent->getRouteKey())
        ->and(collect($onlineResponse->json('data'))->pluck('route_key')->all())->not->toContain($approvedPhysicalEvent->getRouteKey())
        ->and(collect($onlineResponse->json('data'))->pluck('route_key')->all())->not->toContain($cancelledHybridEvent->getRouteKey());

    $privateResponse = $this->getJson('/api/v1/admin/events?filter[visibility]=private')
        ->assertOk();

    expect($privateResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($privateResponse->json('data'))->pluck('route_key')->all())->toContain($approvedPhysicalEvent->getRouteKey())
        ->and(collect($privateResponse->json('data'))->pluck('route_key')->all())->not->toContain($draftOnlineEvent->getRouteKey())
        ->and(collect($privateResponse->json('data'))->pluck('route_key')->all())->not->toContain($cancelledHybridEvent->getRouteKey());

    $approvedResponse = $this->getJson('/api/v1/admin/events?filter[status]=approved')
        ->assertOk();

    expect($approvedResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($approvedResponse->json('data'))->pluck('route_key')->all())->toContain($approvedPhysicalEvent->getRouteKey())
        ->and(collect($approvedResponse->json('data'))->pluck('route_key')->all())->not->toContain($draftOnlineEvent->getRouteKey())
        ->and(collect($approvedResponse->json('data'))->pluck('route_key')->all())->not->toContain($cancelledHybridEvent->getRouteKey());

    $eventTypeResponse = $this->getJson('/api/v1/admin/events?filter[event_category_ids]='.eventCategoryId('kuliah_ceramah'))
        ->assertOk();

    expect($eventTypeResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($eventTypeResponse->json('data'))->pluck('route_key')->all())->toContain($draftOnlineEvent->getRouteKey())
        ->and(collect($eventTypeResponse->json('data'))->pluck('route_key')->all())->not->toContain($approvedPhysicalEvent->getRouteKey())
        ->and(collect($eventTypeResponse->json('data'))->pluck('route_key')->all())->not->toContain($cancelledHybridEvent->getRouteKey());
});

it('allows admin api event create payload to control initial workflow status', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/events/schema?operation=create')
        ->assertOk()
        ->json('data.schema');

    $statusField = collect($schema['fields'] ?? [])->firstWhere('name', 'status');

    expect($statusField)->toBeArray()
        ->and(data_get($statusField, 'default'))->toBe('draft')
        ->and(data_get($statusField, 'allowed_values'))->toBe(['draft', 'pending', 'approved']);

    $basePayload = [
        'description' => '<p>Admin API event status payload test</p>',
        'event_date' => '2026-05-09',
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'timezone' => 'Asia/Kuala_Lumpur',
        'event_format' => EventFormat::InPerson->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'children_allowed' => true,
        'is_muslim_only' => false,
        'event_category_ids' => [eventCategoryId('aktiviti_keagamaan')],
        'primary_organizer_id' => (string) $institution->getKey(),
        'institution_id' => (string) $institution->getKey(),
        'registration_required' => false,
        'registration_mode' => RegistrationScope::Event->value,
        'status' => 'draft',
    ];

    $draftResponse = $this->postJson('/api/v1/admin/events', array_replace($basePayload, [
        'title' => 'Admin API Draft Status Payload Event',
        'status' => 'draft',
    ]))->assertCreated();

    $draftRouteKey = (string) $draftResponse->json('data.record.route_key');
    $draftEvent = Event::query()->findOrFail($draftRouteKey);

    expect((string) $draftEvent->status)->toBe('draft')
        ->and($draftEvent->published_at)->toBeNull();

    $moderationSchemaResponse = $this->getJson('/api/v1/admin/events/'.$draftRouteKey.'/moderation-schema')
        ->assertOk();

    $actionField = collect($moderationSchemaResponse->json('data.schema.fields'))
        ->firstWhere('name', 'action');

    expect($actionField['allowed_values'] ?? [])
        ->toContain('submit_for_moderation');

    $approvedResponse = $this->postJson('/api/v1/admin/events', array_replace($basePayload, [
        'title' => 'Admin API Approved Status Payload Event',
        'status' => 'approved',
    ]))->assertCreated();

    $approvedRouteKey = (string) $approvedResponse->json('data.record.route_key');
    $approvedEvent = Event::query()->findOrFail($approvedRouteKey);

    expect((string) $approvedEvent->status)->toBe('approved')
        ->and($approvedEvent->published_at)->not->toBeNull();
});

it('filters admin event records by top-level date parameters and combines date filters with search', function () {
    $admin = adminApiUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $matchingDateAndStatusEvent = Event::factory()->create([
        'title' => 'Admin API Date Plus Status Match',
        'starts_at' => Carbon::parse('2026-05-10 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Event::factory()->create([
        'title' => 'Admin API Date Plus Status Wrong Status',
        'starts_at' => Carbon::parse('2026-05-10 05:00:00', 'UTC'),
        'status' => 'draft',
    ]);

    $withinRange = Event::factory()->create([
        'title' => 'Admin API Date Range Within',
        'starts_at' => Carbon::parse('2026-05-12 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Event::factory()->create([
        'title' => 'Admin API Date Range Outside',
        'starts_at' => Carbon::parse('2026-05-15 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    $searchDateMatch = Event::factory()->create([
        'title' => 'Admin API Search Dhuha Match',
        'starts_at' => Carbon::parse('2026-05-10 03:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Event::factory()->create([
        'title' => 'Admin API Search Dhuha Wrong Date',
        'starts_at' => Carbon::parse('2026-05-14 03:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Sanctum::actingAs($admin);

    $dateAndStatusResponse = $this->getJson('/api/v1/admin/events?starts_on_local_date=2026-05-10&filter[status]=approved')
        ->assertOk();

    expect($dateAndStatusResponse->json('meta.pagination.total'))->toBe(2)
        ->and(collect($dateAndStatusResponse->json('data'))->pluck('route_key')->all())->toContain($matchingDateAndStatusEvent->getRouteKey(), $searchDateMatch->getRouteKey());

    $rangeResponse = $this->getJson('/api/v1/admin/events?starts_after=2026-05-11&starts_before=2026-05-13')
        ->assertOk();

    expect($rangeResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($rangeResponse->json('data'))->pluck('route_key')->all())->toContain($withinRange->getRouteKey());

    $searchAndDateResponse = $this->getJson('/api/v1/admin/events?search=Dhuha&starts_on_local_date=2026-05-10')
        ->assertOk();

    expect($searchAndDateResponse->json('meta.pagination.total'))->toBe(1)
        ->and(collect($searchAndDateResponse->json('data'))->pluck('route_key')->all())->toContain($searchDateMatch->getRouteKey());
});

it('surfaces public event change projections on admin event detail payloads', function () {
    $admin = adminApiUser('super_admin');
    $actor = User::factory()->create();
    $original = Event::factory()->create([
        'title' => 'Admin API Change Surface Original',
        'slug' => 'admin-api-change-surface-original',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'published_at' => now()->subDay(),
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);
    $firstReplacement = Event::factory()->create([
        'title' => 'Admin API Change Surface First Replacement',
        'slug' => 'admin-api-change-surface-first-replacement',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'published_at' => now()->subDay(),
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);
    $finalReplacement = Event::factory()->create([
        'title' => 'Admin API Change Surface Final Replacement',
        'slug' => 'admin-api-change-surface-final-replacement',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'published_at' => now()->subDay(),
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    EventChangeAnnouncement::unguarded(function () use ($actor, $original, $firstReplacement, $finalReplacement): void {
        EventChangeAnnouncement::query()->create([
            'event_id' => $original->id,
            'replacement_event_id' => $firstReplacement->id,
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'update_type' => EventChangeType::ReplacementLinked,
            'severity' => EventChangeSeverity::High,
            'message' => 'Sila rujuk majlis pengganti pertama.',
            'metadata' => [
                'status' => 'published',
                'changed_fields' => [],
            ],

            'published_at' => Carbon::parse('2026-05-05 12:00:00', 'UTC'),
            'created_at' => Carbon::parse('2026-05-05 12:00:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-05 12:00:00', 'UTC'),
        ]);

        EventChangeAnnouncement::query()->create([
            'event_id' => $firstReplacement->id,
            'replacement_event_id' => $finalReplacement->id,
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'update_type' => EventChangeType::ReplacementLinked,
            'severity' => EventChangeSeverity::High,
            'message' => 'Majlis pengganti pertama diganti pula.',
            'metadata' => [
                'status' => 'published',
                'changed_fields' => [],
            ],

            'published_at' => Carbon::parse('2026-05-05 12:05:00', 'UTC'),
            'created_at' => Carbon::parse('2026-05-05 12:05:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-05 12:05:00', 'UTC'),
        ]);

        EventChangeAnnouncement::query()->create([
            'event_id' => $original->id,
            'created_by_type' => User::class,
            'created_by_id' => $actor->id,
            'update_type' => EventChangeType::Other,
            'severity' => EventChangeSeverity::Info,
            'message' => 'Nota terkini untuk pautan lama.',
            'metadata' => [
                'status' => 'published',
                'changed_fields' => ['title'],
            ],

            'published_at' => Carbon::parse('2026-05-05 12:10:00', 'UTC'),
            'created_at' => Carbon::parse('2026-05-05 12:10:00', 'UTC'),
            'updated_at' => Carbon::parse('2026-05-05 12:10:00', 'UTC'),
        ]);
    });

    $finalReplacement->update([
        'visibility' => EventVisibility::Private,
    ]);

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/events/'.$original->getRouteKey())
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'events')
        ->assertJsonPath('data.record.attributes.active_change_notice.type', EventChangeType::Other->value)
        ->assertJsonPath('data.record.attributes.active_change_notice.public_message', 'Nota terkini untuk pautan lama.')
        ->assertJsonPath('data.record.attributes.replacement_event.id', $firstReplacement->id)
        ->assertJsonPath('data.record.attributes.replacement_event.route_key', $firstReplacement->getRouteKey())
        ->assertJsonPath('data.record.attributes.change_announcements.1.type', EventChangeType::ReplacementLinked->value)
        ->assertJsonPath('data.record.attributes.change_announcements.1.replacement_event.id', $firstReplacement->id)
        ->assertJsonMissingPath('data.record.attributes.latest_published_change_announcement')
        ->assertJsonMissingPath('data.record.attributes.latest_published_replacement_announcement')
        ->assertJsonMissingPath('data.record.attributes.published_change_announcements');
});

it('previews admin person creation without persisting the record', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/v1/admin/people?validate_only=1', [
        'name' => 'Previewed Admin API Person',
        'gender' => 'male',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
    ])->assertOk();

    $response
        ->assertJsonPath('data.resource.key', 'people')
        ->assertJsonPath('data.preview.validate_only', true)
        ->assertJsonPath('data.preview.operation', 'create')
        ->assertJsonPath('data.preview.normalized_payload.address.country_id', ensureAdminApiMalaysiaCountryExists())
        ->assertJsonPath('data.preview.current_record', null);

    expect(Person::query()->where('name', 'Previewed Admin API Person')->exists())->toBeFalse();
});

it('previews admin person updates without persisting the record', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Previewable Admin API Person',
    ]);
    $originalName = (string) $person->name;
    $personRouteKey = (string) $person->getRouteKey();

    Sanctum::actingAs($admin);

    $response = $this->putJson('/api/v1/admin/people/'.$personRouteKey.'?validate_only=1', [
        'name' => 'Previewed Admin API Person Updated',
        'gender' => 'male',
        'status' => 'verified',
        'allow_public_event_submission' => true,
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
        ],
        'clear_square' => true,
    ])->assertOk();

    $response
        ->assertJsonPath('data.resource.key', 'people')
        ->assertJsonPath('data.preview.validate_only', true)
        ->assertJsonPath('data.preview.operation', 'update')
        ->assertJsonPath('data.preview.current_record.route_key', $personRouteKey)
        ->assertJsonPath('data.preview.destructive_media_fields.0', 'clear_square')
        ->assertJsonPath('data.preview.warnings.0.field', 'clear_square');

    expect(Person::query()->findOrFail($person->getKey())->name)->toBe($originalName);
});

it('returns autofill hints and conditional requirements in admin api dry runs', function () {
    ensureAdminApiMalaysiaCountryExists();
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/admin/events?validate_only=1&apply_defaults=1', [
        'title' => 'Admin API AI Feedback Preview',
        'event_date' => '2026-06-10',
    ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_error')
        ->assertJsonPath('error.details.feedback.validate_only', true)
        ->assertJsonPath('error.details.feedback.apply_defaults', true)
        ->assertJsonPath('error.details.feedback.normalized_payload.timezone', 'Asia/Kuala_Lumpur')
        ->assertJsonPath('error.details.feedback.normalized_payload.event_format', EventFormat::InPerson->value)
        ->assertJsonPath('error.details.feedback.normalized_payload.prayer_time', EventPrayerTime::LainWaktu->value)
        ->assertJsonPath('error.details.feedback.issues.0.field', 'custom_time')
        ->assertJsonPath('error.details.feedback.issues.0.required_because.prayer_time', EventPrayerTime::LainWaktu->value);
});

it('returns remediation details for validate-only admin api create validation failures', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/v1/admin/people?validate_only=1', [
        'name' => 'Remediation Preview API Person',
    ])->assertUnprocessable();

    $fixPlan = collect($response->json('error.details.fix_plan'))->keyBy('field');
    $remainingBlockers = collect($response->json('error.details.remaining_blockers'))->keyBy('field');

    $response
        ->assertJsonPath('error.code', 'validation_error')
        ->assertJsonPath('error.details.normalized_payload_preview.name', 'Remediation Preview API Person')
        ->assertJsonPath('error.details.normalized_payload_preview.gender', 'male')
        ->assertJsonMissingPath('error.details.normalized_payload_preview.address')
        ->assertJsonPath('error.details.can_retry', false);

    expect($fixPlan->get('gender'))
        ->toMatchArray([
            'action' => 'set_field',
            'field' => 'gender',
            'value' => 'male',
            'auto_apply_safe' => true,
        ])
        ->and($fixPlan->get('status'))->toMatchArray([
            'action' => 'set_field',
            'field' => 'status',
            'value' => 'verified',
            'auto_apply_safe' => true,
        ])
        ->and($fixPlan->has('address'))->toBeFalse()
        ->and($remainingBlockers->keys()->all())->toContain('address', 'address.country_id');
});

it('returns structured enum suggestions for admin api validation errors', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/v1/admin/events', [
        'title' => 'Admin API Invalid Enum Preview',
        'event_date' => '2026-06-10',
        'custom_time' => '8:30 PM',
        'event_format' => 'in_persn',
    ])->assertUnprocessable()
        ->assertJsonPath('error.code', 'validation_error')
        ->assertJsonPath('error.details.feedback.validate_only', false)
        ->assertJsonPath('error.details.feedback.apply_defaults', false);

    $issue = collect($response->json('error.details.feedback.issues'))
        ->firstWhere('field', 'event_format');

    expect($issue)
        ->toBeArray()
        ->and($issue['closest_valid_value'] ?? null)->toBe(EventFormat::InPerson->value)
        ->and($issue['suggested'] ?? null)->toBe(EventFormat::InPerson->value)
        ->and(data_get($issue, 'allowed_values.0'))->toBe(EventFormat::InPerson->value);
});

it('returns retryable remediation details for validate-only admin api update validation failures', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Retryable Admin API Person',
        'gender' => 'male',
        'status' => 'verified',
    ]);
    $personRouteKey = (string) $person->getRouteKey();

    Sanctum::actingAs($admin);

    $response = $this->putJson('/api/v1/admin/people/'.$personRouteKey.'?validate_only=1', [
        'name' => 'Retryable Admin API Person Updated',
    ])->assertUnprocessable();

    $fixPlan = collect($response->json('error.details.fix_plan'))->keyBy('field');

    $response
        ->assertJsonPath('error.code', 'validation_error')
        ->assertJsonPath('error.details.normalized_payload_preview.name', 'Retryable Admin API Person Updated')
        ->assertJsonPath('error.details.normalized_payload_preview.gender', $person->gender->value)
        ->assertJsonPath('error.details.normalized_payload_preview.status', $person->status)
        ->assertJsonCount(0, 'error.details.remaining_blockers')
        ->assertJsonPath('error.details.can_retry', true);

    expect($fixPlan->get('gender'))->toMatchArray([
        'action' => 'set_field',
        'field' => 'gender',
        'value' => $person->gender->value,
        'auto_apply_safe' => true,
    ])->and($fixPlan->get('status'))->toMatchArray([
        'action' => 'set_field',
        'field' => 'status',
        'value' => $person->status,
        'auto_apply_safe' => true,
    ]);
});
