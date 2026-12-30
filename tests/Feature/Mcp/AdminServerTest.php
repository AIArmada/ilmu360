<?php

use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Persons\Enums\AssignmentStatus;
use AIArmada\Persons\Enums\TitleUsagePosition;
use AIArmada\Persons\Features\Titles\Models\Title;
use AIArmada\Persons\Features\Titles\Models\TitleAssignment;
use AIArmada\Persons\Features\Titles\Models\TitleCategory;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\EventChangeSeverity;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\EntryPoints\Mcp\Tools\AdminReviewMembershipApplicationTool;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Models\Reference;
use App\Features\Reports\EntryPoints\Mcp\Tools\AdminTriageReportTool;
use App\Features\Reports\Models\Report;
use App\Models\User;
use App\Platform\Mcp\Servers\AdminServer;
use App\Platform\Mcp\Tools\Admin\AdminCreateRecordTool;
use App\Platform\Mcp\Tools\Admin\AdminGetRecordActionsTool;
use App\Platform\Mcp\Tools\Admin\AdminGetRecordTool;
use App\Platform\Mcp\Tools\Admin\AdminGetResourceMetaTool;
use App\Platform\Mcp\Tools\Admin\AdminGetWriteSchemaTool;
use App\Platform\Mcp\Tools\Admin\AdminListRecordsTool;
use App\Platform\Mcp\Tools\Admin\AdminListRelatedRecordsTool;
use App\Platform\Mcp\Tools\Admin\AdminListResourcesTool;
use App\Platform\Mcp\Tools\Admin\AdminUpdateRecordTool;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/Support/AdminServerFixtures.php';

it('lists accessible admin resources for admin users through the MCP server', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminListResourcesTool::class)
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resources', fn (Collection $resources): bool => $resources->pluck('key')->intersect([
                'donation-channels', 'events', 'institutions', 'references', 'reports', 'people',
            ])->count() === 6)
            ->where('data.resources.0.key', fn (string $key): bool => filled($key))
            ->missing('data.resources.0.resource_class')
            ->etc());
});

it('can request verbose admin resource metadata through the MCP resource list tool', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminListResourcesTool::class, [
            'verbose' => true,
            'writable_only' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resources', fn (Collection $resources): bool => $resources->pluck('key')->contains('venues'))
            ->where('data.resources.0.resource_class', fn (string $resourceClass): bool => str_contains($resourceClass, 'Resource'))
            ->etc());
});

it('allows viewer-role admins to use read tools', function () {
    $viewer = adminMcpUser('viewer');

    AdminServer::actingAs($viewer)
        ->tool(AdminListResourcesTool::class)
        ->assertOk()
        ->assertHasNoErrors();
});

it('hides write tools when the authenticated user has no writable admin access', function () {
    $viewer = User::factory()->create();

    AdminServer::actingAs($viewer)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'people',
            'operation' => 'create',
        ])
        ->assertHasErrors(['Tool [admin-get-write-schema] not found.']);
});

