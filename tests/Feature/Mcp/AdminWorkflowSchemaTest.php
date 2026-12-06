<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\EntryPoints\Mcp\Tools\AdminGetContributionRequestReviewSchemaTool;
use App\Features\Contributions\EntryPoints\Mcp\Tools\AdminReviewContributionRequestTool;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminGetEventModerationSchemaTool;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminModerateEventTool;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Institutions\Models\Institution;
use App\Features\Membership\EntryPoints\Mcp\Tools\AdminGetMembershipApplicationReviewSchemaTool;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Reports\EntryPoints\Mcp\Tools\AdminGetReportTriageSchemaTool;
use App\Features\Reports\Models\Report;
use App\Models\User;
use App\Platform\Mcp\Servers\AdminServer;
use App\Platform\Mcp\Tools\Admin\AdminCreateRecordTool;
use App\Platform\Mcp\Tools\Admin\AdminGetWriteSchemaTool;
use App\Platform\Mcp\Tools\Admin\AdminUpdateRecordTool;
use Illuminate\Support\Str;

require_once dirname(__DIR__, 2).'/Support/AdminServerFixtures.php';

it('moderates events through the admin MCP workflow tool', function () {
    $admin = adminMcpUser('super_admin');
    $event = Event::factory()->create([
        'status' => 'approved',
        'published_at' => now(),
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminModerateEventTool::class, [
            'record_key' => $event->getKey(),
            'action' => 'remoderate',
            'note' => 'Content needs re-review.',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'events')
            ->where('data.record.route_key', $event->getRouteKey())
            ->where('data.record.attributes.status', 'pending')
            ->etc());

    $event->refresh();

    expect((string) $event->status)->toBe('pending');

    $review = OwnerContext::withOwner(null, fn () => ModerationReview::query()->forActionable($event->getMorphClass(), (string) $event->getKey())->latest()->first());

    expect($review?->type?->value)->toBe('remoderated');
});

it('submits draft events for moderation through the admin MCP workflow tool', function () {
    $admin = adminMcpUser('super_admin');
    $event = Event::factory()->create([
        'status' => 'draft',
        'published_at' => null,
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminGetEventModerationSchemaTool::class, [
            'record_key' => $event->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.defaults.action', 'submit_for_moderation')
            ->where('data.schema.fields.0.allowed_values', ['submit_for_moderation'])
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminModerateEventTool::class, [
            'record_key' => $event->getKey(),
            'action' => 'submit_for_moderation',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'events')
            ->where('data.record.route_key', $event->getRouteKey())
            ->where('data.record.attributes.status', 'pending')
            ->etc());

    expect((string) ($event->fresh()?->status))->toBe('pending');

    AdminServer::actingAs($admin)
        ->tool(AdminGetEventModerationSchemaTool::class, [
            'record_key' => $event->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.fields.0.allowed_values', ['approve', 'request_changes', 'reject', 'cancel'])
            ->etc());
});

it('reviews contribution requests through the admin MCP workflow tool', function () {
    $admin = adminMcpUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Pending MCP Person',
        'status' => 'pending',
    ]);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => $person->getKey(),
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => $person->name,
            'gender' => 'female',
        ],
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminReviewContributionRequestTool::class, [
            'record_key' => $request->getKey(),
            'action' => 'reject',
            'reason_code' => 'needs_more_evidence',
            'reviewer_note' => 'Need stronger sourcing.',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'contribution-requests')
            ->where('data.record.route_key', $request->getRouteKey())
            ->where('data.record.attributes.status', 'rejected')
            ->where('data.record.attributes.reason_code', 'needs_more_evidence')
            ->etc());

    expect($request->fresh()?->status)->toBe(ContributionRequestStatus::Rejected)
        ->and($request->fresh()?->reason_code)->toBe('needs_more_evidence')
        ->and($person->fresh()?->status)->toBe('rejected')
        ->and((string) $person->fresh()?->status)->toBeIn(['inactive', 'rejected']);
});