it('matches richer public search behavior for persons, institutions, and references through admin MCP list records', function () {
    $admin = adminMcpUser('super_admin');

    $matchingPerson = Person::factory()->create([
        'name' => 'Admin MCP Person Match',
        'status' => 'verified',
    ]);
    $otherPerson = Person::factory()->create([
        'name' => 'Admin MCP Person Other',
        'status' => 'verified',
    ]);

    $syeikhulMaqariTitle = Title::create([
        'category_id' => TitleCategory::firstOrCreate(['code' => 'religious', 'name' => 'Religious Title'])->id,
        'name' => 'Syeikhul Maqari',
        'short_form' => 'Syeikhul Maqari',
        'usage_position' => TitleUsagePosition::BeforeName,
        'sort_order' => 21,
    ]);

    TitleAssignment::create([
        'titleable_type' => $matchingPerson->getMorphClass(),
        'titleable_id' => $matchingPerson->getKey(),
        'title_id' => $syeikhulMaqariTitle->getKey(),
        'status' => AssignmentStatus::Active,
    ]);

    app(PersonSearchService::class)->syncPersonRecord($matchingPerson);
    app(PersonSearchService::class)->syncPersonRecord($otherPerson);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'people',
            'search' => 'syeikhul maqari',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.resource.key', 'people')
            ->where('meta.pagination.total', 1)
            ->where('data.0.id', (string) $matchingPerson->getKey())
            ->etc());

    $matchingInstitution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);
    Institution::factory()->create([
        'name' => 'Pusat Pengajian An-Nur',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'institutions',
            'search' => 'Hidayh',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.resource.key', 'institutions')
            ->where('meta.pagination.total', 1)
            ->where('data.0.id', (string) $matchingInstitution->getKey())
            ->etc());

    $matchingReference = Reference::factory()->create([
        'title' => 'Rujukan Tajwid',
        'description' => 'Syarahan tajwid dan adab',
        'status' => 'verified',
    ]);
    Reference::factory()->create([
        'title' => 'Rujukan Lain',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'references',
            'search' => 'tajwid adab',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.resource.key', 'references')
            ->where('meta.pagination.total', 1)
            ->where('data.0.id', (string) $matchingReference->getKey())
            ->etc());
});

it('reviews membership applications through the admin MCP workflow tool', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create();
    $applicant = User::factory()->create();
    $application = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $applicant->getKey(),
            'status' => 'pending',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminReviewMembershipApplicationTool::class, [
            'record_key' => $application->getKey(),
            'action' => 'approve',
            'granted_role' => 'viewer',
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.errors.granted_role.0', fn ($message): bool => is_string($message) && $message !== '')
            ->etc());

    expect($application->fresh()?->status->value)->toBe('pending')
        ->and($institution->fresh()->members()->whereKey($applicant->getKey())->exists())->toBeFalse();

    AdminServer::actingAs($admin)
        ->tool(AdminReviewMembershipApplicationTool::class, [
            'record_key' => $application->getKey(),
            'action' => 'approve',
            'granted_role' => 'admin',
            'reviewer_note' => 'Approved through admin MCP.',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.id', $application->getKey())
            ->where('data.record.status', 'approved')
            ->etc());

    expect($application->fresh()?->status->value)->toBe('approved')
        ->and($application->fresh()?->granted_role)->toBe('admin')
        ->and($application->fresh()?->reviewer_id)->toBe($admin->getKey())
        ->and($institution->fresh()->members()->whereKey($applicant->getKey())->exists())->toBeTrue();
});

it('exposes application review workflow tools for membership applications on admin record actions', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create();
    $application = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create(['status' => 'pending']);

    AdminServer::actingAs($admin)
        ->tool(AdminGetRecordActionsTool::class, [
            'resource_key' => 'membership-applications',
            'record_key' => $application->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.focus_actions.recommended_keys.0', 'get_membership_application_review_schema')
            ->where('data.focus_actions.actions', fn ($actions): bool => data_get(collect($actions)->firstWhere('key', 'get_membership_application_review_schema'), 'tool') === 'admin-get-membership-application-review-schema')
            ->where('data.focus_actions.actions', fn ($actions): bool => data_get(collect($actions)->firstWhere('key', 'review_membership_application'), 'tool') === 'admin-review-membership-application')
            ->etc());
});

it('triages reports through the admin MCP workflow tool', function () {
    $admin = adminMcpUser('moderator');
    $report = Report::factory()->create([
        'status' => 'open',
        'reviewed_by_id' => null,
        'resolution' => null,
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminTriageReportTool::class, [
            'record_key' => $report->getKey(),
            'action' => 'resolve',
            'resolution_note' => 'Handled through admin MCP.',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'reports')
            ->where('data.record.route_key', $report->getRouteKey())
            ->where('data.record.attributes.status', 'resolved')
            ->where('data.record.attributes.resolution', 'Handled through admin MCP.')
            ->etc());

    $report->refresh();

    expect($report->status)->toBe(ReportStatus::Resolved)
        ->and($report->reviewed_by_id)->toBe($admin->getKey())
        ->and($report->resolution)->toBe('Handled through admin MCP.');
});

it('exposes report write schema and creates and updates reports through the admin MCP server', function () {
    $admin = adminMcpUser('moderator');
    $reporter = User::factory()->create();
    $event = Event::factory()->create();
    $reference = Reference::factory()->verified()->create();

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'reports',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'reports')
            ->where('data.schema.resource_key', 'reports')
            ->where('data.schema.content_type', 'application/json')
            ->where('data.schema.tool_arguments.resource_key', 'reports')
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'evidence'), 'mcp_upload.shape') === 'array<file_descriptor>'
                && collect($fields)
                    ->pluck('name')
                    ->filter(fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'clear_'))
                    ->isEmpty())
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'reports',
            'payload' => [
                'reportable_type' => 'event',
                'reportable_id' => (string) $event->getKey(),
                'report_type' => 'wrong_info',
                'message' => 'Created through admin MCP.',
                'status' => 'open',
                'reporter_id' => (string) $reporter->getKey(),
                'evidence' => [
                    adminMcpImageDescriptor('admin-mcp-report-evidence.png'),
                ],
            ],
        ])
        ->assertOk();

    $report = Report::query()->where('message', 'Created through admin MCP.')->firstOrFail();
    $reportRouteKey = (string) $report->getKey();

    expect($report->reportable_type)->toBe('event')
        ->and($report->reportable_id)->toBe($event->getKey())
        ->and($report->report_type)->toBe('wrong_info')
        ->and($report->reporter_id)->toBe($reporter->getKey())
        ->and($report->getMedia('evidence'))->toHaveCount(1);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'reports',
            'record_key' => $reportRouteKey,
            'payload' => [
                'reportable_type' => 'reference',
                'reportable_id' => (string) $reference->getKey(),
                'report_type' => 'fake_reference',
                'message' => 'Updated through admin MCP.',
                'status' => 'resolved',
                'reporter_id' => (string) $reporter->getKey(),
                'reviewed_by_id' => (string) $admin->getKey(),
                'resolution' => 'Resolved through admin MCP.',
                'evidence' => [
                    adminMcpImageDescriptor('admin-mcp-report-evidence-updated.png'),
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.reportable_type', 'reference')
            ->where('data.record.attributes.report_type', 'fake_reference')
            ->where('data.record.attributes.status', 'resolved')
            ->where('data.record.attributes.resolution', 'Resolved through admin MCP.')
            ->etc());

    $report->refresh();

    expect($report->reportable_type)->toBe('reference')
        ->and($report->reportable_id)->toBe($reference->getKey())
        ->and($report->report_type)->toBe('fake_reference')
        ->and($report->status)->toBe(ReportStatus::Resolved)
        ->and($report->reviewed_by_id)->toBe($admin->getKey())
        ->and($report->resolution)->toBe('Resolved through admin MCP.')
        ->and($report->getMedia('evidence'))->toHaveCount(1);
});