it('returns explicit admin workflow schemas through dedicated MCP schema tools', function () {
    $admin = adminMcpUser('super_admin');
    $event = Event::factory()->create([
        'status' => 'pending',
    ]);
    $report = Report::factory()->create([
        'status' => 'open',
    ]);
    $person = Person::factory()->create([
        'name' => 'Schema MCP Person',
        'status' => 'pending',
    ]);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Create,
        'subject_type' => ContributionSubjectType::Person,
        'entity_type' => $person->getMorphClass(),
        'entity_id' => $person->getKey(),
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'name' => $person->name,
            'gender' => 'female',
        ],
    ]);
    $institution = Institution::factory()->create();
    $applicant = User::factory()->create();
    $application = MembershipApplication::factory()
        ->for($institution, 'subject')
        ->create([
            'applicant_id' => $applicant->getKey(),
            'status' => 'pending',
        ]);

    AdminServer::actingAs($admin)
        ->tool(AdminGetEventModerationSchemaTool::class, [
            'record_key' => $event->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'events')
            ->where('data.record.route_key', $event->getRouteKey())
            ->where('data.schema.action', 'moderate_event')
            ->where('data.schema.defaults.action', 'approve')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetReportTriageSchemaTool::class, [
            'record_key' => $report->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'reports')
            ->where('data.record.route_key', $report->getRouteKey())
            ->where('data.schema.action', 'triage_report')
            ->where('data.schema.defaults.action', 'triage')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetContributionRequestReviewSchemaTool::class, [
            'record_key' => $request->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'contribution-requests')
            ->where('data.record.route_key', $request->getRouteKey())
            ->where('data.schema.action', 'review_contribution_request')
            ->where('data.schema.defaults.action', 'approve')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetMembershipApplicationReviewSchemaTool::class, [
            'record_key' => $application->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.action', 'review_membership_application')
            ->where('data.schema.defaults.action', 'approve')
            ->etc());
});

it('exposes series write schema and creates and updates series through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $suffix = Str::lower((string) Str::ulid());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'series',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'series')
            ->where('data.schema.resource_key', 'series')
            ->where('data.schema.content_type', 'application/json')
            ->where('data.schema.tool_arguments.resource_key', 'series')
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'cover'), 'mcp_upload.shape') === 'file_descriptor'
                && data_get(collect($fields)->firstWhere('name', 'gallery'), 'mcp_upload.shape') === 'array<file_descriptor>')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'series',
            'payload' => [
                'title' => 'Admin MCP Series '.$suffix,
                'slug' => 'admin-mcp-series-'.$suffix,
                'description' => 'Series created through MCP.',
                'visibility' => 'public',
                'status' => 'active',
                'cover' => adminMcpImageDescriptor('series-cover.png'),
                'gallery' => [
                    adminMcpImageDescriptor('series-gallery.png'),
                ],
            ],
        ])
        ->assertOk();

    $seriesRouteKey = (string) Series::query()->where('slug', 'admin-mcp-series-'.$suffix)->value('id');

    expect($seriesRouteKey)->not->toBeEmpty();

    $series = Series::query()->findOrFail($seriesRouteKey);

    expect($series->getMedia('cover'))->toHaveCount(1)
        ->and($series->getMedia('gallery'))->toHaveCount(1);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'series',
            'record_key' => $seriesRouteKey,
            'payload' => [
                'title' => 'Admin MCP Series Updated '.$suffix,
                'slug' => 'admin-mcp-series-updated-'.$suffix,
                'description' => 'Series updated through MCP.',
                'visibility' => 'private',
                'status' => 'inactive',
                'languages' => [],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.title', 'Admin MCP Series Updated '.$suffix)
            ->where('data.record.attributes.slug', 'admin-mcp-series-updated-'.$suffix)
            ->where('data.record.attributes.visibility', 'private')
            ->where('data.record.attributes.status', 'inactive')
            ->etc());

    $series->refresh();

    expect($series->title)->toBe('Admin MCP Series Updated '.$suffix)
        ->and($series->slug)->toBe('admin-mcp-series-updated-'.$suffix)
        ->and($series->visibility)->toBe('private')
        ->and((string) $series->status)->toBe('inactive');
});

it('exposes space write schema and creates and updates spaces through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $suffix = Str::lower((string) Str::ulid());
    $firstInstitution = Institution::factory()->create();
    $secondInstitution = Institution::factory()->create();

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'spaces',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'spaces')
            ->where('data.schema.resource_key', 'spaces')
            ->where('data.schema.content_type', 'application/json')
            ->where('data.schema.tool_arguments.resource_key', 'spaces')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'spaces',
            'payload' => [
                'name' => 'Admin MCP Space '.$suffix,
                'slug' => 'admin-mcp-space-'.$suffix,
                'capacity' => 40,
                'status' => 'active',
                'institutions' => [(string) $firstInstitution->getKey()],
            ],
        ])
        ->assertOk();

    $spaceRouteKey = (string) Space::query()->where('slug', 'admin-mcp-space-'.$suffix)->value('id');

    expect($spaceRouteKey)->not->toBeEmpty();

    $space = Space::query()->findOrFail($spaceRouteKey);

    expect($space->institutions()->pluck('institutions.id')->all())->toContain($firstInstitution->getKey());

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'spaces',
            'record_key' => $spaceRouteKey,
            'payload' => [
                'name' => 'Admin MCP Space Updated '.$suffix,
                'slug' => 'admin-mcp-space-updated-'.$suffix,
                'capacity' => 65,
                'status' => 'inactive',
                'institutions' => [(string) $secondInstitution->getKey()],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.name', 'Admin MCP Space Updated '.$suffix)
            ->where('data.record.attributes.slug', 'admin-mcp-space-updated-'.$suffix)
            ->where('data.record.attributes.capacity', 65)
            ->where('data.record.attributes.status', 'inactive')
            ->etc());

    $space->refresh();

    expect($space->name)->toBe('Admin MCP Space Updated '.$suffix)
        ->and($space->slug)->toBe('admin-mcp-space-updated-'.$suffix)
        ->and($space->capacity)->toBe(65)
        ->and((string) $space->status)->toBe('inactive')
        ->and($space->institutions()->pluck('institutions.id')->all())->toContain($secondInstitution->getKey())
        ->and($space->institutions()->pluck('institutions.id')->all())->not->toContain($firstInstitution->getKey());
});

it('exposes donation channel write schema and creates and updates donation channels through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create();

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'donation-channels',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'donation-channels')
            ->where('data.schema.resource_key', 'donation-channels')
            ->where('data.schema.content_type', 'application/json')
            ->where('data.schema.tool_arguments.resource_key', 'donation-channels')
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'qr'), 'mcp_upload.shape') === 'file_descriptor'
                && collect($fields)
                    ->pluck('name')
                    ->filter(fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'clear_'))
                    ->isEmpty())
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'donation-channels',
            'payload' => [
                'donatable_type' => 'institution',
                'donatable_id' => (string) $institution->getKey(),
                'label' => 'Tabung MCP',
                'recipient' => 'Masjid MCP',
                'method' => 'bank_account',
                'bank_code' => 'BCBB0235',
                'bank_name' => 'CIMB Bank Berhad',
                'account_number' => '9876543210',
                'status' => 'verified',
                'is_default' => true,
                'qr' => adminMcpImageDescriptor('admin-mcp-donation-channel-qr.png'),
            ],
        ])
        ->assertOk();

    $donationChannelRouteKey = (string) DonationChannel::query()
        ->where('recipient', 'Masjid MCP')
        ->value('id');

    expect($donationChannelRouteKey)->not->toBeEmpty();

    $donationChannel = DonationChannel::query()->findOrFail($donationChannelRouteKey);

    expect($donationChannel->donatable_type)->toBe('institution')
        ->and($donationChannel->donatable_id)->toBe($institution->getKey())
        ->and($donationChannel->method)->toBe('bank_account')
        ->and($donationChannel->bank_code)->toBe('BCBB0235')
        ->and($donationChannel->bank_name)->toBe('CIMB Bank Berhad')
        ->and($donationChannel->duitnow_type)->toBeNull()
        ->and($donationChannel->getMedia('qr'))->toHaveCount(1);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'donation-channels',
            'record_key' => $donationChannelRouteKey,
            'payload' => [
                'donatable_type' => 'institution',
                'donatable_id' => (string) $institution->getKey(),
                'label' => 'Tabung MCP Updated',
                'recipient' => 'Masjid MCP Updated',
                'method' => 'duitnow',
                'duitnow_type' => 'mobile',
                'duitnow_value' => '60123456789',
                'status' => 'inactive',
                'is_default' => false,
                'qr' => adminMcpImageDescriptor('admin-mcp-donation-channel-qr-updated.png'),
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.label', 'Tabung MCP Updated')
            ->where('data.record.attributes.method', 'duitnow')
            ->where('data.record.attributes.status', 'inactive')
            ->etc());

    $donationChannel->refresh();

    expect($donationChannel->label)->toBe('Tabung MCP Updated')
        ->and($donationChannel->recipient)->toBe('Masjid MCP Updated')
        ->and($donationChannel->method)->toBe('duitnow')
        ->and($donationChannel->bank_code)->toBeNull()
        ->and($donationChannel->bank_name)->toBeNull()
        ->and($donationChannel->account_number)->toBeNull()
        ->and($donationChannel->duitnow_type)->toBe('mobile')
        ->and($donationChannel->duitnow_value)->toBe('60123456789')
        ->and($donationChannel->status)->toBe(DonationChannelStatus::Inactive)
        ->and($donationChannel->getMedia('qr'))->toHaveCount(1);
});