it('returns resource metadata, record listings, and record detail for persons', function () {
    $admin = adminMcpUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Admin MCP Person',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);

    AdminServer::actingAs($admin)
        ->tool(AdminGetResourceMetaTool::class, [
            'resource_key' => 'people',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'people')
            ->where('data.resource.api_routes.collection', '/api/v1/admin/people')
            ->where('data.resource.api_routes.schema', '/api/v1/admin/people/schema')
            ->where('data.resource.mcp_tools.list_records.tool', 'admin-list-records')
            ->where('data.resource.mcp_tools.list_records.arguments.resource_key', 'people')
            ->where('data.resource.mcp_tools.list_records.arguments.filters', 'object')
            ->where('data.resource.mcp_tools.get_record_actions.tool', 'admin-get-record-actions')
            ->where('data.resource.mcp_tools.get_record_actions.arguments.record_key', 'record')
            ->where('data.resource.mcp_tools.create.arguments.validate_only', false)
            ->where('data.resource.mcp_tools.update.arguments.validate_only', false)
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'people',
            'search' => 'Admin MCP Person',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.0.id', $person->getKey())
            ->where('data.0.title', 'Admin MCP Person')
            ->where('meta.resource.key', 'people')
            ->where('meta.pagination.page', 1)
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetRecordTool::class, [
            'resource_key' => 'people',
            'record_key' => $person->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.route_key', $person->getRouteKey())
            ->where('data.record.attributes.name', 'Admin MCP Person')
            ->etc());
});

it('redacts tracked property write keys in admin MCP payloads', function () {
    $admin = adminMcpUser('super_admin');
    $trackedProperty = TrackedProperty::query()
        ->withoutOwnerScope()
        ->whereNull('owner_type')
        ->whereNull('owner_id')
        ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
        ->first();

    expect($trackedProperty)->not->toBeNull();

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'tracked-properties',
            'search' => (string) $trackedProperty?->name,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.resource.key', 'tracked-properties')
            ->where('data.0.id', (string) $trackedProperty?->getKey())
            ->where('data.0.attributes.write_key', 'present')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetRecordTool::class, [
            'resource_key' => 'tracked-properties',
            'record_key' => (string) $trackedProperty?->getRouteKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.route_key', (string) $trackedProperty?->getRouteKey())
            ->where('data.record.attributes.write_key', 'present')
            ->etc());
});

it('returns focused next-step actions for admin records through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $event = Event::factory()->create([
        'title' => 'Admin MCP Actionable Event',
        'status' => 'pending',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminGetRecordActionsTool::class, [
            'resource_key' => 'events',
            'record_key' => $event->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'events')
            ->where('data.record.route_key', $event->getRouteKey())
            ->where('data.focus_actions.recommended_keys.0', 'get_event_moderation_schema')
            ->where('data.focus_actions.actions', fn ($actions): bool => array_diff(
                ['get_record', 'get_update_schema', 'update_record', 'get_event_moderation_schema', 'moderate_event'],
                collect($actions)->pluck('key')->all(),
            ) === [])
            ->where('data.focus_actions.actions', fn ($actions): bool => data_get(collect($actions)->firstWhere('key', 'get_event_moderation_schema'), 'tool') === 'admin-get-event-moderation-schema')
            ->where('data.focus_actions.actions', fn ($actions): bool => data_get(collect($actions)->firstWhere('key', 'moderate_event'), 'tool') === 'admin-moderate-event')
            ->where('data.focus_actions.actions', fn ($actions): bool => collect(data_get(collect($actions)->firstWhere('key', 'moderate_event'), 'requires', []))->contains('get_event_moderation_schema'))
            ->where('data.focus_actions.actions', fn ($actions): bool => collect(data_get(collect($actions)->firstWhere('key', 'moderate_event'), 'schema.available_actions', []))
                ->pluck('key')
                ->contains('approve'))
            ->etc());
});