it('exposes inspiration write schema and creates and updates inspirations through the admin MCP server', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'inspirations',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'inspirations')
            ->where('data.schema.resource_key', 'inspirations')
            ->where('data.schema.content_type', 'application/json')
            ->where('data.schema.tool_arguments.resource_key', 'inspirations')
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'main'), 'mcp_upload.shape') === 'file_descriptor')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'inspirations',
            'payload' => [
                'category' => 'quran_quote',
                'locale' => 'ms',
                'title' => 'Admin MCP Inspiration',
                'content' => 'Inspiration created through MCP.',
                'source' => 'MCP Source',
                'status' => 'active',
                'main' => adminMcpImageDescriptor('admin-mcp-inspiration-main.png'),
            ],
        ])
        ->assertOk();

    $inspirationRouteKey = (string) Inspiration::query()->where('title', 'Admin MCP Inspiration')->value('id');

    expect($inspirationRouteKey)->not->toBeEmpty();

    $inspiration = Inspiration::query()->findOrFail($inspirationRouteKey);

    expect($inspiration->getRawOriginal('category'))->toBe('quran_quote')
        ->and($inspiration->locale)->toBe('ms')
        ->and($inspiration->getMedia('main'))->toHaveCount(1);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'inspirations',
            'record_key' => $inspirationRouteKey,
            'payload' => [
                'category' => 'hadith_quote',
                'locale' => 'en',
                'title' => 'Admin MCP Inspiration Updated',
                'content' => 'Inspiration updated through MCP.',
                'source' => 'Updated MCP Source',
                'status' => 'inactive',
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.category', 'hadith_quote')
            ->where('data.record.attributes.locale', 'en')
            ->where('data.record.attributes.title', 'Admin MCP Inspiration Updated')
            ->where('data.record.attributes.status', 'inactive')
            ->etc());

    $inspiration->refresh();

    expect($inspiration->getRawOriginal('category'))->toBe('hadith_quote')
        ->and($inspiration->locale)->toBe('en')
        ->and($inspiration->title)->toBe('Admin MCP Inspiration Updated')
        ->and($inspiration->source)->toBe('Updated MCP Source')
        ->and((string) $inspiration->status)->toBe('inactive');
});

it('surfaces space report and inspiration update semantics through admin MCP write schemas', function () {
    $admin = adminMcpUser('super_admin');
    $space = Space::factory()->create([
        'capacity' => 40,
    ]);
    $report = Report::factory()->create([
        'status' => 'open',
    ]);
    $inspiration = Inspiration::factory()->create([
        'source' => 'Schema Source',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'spaces',
            'operation' => 'update',
            'record_key' => (string) $space->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'spaces')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('slug'), 'uniqueness_scope') === 'venue_spaces.slug:venue_id'
                    && data_get($fieldMap->get('capacity'), 'clear_semantics.explicit_null') === 'clear_to_null'
                    && data_get($fieldMap->get('institutions'), 'collection_semantics.submitted_array') === 'replace_relation_sync';
            })
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'reports',
            'operation' => 'update',
            'record_key' => (string) $report->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'reports')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('reportable_type'), 'paired_with') === 'reportable_id'
                    && data_get($fieldMap->get('report_type'), 'allowed_values_resolved_from') === 'reportable_type'
                    && data_get($fieldMap->get('reporter_id'), 'relation') === 'users'
                    && data_get($fieldMap->get('resolution'), 'clear_semantics.explicit_null') === 'clear_to_null'
                    && data_get($fieldMap->get('evidence'), 'collection_semantics.explicit_null') === 'preserve_existing_collection'
                    && data_get($fieldMap->get('evidence'), 'raw_http_clear_flag') === 'clear_evidence';
            })
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'inspirations',
            'operation' => 'update',
            'record_key' => (string) $inspiration->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'inspirations')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('content'), 'input_normalization.kind') === 'rich_text_document'
                    && data_get($fieldMap->get('source'), 'clear_semantics.explicit_null') === 'clear_to_null'
                    && data_get($fieldMap->get('main'), 'mutation_semantics') === 'replace_single_media_collection'
                    && data_get($fieldMap->get('main'), 'raw_http_clear_flag') === 'clear_main';
            })
            ->etc());
});