it('lists related records through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $relatedTitle = 'Nested MCP Event '.Str::ulid();
    $person = Person::factory()->create([
        'name' => 'Nested MCP Person',
    ]);
    $event = Event::factory()->create([
        'title' => $relatedTitle,
    ]);

    $event->persons()->attach($person);

    AdminServer::actingAs($admin)
        ->tool(AdminGetResourceMetaTool::class, [
            'resource_key' => 'people',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.api_routes.related_collection', '/api/v1/admin/people/record/relations/relation')
            ->where('data.resource.mcp_tools.list_related_records.tool', 'admin-list-related-records')
            ->where('data.resource.mcp_tools.list_related_records.arguments.resource_key', 'people')
            ->where('data.resource.mcp_tools.list_related_records.arguments.record_key', 'record')
            ->where('data.resource.mcp_tools.list_related_records.arguments.relation', 'relation')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRelatedRecordsTool::class, [
            'resource_key' => 'people',
            'record_key' => $person->getKey(),
            'relation' => 'events',
            'search' => $relatedTitle,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.0.route_key', $event->getRouteKey())
            ->where('data.0.title', $relatedTitle)
            ->where('meta.resource.key', 'people')
            ->where('meta.parent_record.route_key', $person->getRouteKey())
            ->where('meta.relation.name', 'events')
            ->where('meta.relation.related_resource.key', 'events')
            ->etc());
});

it('exposes timezone-aware metadata for admin event resources', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminGetResourceMetaTool::class, [
            'resource_key' => 'events',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'events')
            ->where('data.resource.timezone_sensitive', true)
            ->where('data.resource.date_semantics.storage_timezone', 'UTC')
            ->where('data.resource.date_semantics.local_date_filter', 'starts_on_local_date')
            ->where('data.resource.mcp_tools.list_records.arguments.filters', 'object')
            ->where('data.resource.mcp_tools.list_records.arguments.starts_after', null)
            ->where('data.resource.mcp_tools.list_records.arguments.starts_before', null)
            ->where('data.resource.mcp_tools.list_records.arguments.starts_on_local_date', null)
            ->where('data.resource.mcp_tools.get_record.tool', 'admin-get-record')
            ->where('data.resource.mcp_tools.get_record_actions.tool', 'admin-get-record-actions')
            ->where('data.resource.mcp_tools.get_record.arguments.resource_key', 'events')
            ->where('data.resource.mcp_tools.get_record.arguments.record_key', 'record')
            ->etc());
});