it('surfaces address-area update semantics through admin MCP write schemas', function () {
    $admin = adminMcpUser('super_admin');

    $countryId = ensureMcpMalaysiaCountryExists();
    $state = createTestAddressArea('Admin MCP Negeri '.Str::lower(Str::random(8)), 1, country: ensureTestMalaysiaCountry(), type: 'state');
    $district = createTestAddressArea('Admin MCP Daerah '.Str::lower(Str::random(8)), 2, parent: $state, country: ensureTestMalaysiaCountry(), type: 'district');
    $subdistrict = createTestAddressArea('Admin MCP Subdistrict '.Str::lower(Str::random(8)), 3, parent: $district, country: ensureTestMalaysiaCountry(), type: 'subdistrict');

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'address-areas',
            'operation' => 'update',
            'record_key' => (string) $subdistrict->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'address-areas')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('country_id'), 'required') === false
                    && data_get($fieldMap->get('parent_id'), 'required') === false
                    && data_get($fieldMap->get('level'), 'input_type') === 'integer'
                    && data_get($fieldMap->get('type'), 'required') === false
                    && data_get($fieldMap->get('name'), 'normalization.trim') === true;
            })
            ->etc());
});

it('returns write schema for supported resources and rejects unknown resources', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'people',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'people')
            ->where('data.schema.method', 'POST')
            ->where('data.schema.transport', 'mcp')
            ->where('data.schema.tool', 'admin-create-record')
            ->where('data.schema.tool_arguments.resource_key', 'people')
            ->where('data.schema.tool_arguments.payload', 'object')
            ->where('data.schema.tool_arguments.validate_only', false)
            ->where('data.schema.tool_arguments.apply_defaults', false)
            ->where('data.schema.apply_defaults_semantics.scope', 'preview_only')
            ->where('data.schema.apply_defaults_semantics.honored_when', 'validate_only=true and apply_defaults=true')
            ->where('data.schema.apply_defaults_semantics.persisted_writes', 'ignored; send the values you want saved')
            ->where('data.schema.endpoint', null)
            ->where('data.schema.content_type', 'application/json')
            ->where('data.schema.media_uploads_supported', true)
            ->where('data.schema.media_upload_transport', 'json_file_descriptor')
            ->where('data.schema.unsupported_fields', [])
            ->where('data.schema.fields', fn ($fields): bool => collect($fields)
                ->pluck('name')
                ->filter(fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'clear_'))
                ->isEmpty())
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'avatar'), 'mcp_upload.shape') === 'file_descriptor'
                && data_get(collect($fields)->firstWhere('name', 'gallery'), 'mcp_upload.shape') === 'array<file_descriptor>'
                && data_get(collect($fields)->firstWhere('name', 'avatar'), 'mcp_upload.transport') === 'json_file_descriptor'
                && data_get(collect($fields)->firstWhere('name', 'avatar'), 'mcp_upload.required_fields') === ['filename']
                && data_get(collect($fields)->firstWhere('name', 'avatar'), 'mcp_upload.exactly_one_of') === ['content_base64', 'content_url', 'download_url']
                && data_get(collect($fields)->firstWhere('name', 'gallery'), 'mcp_upload.accepted_mime_types.0') === 'image/jpeg')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'events',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'events')
            ->where('data.schema.method', 'POST')
            ->where('data.schema.tool', 'admin-create-event')
            ->where('data.schema.tool_arguments.primary_organizer_key', 'route_key')
            ->where('data.schema.tool_arguments.institution_key', 'route_key')
            ->where('data.schema.mcp_only_semantics.route_keys.person_keys', 'resolves to persons')
            ->where('data.schema.mcp_only_semantics.update_relation_arrays.empty_array', 'detach all related records for that field')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'references',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'references')
            ->where('data.schema.method', 'POST')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'address-areas',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'address-areas')
            ->where('data.schema.method', 'POST')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'not-a-resource',
            'operation' => 'create',
        ])
        ->assertHasErrors(['Resource not found.']);
});

it('previews admin person creation through the MCP write tool without persisting the record', function () {
    $countryId = ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'people',
            'validate_only' => true,
            'payload' => [
                'name' => 'Previewed Admin MCP Person',
                'gender' => 'male',
                'status' => 'verified',
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'people')
            ->where('data.preview.validate_only', true)
            ->where('data.preview.operation', 'create')
            ->where('data.preview.normalized_payload.address.country_id', $countryId)
            ->where('data.preview.current_record', null)
            ->etc());

    expect(Person::query()->where('name', 'Previewed Admin MCP Person')->exists())->toBeFalse();
});

it('previews admin person updates through the MCP write tool without persisting the record', function () {
    $countryId = ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Previewable Admin MCP Person',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'people',
            'record_key' => $person->getKey(),
            'validate_only' => true,
            'payload' => [
                'name' => 'Previewed Admin MCP Person Updated',
                'gender' => 'male',
                'status' => 'verified',
                'allow_public_event_submission' => true,
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.resource.key', 'people')
            ->where('data.preview.validate_only', true)
            ->where('data.preview.operation', 'update')
            ->where('data.preview.current_record.route_key', $person->getRouteKey())
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'people',
            'record_key' => $person->getKey(),
            'payload' => [
                'name' => 'Previewed Admin MCP Person Updated',
                'gender' => 'male',
                'status' => 'verified',
                'allow_public_event_submission' => true,
                'address' => [
                    'country_id' => $countryId,
                ],
                'clear_cover' => true,
            ],
        ])
        ->assertHasErrors(['Destructive media clear flags are not supported through MCP. Upload a replacement file or array when the schema advertises that media field.']);

    expect(Person::query()->findOrFail($person->getKey())->name)->toBe('Previewable Admin MCP Person');
});

it('returns remediation details for validate-only admin create validation failures', function () {
    $countryId = ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'people',
            'validate_only' => true,
            'payload' => [
                'name' => 'Remediation Preview Person',
            ],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.fix_plan', function ($fixPlan): bool {
                $keyedFixPlan = $fixPlan->keyBy('field');

                return $keyedFixPlan->get('gender') === [
                    'action' => 'set_field',
                    'field' => 'gender',
                    'value' => 'male',
                    'auto_apply_safe' => true,
                ] && $keyedFixPlan->get('status') === [
                    'action' => 'set_field',
                    'field' => 'status',
                    'value' => 'verified',
                    'auto_apply_safe' => true,
                ];
            })
            ->where('error.details.normalized_payload_preview.name', 'Remediation Preview Person')
            ->where('error.details.normalized_payload_preview.gender', 'male')
            ->where('error.details.remaining_blockers', function ($remainingBlockers): bool {
                $blockers = $remainingBlockers->keyBy('field');

                return $blockers->has('address')
                    && $blockers->has('address.country_id');
            })
            ->where('error.details.can_retry', false)
            ->etc());
});

it('returns retryable remediation details for validate-only admin update validation failures', function () {
    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Retryable Admin MCP Person',
        'gender' => 'male',
        'status' => 'verified',
    ]);
    $originalGender = $person->gender->value;
    $originalStatus = $person->status;

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'people',
            'record_key' => $person->getKey(),
            'validate_only' => true,
            'payload' => [
                'name' => 'Retryable Admin MCP Person Updated',
            ],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.fix_plan', function ($fixPlan) use ($originalGender, $originalStatus): bool {
                $keyedFixPlan = collect($fixPlan)->keyBy('field');

                return $keyedFixPlan->get('gender') === [
                    'action' => 'set_field',
                    'field' => 'gender',
                    'value' => $originalGender,
                    'auto_apply_safe' => true,
                ] && $keyedFixPlan->get('status') === [
                    'action' => 'set_field',
                    'field' => 'status',
                    'value' => $originalStatus,
                    'auto_apply_safe' => true,
                ];
            })
            ->where('error.details.normalized_payload_preview.name', 'Retryable Admin MCP Person Updated')
            ->where('error.details.normalized_payload_preview.gender', $originalGender)
            ->where('error.details.normalized_payload_preview.status', $originalStatus)
            ->has('error.details.remaining_blockers', 0)
            ->where('error.details.can_retry', true)
            ->etc());
});

it('registers admin write tools when the MCP actor is a normalized Passport user', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs(adminPassportUser($admin))
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'people',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertHasNoErrors();
});