it('filters admin event records by structured filters through the MCP server', function () {
    $admin = adminMcpUser('super_admin');

    $draftOnlineEvent = Event::factory()->create([
        'title' => 'Admin MCP Filtered Draft Online Event',
        'status' => 'draft',
        'delivery_mode' => EventFormat::Online,
        'visibility' => EventVisibility::Public,
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
    ]);

    Event::factory()->create([
        'title' => 'Admin MCP Approved Physical Event',
        'status' => 'approved',
        'delivery_mode' => EventFormat::InPerson,
        'visibility' => EventVisibility::Private,
        'event_category_ids' => [eventCategoryId('forum_diskusi')],
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'filters' => [
                'status' => 'draft',
                'event_format' => 'online',
                'visibility' => 'public',
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $draftOnlineEvent->getKey())
            ->where('data.0.title', 'Admin MCP Filtered Draft Online Event')
            ->where('meta.resource.key', 'events')
            ->etc());
});

it('filters admin event records by status, boolean, and visibility filters through the MCP server', function () {
    $admin = adminMcpUser('super_admin');

    $approvedPublic = Event::factory()->create([
        'title' => 'Admin MCP Single Filter Approved Public',
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now(),
    ]);

    $draftPrivate = Event::factory()->create([
        'title' => 'Admin MCP Single Filter Draft Private',
        'status' => 'draft',
        'visibility' => EventVisibility::Private,
        'published_at' => null,
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'filters' => [
                'status' => 'approved',
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $approvedPublic->getKey())
            ->where('data.0.title', 'Admin MCP Single Filter Approved Public')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'filters' => [
                'status' => 'draft',
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $draftPrivate->getKey())
            ->where('data.0.title', 'Admin MCP Single Filter Draft Private')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'filters' => [
                'published' => true,
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $approvedPublic->getKey())
            ->where('data.0.title', 'Admin MCP Single Filter Approved Public')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'filters' => [
                'published' => false,
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $draftPrivate->getKey())
            ->where('data.0.title', 'Admin MCP Single Filter Draft Private')
            ->etc());
});

it('surfaces public event change projections on admin event record detail through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $actor = User::factory()->create();
    $original = Event::factory()->create([
        'title' => 'Admin MCP Change Surface Original',
        'slug' => 'admin-mcp-change-surface-original',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'published_at' => now()->subDay(),
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);
    $firstReplacement = Event::factory()->create([
        'title' => 'Admin MCP Change Surface First Replacement',
        'slug' => 'admin-mcp-change-surface-first-replacement',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHour(),
        'published_at' => now()->subDay(),
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);
    $finalReplacement = Event::factory()->create([
        'title' => 'Admin MCP Change Surface Final Replacement',
        'slug' => 'admin-mcp-change-surface-final-replacement',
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

    AdminServer::actingAs($admin)
        ->tool(AdminGetRecordTool::class, [
            'resource_key' => 'events',
            'record_key' => $original->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.route_key', $original->getRouteKey())
            ->where('data.record.attributes.active_change_notice.type', EventChangeType::Other->value)
            ->where('data.record.attributes.replacement_event.id', $firstReplacement->id)
            ->where('data.record.attributes.change_announcements.1.type', EventChangeType::ReplacementLinked->value)
            ->where('data.record.attributes.change_announcements.1.replacement_event.id', $firstReplacement->id)
            ->missing('data.record.attributes.latest_published_change_announcement')
            ->missing('data.record.attributes.latest_published_replacement_announcement')
            ->missing('data.record.attributes.published_change_announcements')
            ->etc());
});

it('filters admin event records by local date through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $matchingEvent = Event::factory()->create([
        'title' => 'Admin MCP Date Match',
        'starts_at' => Carbon::parse('2026-05-01 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Event::factory()->create([
        'title' => 'Admin MCP Date Miss',
        'starts_at' => Carbon::parse('2026-05-02 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'starts_on_local_date' => '2026-05-01',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $matchingEvent->getKey())
            ->where('data.0.title', 'Admin MCP Date Match')
            ->where('data.0.attributes.starts_on_local_date', '2026-05-01')
            ->where('meta.resource.key', 'events')
            ->where('meta.search', null)
            ->etc());
});

it('combines local-date and structured filters through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $matchingEvent = Event::factory()->create([
        'title' => 'Admin MCP Date Plus Filter Match',
        'starts_at' => Carbon::parse('2026-05-06 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Event::factory()->create([
        'title' => 'Admin MCP Date Plus Filter Wrong Status',
        'starts_at' => Carbon::parse('2026-05-06 05:00:00', 'UTC'),
        'status' => 'draft',
    ]);

    Event::factory()->create([
        'title' => 'Admin MCP Date Plus Filter Wrong Date',
        'starts_at' => Carbon::parse('2026-05-07 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'starts_on_local_date' => '2026-05-06',
            'filters' => [
                'status' => 'approved',
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $matchingEvent->getKey())
            ->where('data.0.title', 'Admin MCP Date Plus Filter Match')
            ->where('data.0.attributes.starts_on_local_date', '2026-05-06')
            ->etc());
});

it('filters admin event records by local date ranges through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $beforeRange = Event::factory()->create([
        'title' => 'Admin MCP Date Range Before',
        'starts_at' => Carbon::parse('2026-05-01 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    $withinRange = Event::factory()->create([
        'title' => 'Admin MCP Date Range Within',
        'starts_at' => Carbon::parse('2026-05-03 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    $afterRange = Event::factory()->create([
        'title' => 'Admin MCP Date Range After',
        'starts_at' => Carbon::parse('2026-05-05 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'starts_after' => '2026-05-03',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 2)
            ->where('data', fn (mixed $records): bool => collect($records)
                ->pluck('id')
                ->sort()
                ->values()
                ->all() === collect([
                    (string) $withinRange->getKey(),
                    (string) $afterRange->getKey(),
                ])->sort()->values()->all())
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'starts_before' => '2026-05-03',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 2)
            ->where('data', fn (mixed $records): bool => collect($records)
                ->pluck('id')
                ->sort()
                ->values()
                ->all() === collect([
                    (string) $beforeRange->getKey(),
                    (string) $withinRange->getKey(),
                ])->sort()->values()->all())
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'starts_after' => '2026-05-02',
            'starts_before' => '2026-05-04',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $withinRange->getKey())
            ->where('data.0.title', 'Admin MCP Date Range Within')
            ->etc());
});

it('searches admin event records and combines search with local dates through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $kuliahEvent = Event::factory()->create([
        'title' => 'Admin MCP Search Kuliah Match',
        'starts_at' => Carbon::parse('2026-05-08 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    $dhuhaDateMatch = Event::factory()->create([
        'title' => 'Admin MCP Search Dhuha Date Match',
        'starts_at' => Carbon::parse('2026-05-08 03:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    Event::factory()->create([
        'title' => 'Admin MCP Search Dhuha Wrong Date',
        'starts_at' => Carbon::parse('2026-05-09 03:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'search' => 'Kuliah Match',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $kuliahEvent->getKey())
            ->where('data.0.title', 'Admin MCP Search Kuliah Match')
            ->where('meta.search', 'Kuliah Match')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'search' => 'Dhuha',
            'starts_on_local_date' => '2026-05-08',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $dhuhaDateMatch->getKey())
            ->where('data.0.title', 'Admin MCP Search Dhuha Date Match')
            ->where('data.0.attributes.starts_on_local_date', '2026-05-08')
            ->where('meta.search', 'Dhuha')
            ->etc());
});

it('lists admin event records without server errors through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $event = Event::factory()->create([
        'title' => 'Admin MCP Unfiltered Event',
        'starts_at' => Carbon::parse('2026-04-23 02:00:00', 'UTC'),
        'status' => 'approved',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'page' => 1,
            'per_page' => 50,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $event->getKey())
            ->where('data.0.title', 'Admin MCP Unfiltered Event')
            ->where('data.0.attributes.starts_on_local_date', '2026-04-23')
            ->where('meta.resource.key', 'events')
            ->where('meta.pagination.page', 1)
            ->etc());
});

it('lists admin event records with prayer-relative metadata through the MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $admin->forceFill([
        'timezone' => 'Asia/Kuala_Lumpur',
    ])->save();

    $event = Event::factory()->create([
        'title' => 'Admin MCP Prayer Relative Event',
        'starts_at' => Carbon::parse('2026-04-23 02:00:00', 'UTC'),
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'age_group' => [EventAgeGroup::AllAges->value],
        'timing_mode' => 'prayer_relative',
        'prayer_reference' => PrayerReference::Maghrib->value,
        'prayer_offset' => PrayerOffset::Immediately->value,
        'prayer_display_text' => EventPrayerTime::SelepasMaghrib->getLabel(),
        'status' => 'approved',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminListRecordsTool::class, [
            'resource_key' => 'events',
            'filters' => [
                'status' => 'approved',
            ],
            'starts_on_local_date' => '2026-04-23',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->has('data', 1)
            ->where('data.0.id', $event->getKey())
            ->where('data.0.title', 'Admin MCP Prayer Relative Event')
            ->where('data.0.attributes.age_group.0', EventAgeGroup::AllAges->value)
            ->where('data.0.attributes.prayer_reference', PrayerReference::Maghrib->value)
            ->where('data.0.attributes.prayer_offset', 5)
            ->where('data.0.attributes.starts_on_local_date', '2026-04-23')
            ->where('data.0.attributes.timing_display', EventPrayerTime::SelepasMaghrib->getLabel())
            ->where('meta.resource.key', 'events')
            ->etc());

    expect($event->fresh()->categoryClassifications()->pluck('event_term_id')->all())
        ->toContain(eventCategoryId('kuliah_ceramah'));
});
