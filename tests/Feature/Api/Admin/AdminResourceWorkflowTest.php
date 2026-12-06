<?php

use AIArmada\CommerceSupport\Features\ReferenceData\Models\Currency;
use AIArmada\CommerceSupport\Features\Reporting\Api\ReportStatus;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\Moderation\Enums\ModerationActionType;
use App\Features\Contributions\Api\Enums\ContributionSubjectType;
use App\Features\Contributions\Enums\ContributionRequestStatus;
use App\Features\Contributions\Enums\ContributionRequestType;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\DonationChannels\Api\Enums\DonationChannelStatus;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Institutions\Models\Institution;
use App\Features\Moderation\Models\ModerationReview;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\References\Models\Reference;
use App\Features\Reports\Models\Report;
use App\Models\User;
use App\Platform\Language\Models\Language;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 3).'/Support/AdminApiFixtures.php';

beforeEach(function (): void {
    foreach (['parking', 'oku', 'women_section', 'ablution_area'] as $code) {
        FacilityType::factory()->create(['code' => $code, 'name' => Str::headline($code), 'is_active' => true]);
    }
});

it('lists related records for admin resource relations', function () {
    $admin = adminApiUser('super_admin');
    $relatedTitle = 'Nested Relation Event '.Str::ulid();
    $person = Person::factory()->create([
        'name' => 'Nested Relation Person',
    ]);
    $event = Event::factory()->create([
        'title' => $relatedTitle,
    ]);

    $event->persons()->attach($person);
    $personRouteKey = (string) $person->getRouteKey();

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/people/meta')
        ->assertOk()
        ->assertJson(fn ($json) => $json
            ->where('data.resource.api_routes.related_collection', '/api/v1/admin/people/record/relations/relation')
            ->where('data.resource.relations', fn ($relations): bool => collect($relations)->contains('events'))
            ->etc());

    $response = $this->getJson('/api/v1/admin/people/'.$personRouteKey.'/relations/events?search='.urlencode($relatedTitle))
        ->assertOk();

    $response
        ->assertJsonPath('data.0.route_key', $event->getRouteKey())
        ->assertJsonPath('data.0.title', $relatedTitle)
        ->assertJsonPath('meta.resource.key', 'people')
        ->assertJsonPath('meta.parent_record.route_key', $personRouteKey)
        ->assertJsonPath('meta.relation.name', 'events')
        ->assertJsonPath('meta.relation.related_resource.key', 'events');
});

it('exposes event moderation schema and can request changes through the admin workflow endpoints', function () {
    $admin = adminApiUser('super_admin');
    $event = Event::factory()->create([
        'status' => 'pending',
    ]);

    Sanctum::actingAs($admin);

    $schemaResponse = $this->getJson('/api/v1/admin/events/'.$event->getRouteKey().'/moderation-schema')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'events')
        ->assertJsonPath('data.record.route_key', $event->getRouteKey())
        ->assertJsonPath('data.schema.action', 'moderate_event')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/events/'.$event->getRouteKey().'/moderate');

    $actionField = collect($schemaResponse->json('data.schema.fields'))->firstWhere('name', 'action');

    expect($actionField['allowed_values'] ?? [])
        ->toContain('approve', 'request_changes', 'reject', 'cancel')
        ->not->toContain('reconsider', 'remoderate', 'revert_to_draft');

    $this->postJson('/api/v1/admin/events/'.$event->getRouteKey().'/moderate', [
        'action' => 'request_changes',
        'reason_code' => 'incomplete_info',
        'note' => 'Please add venue details before approval.',
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.status', 'needs_changes');

    $event->refresh();

    expect((string) $event->status)->toBe('needs_changes');

    $review = OwnerContext::withOwner(null, fn () => ModerationReview::query()
        ->where('actionable_type', (new Event)->getMorphClass())
        ->where('actionable_id', $event->getKey())
        ->latest()
        ->first());

    expect($review?->type)->toBe(ModerationActionType::ChangesRequested)
        ->and($review?->reason)->toBe('incomplete_info');
});

it('exposes contribution request review schema and can approve requests through the admin workflow endpoints', function () {
    $admin = adminApiUser('moderator');
    $institution = Institution::factory()->create([
        'description' => 'Before review',
        'status' => 'verified',
    ]);
    $request = ContributionRequest::factory()->create([
        'type' => ContributionRequestType::Update,
        'subject_type' => ContributionSubjectType::Institution,
        'entity_type' => $institution->getMorphClass(),
        'entity_id' => $institution->getKey(),
        'status' => ContributionRequestStatus::Pending,
        'proposed_data' => [
            'description' => 'After review',
        ],
        'original_data' => [
            'description' => 'Before review',
        ],
    ]);

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/contribution-requests/'.$request->getRouteKey().'/review-schema')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'contribution-requests')
        ->assertJsonPath('data.record.route_key', $request->getRouteKey())
        ->assertJsonPath('data.schema.action', 'review_contribution_request')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/contribution-requests/'.$request->getRouteKey().'/review')
        ->assertJsonPath('data.schema.conditional_rules.0.field', 'reason_code');

    $this->postJson('/api/v1/admin/contribution-requests/'.$request->getRouteKey().'/review', [
        'action' => 'approve',
        'reviewer_note' => 'Looks accurate.',
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.status', 'approved')
        ->assertJsonPath('data.record.attributes.reviewer_note', 'Looks accurate.');

    expect($request->fresh()?->status)->toBe(ContributionRequestStatus::Approved)
        ->and($request->fresh()?->reviewer_id)->toBe($admin->getKey())
        ->and($request->fresh()?->reviewer_note)->toBe('Looks accurate.')
        ->and($institution->fresh()?->description)->toBe('After review');
});

it('exposes report triage schema and can resolve reports through the admin workflow endpoints', function () {
    $admin = adminApiUser('moderator');
    $reporter = User::factory()->create();
    $report = Report::factory()->create([
        'reporter_id' => $reporter->getKey(),
        'status' => 'open',
        'reviewed_by_id' => null,
        'resolution' => null,
    ]);

    Sanctum::actingAs($admin);

    $schemaResponse = $this->getJson('/api/v1/admin/reports/'.$report->getRouteKey().'/triage-schema')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'reports')
        ->assertJsonPath('data.record.route_key', $report->getRouteKey())
        ->assertJsonPath('data.schema.action', 'triage_report')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/reports/'.$report->getRouteKey().'/triage');

    $actionField = collect($schemaResponse->json('data.schema.fields'))->firstWhere('name', 'action');

    expect($actionField['allowed_values'] ?? [])
        ->toContain('triage', 'resolve', 'dismiss')
        ->not->toContain('reopen');

    $this->postJson('/api/v1/admin/reports/'.$report->getRouteKey().'/triage', [
        'action' => 'resolve',
        'resolution_note' => 'Handled through the admin API.',
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.status', 'resolved')
        ->assertJsonPath('data.record.attributes.resolution', 'Handled through the admin API.');

    $report->refresh();

    expect($report->status)->toBe(ReportStatus::Resolved)
        ->and($report->reviewed_by_id)->toBe($admin->getKey())
        ->and($report->resolution)->toBe('Handled through the admin API.');
});

it('exposes report write schema and can create and update reports through the api', function () {
    $admin = adminApiUser('moderator');
    $reporter = User::factory()->create();
    $event = Event::factory()->create();
    $reference = Reference::factory()->verified()->create();

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/reports/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'reports')
        ->assertJsonPath('data.schema.resource_key', 'reports')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/reports')
        ->json('data.schema');

    expect(collect($schema['fields'] ?? [])->pluck('name')->all())
        ->toContain('reportable_type', 'reportable_id', 'report_type', 'status', 'reporter_id', 'reviewed_by_id', 'resolution', 'evidence', 'clear_evidence');

    $createResponse = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/admin/reports', [
        'reportable_type' => 'event',
        'reportable_id' => (string) $event->getKey(),
        'report_type' => 'wrong_info',
        'message' => 'Created through admin API.',
        'status' => 'open',
        'reporter_id' => (string) $reporter->getKey(),
        'evidence' => [
            fakeGeneratedImageUpload('admin-api-report-evidence.png', 128, 128),
        ],
    ])->assertCreated();

    $reportRouteKey = (string) $createResponse->json('data.record.route_key');
    $report = Report::query()->with(['reportable', 'reporter', 'reviewedBy', 'media'])->findOrFail($reportRouteKey);

    expect($report->reportable_type)->toBe('event')
        ->and($report->reportable_id)->toBe($event->getKey())
        ->and($report->report_type)->toBe('wrong_info')
        ->and($report->status)->toBe(ReportStatus::Open)
        ->and($report->reporter_id)->toBe($reporter->getKey())
        ->and($report->reviewed_by_id)->toBeNull()
        ->and($report->getMedia('evidence'))->toHaveCount(1);

    $this->getJson('/api/v1/admin/reports/schema?operation=update&recordKey='.$reportRouteKey)
        ->assertOk()
        ->assertJsonPath('data.schema.method', 'PUT')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/reports/'.$reportRouteKey)
        ->assertJsonPath('data.schema.defaults.reportable_type', 'event')
        ->assertJsonPath('data.schema.defaults.reportable_id', (string) $event->getKey())
        ->assertJsonPath('data.schema.defaults.clear_evidence', false);

    $this->putJson('/api/v1/admin/reports/'.$reportRouteKey, [
        'reportable_type' => 'reference',
        'reportable_id' => (string) $reference->getKey(),
        'report_type' => 'fake_reference',
        'message' => 'Updated through admin API.',
        'status' => 'resolved',
        'reporter_id' => (string) $reporter->getKey(),
        'reviewed_by_id' => (string) $admin->getKey(),
        'resolution' => 'Resolved through admin API.',
        'clear_evidence' => true,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.reportable_type', 'reference')
        ->assertJsonPath('data.record.attributes.report_type', 'fake_reference')
        ->assertJsonPath('data.record.attributes.status', 'resolved')
        ->assertJsonPath('data.record.attributes.resolution', 'Resolved through admin API.');

    $report->refresh();

    expect($report->reportable_type)->toBe('reference')
        ->and($report->reportable_id)->toBe($reference->getKey())
        ->and($report->report_type)->toBe('fake_reference')
        ->and($report->status)->toBe(ReportStatus::Resolved)
        ->and($report->reviewed_by_id)->toBe($admin->getKey())
        ->and($report->resolution)->toBe('Resolved through admin API.')
        ->and($report->getMedia('evidence'))->toBeEmpty();
});

it('surfaces report update semantics through the admin api schema', function () {
    $admin = adminApiUser('moderator');
    $report = Report::factory()->create([
        'status' => 'open',
    ]);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/reports/schema?operation=update&recordKey='.$report->getRouteKey())
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('reportable_type'), 'paired_with'))->toBe('reportable_id')
        ->and(data_get($fields->get('report_type'), 'allowed_values_resolved_from'))->toBe('reportable_type')
        ->and(data_get($fields->get('message'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('reporter_id'), 'relation'))->toBe('users')
        ->and(data_get($fields->get('reviewed_by_id'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('resolution'), 'normalization.empty_string_at_mutation_layer'))->toBe('null')
        ->and(data_get($fields->get('evidence'), 'collection_semantics.explicit_null'))->toBe('preserve_existing_collection')
        ->and(data_get($fields->get('evidence'), 'collection_semantics.empty_array'))->toBe('clear_collection')
        ->and(data_get($fields->get('evidence'), 'raw_http_clear_flag'))->toBe('clear_evidence');
});

it('clears report optional scalars and evidence through the admin api', function () {
    $admin = adminApiUser('moderator');
    $reporter = User::factory()->create();
    $handler = User::factory()->create();
    $event = Event::factory()->create();

    Sanctum::actingAs($admin);

    $createResponse = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/admin/reports', [
        'reportable_type' => 'event',
        'reportable_id' => (string) $event->getKey(),
        'report_type' => 'wrong_info',
        'message' => 'Existing report description.',
        'status' => 'open',
        'reporter_id' => (string) $reporter->getKey(),
        'reviewed_by_id' => (string) $handler->getKey(),
        'resolution' => 'Existing resolution note.',
        'evidence' => [
            fakeGeneratedImageUpload('admin-api-report-evidence-reset.png', 128, 128),
        ],
    ])->assertCreated();

    $reportRouteKey = (string) $createResponse->json('data.record.route_key');
    $report = Report::query()->findOrFail($reportRouteKey);

    $this->putJson('/api/v1/admin/reports/'.$reportRouteKey, [
        'reportable_type' => 'event',
        'reportable_id' => (string) $event->getKey(),
        'report_type' => 'wrong_info',
        'message' => '',
        'status' => 'open',
        'reporter_id' => null,
        'reviewed_by_id' => null,
        'resolution' => '',
        'evidence' => [],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.message', null)
        ->assertJsonPath('data.record.attributes.reporter_id', null)
        ->assertJsonPath('data.record.attributes.reviewed_by_id', null)
        ->assertJsonPath('data.record.attributes.resolution', null);

    $report->refresh();

    expect($report->message)->toBeNull()
        ->and($report->reporter_id)->toBeNull()
        ->and($report->reviewed_by_id)->toBeNull()
        ->and($report->resolution)->toBeNull()
        ->and($report->getMedia('evidence'))->toBeEmpty();
});

it('exposes inspiration write schema and can create and update inspirations through the api', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/inspirations/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'inspirations')
        ->assertJsonPath('data.schema.resource_key', 'inspirations')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/inspirations')
        ->json('data.schema');

    expect(collect($schema['fields'] ?? [])->pluck('name')->all())
        ->toContain('category', 'locale', 'title', 'content', 'source', 'main', 'clear_main');

    $createResponse = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/admin/inspirations', [
        'category' => 'quran_quote',
        'locale' => 'ms',
        'title' => 'Admin API Inspiration',
        'content' => 'Admin API inspiration content.',
        'source' => 'Admin API Source',
        'status' => 'active',
        'main' => fakeGeneratedImageUpload('admin-api-inspiration-main.png', 1280, 720),
    ])->assertCreated();

    $inspirationRouteKey = (string) $createResponse->json('data.record.route_key');
    $inspiration = Inspiration::query()->findOrFail($inspirationRouteKey);

    expect($inspiration->getRawOriginal('category'))->toBe('quran_quote')
        ->and($inspiration->locale)->toBe('ms')
        ->and($inspiration->title)->toBe('Admin API Inspiration')
        ->and((string) $inspiration->status)->toBe('active')
        ->and($inspiration->getMedia('main'))->toHaveCount(1);

    $this->putJson('/api/v1/admin/inspirations/'.$inspirationRouteKey, [
        'category' => 'hadith_quote',
        'locale' => 'en',
        'title' => 'Admin API Inspiration Updated',
        'content' => [
            'type' => 'doc',
            'content' => [[
                'type' => 'paragraph',
                'content' => [[
                    'type' => 'text',
                    'text' => 'Updated inspiration content.',
                ]],
            ]],
        ],
        'source' => 'Updated API Source',
        'status' => 'inactive',
        'clear_main' => true,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.category', 'hadith_quote')
        ->assertJsonPath('data.record.attributes.locale', 'en')
        ->assertJsonPath('data.record.attributes.title', 'Admin API Inspiration Updated')
        ->assertJsonPath('data.record.attributes.status', 'inactive');

    $inspiration->refresh();

    expect($inspiration->getRawOriginal('category'))->toBe('hadith_quote')
        ->and($inspiration->locale)->toBe('en')
        ->and($inspiration->title)->toBe('Admin API Inspiration Updated')
        ->and($inspiration->source)->toBe('Updated API Source')
        ->and((string) $inspiration->status)->toBe('inactive')
        ->and($inspiration->getMedia('main'))->toBeEmpty();
});

it('surfaces inspiration update semantics through the admin api schema', function () {
    $admin = adminApiUser('super_admin');
    $inspiration = Inspiration::factory()->create([
        'source' => 'Schema Source',
    ]);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/inspirations/schema?operation=update&recordKey='.$inspiration->getRouteKey())
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('content'), 'input_normalization.kind'))->toBe('rich_text_document')
        ->and(data_get($fields->get('content'), 'input_normalization.accepts_plain_string'))->toBeTrue()
        ->and(data_get($fields->get('source'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('main'), 'mutation_semantics'))->toBe('replace_single_media_collection')
        ->and(data_get($fields->get('main'), 'clear_semantics.explicit_null'))->toBe('preserve_existing_collection')
        ->and(data_get($fields->get('main'), 'raw_http_clear_flag'))->toBe('clear_main');
});

it('clears inspiration source while preserving existing main media through the admin api', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $createResponse = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/admin/inspirations', [
        'category' => 'quran_quote',
        'locale' => 'ms',
        'title' => 'Admin API Inspiration Preserve Main',
        'content' => 'Original inspiration content.',
        'source' => 'Original inspiration source.',
        'status' => 'active',
        'main' => fakeGeneratedImageUpload('admin-api-inspiration-preserve-main.png', 1280, 720),
    ])->assertCreated();

    $inspirationRouteKey = (string) $createResponse->json('data.record.route_key');
    $inspiration = Inspiration::query()->findOrFail($inspirationRouteKey);

    $this->putJson('/api/v1/admin/inspirations/'.$inspirationRouteKey, [
        'category' => 'quran_quote',
        'locale' => 'ms',
        'title' => 'Admin API Inspiration Preserve Main',
        'content' => 'Updated inspiration content.',
        'source' => '',
        'status' => 'active',
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.source', null);

    $inspiration->refresh();

    expect($inspiration->source)->toBeNull()
        ->and($inspiration->getMedia('main'))->toHaveCount(1);
});

it('exposes series write schema and can create and update series through the api', function () {
    $admin = adminApiUser('super_admin');
    $suffix = Str::lower((string) Str::ulid());

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/series/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'series')
        ->assertJsonPath('data.schema.resource_key', 'series')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/series')
        ->json('data.schema');

    expect(collect($schema['fields'] ?? [])->pluck('name')->all())
        ->toContain('title', 'slug', 'description', 'visibility', 'languages', 'cover', 'gallery');

    $createResponse = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/admin/series', [
        'title' => 'Admin API Series '.$suffix,
        'slug' => 'admin-api-series-'.$suffix,
        'description' => 'Series created through the admin API.',
        'visibility' => 'public',
        'status' => 'active',
        'cover' => fakeGeneratedImageUpload('series-cover.png', 1280, 720),
        'gallery' => [
            fakeGeneratedImageUpload('series-gallery.png', 1280, 720),
        ],
    ])->assertCreated();

    $seriesRouteKey = (string) $createResponse->json('data.record.route_key');
    $series = Series::query()->findOrFail($seriesRouteKey);

    expect($series->title)->toBe('Admin API Series '.$suffix)
        ->and($series->slug)->toBe('admin-api-series-'.$suffix)
        ->and($series->getMedia('cover'))->toHaveCount(1)
        ->and($series->getMedia('gallery'))->toHaveCount(1);

    $this->putJson('/api/v1/admin/series/'.$seriesRouteKey, [
        'title' => 'Admin API Series Updated '.$suffix,
        'slug' => 'admin-api-series-updated-'.$suffix,
        'description' => 'Series updated through the admin API.',
        'visibility' => 'private',
        'status' => 'inactive',
        'languages' => [],
        'clear_cover' => true,
        'clear_gallery' => true,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.title', 'Admin API Series Updated '.$suffix)
        ->assertJsonPath('data.record.attributes.slug', 'admin-api-series-updated-'.$suffix)
        ->assertJsonPath('data.record.attributes.visibility', 'private')
        ->assertJsonPath('data.record.attributes.status', 'inactive');

    $series->refresh();

    expect($series->title)->toBe('Admin API Series Updated '.$suffix)
        ->and($series->slug)->toBe('admin-api-series-updated-'.$suffix)
        ->and($series->visibility)->toBe('private')
        ->and((string) $series->status)->toBe('inactive')
        ->and($series->getMedia('cover'))->toBeEmpty()
        ->and($series->getMedia('gallery'))->toBeEmpty();
});

it('surfaces series update semantics through the admin api schema', function () {
    $admin = adminApiUser('super_admin');
    $series = Series::factory()->create([
        'description' => 'Series schema surface',
    ]);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/series/schema?operation=update&recordKey='.$series->getKey())
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('title'), 'required'))->toBeTrue()
        ->and(data_get($fields->get('slug'), 'uniqueness_scope'))->toBe('series.slug')
        ->and(data_get($fields->get('description'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('languages'), 'relation'))->toBe('languages')
        ->and(data_get($fields->get('languages'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('languages'), 'collection_semantics.submitted_array'))->toBe('replace_relation_sync');
});

it('clears series description and languages through the admin api', function () {
    $languageMalay = Language::where('code', 'ms')->first() ?? Language::query()->create([
        'code' => 'ms',
        'name' => 'Malay',
        'native' => 'Bahasa Melayu',
        'dir' => 'ltr',
    ]);

    $admin = adminApiUser('super_admin');
    $series = Series::factory()->create([
        'description' => 'Series with languages',
        'visibility' => 'public',
    ]);
    $series->languages()->sync([$languageMalay->id]);

    Sanctum::actingAs($admin);

    $this->putJson('/api/v1/admin/series/'.$series->getRouteKey(), [
        'title' => $series->title,
        'slug' => $series->slug,
        'visibility' => 'public',
        'description' => '',
        'languages' => null,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.description', null);

    $series->refresh()->load('languages');

    expect($series->description)->toBeNull()
        ->and($series->languages)->toBeEmpty();
});

it('exposes space write schema and can create and update spaces through the api', function () {
    $admin = adminApiUser('super_admin');
    $suffix = Str::lower((string) Str::ulid());
    $firstInstitution = Institution::factory()->create();
    $secondInstitution = Institution::factory()->create();

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/spaces/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'spaces')
        ->assertJsonPath('data.schema.resource_key', 'spaces')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.content_type', 'application/json')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/spaces')
        ->json('data.schema');

    expect(collect($schema['fields'] ?? [])->pluck('name')->all())
        ->toContain('name', 'slug', 'capacity', 'status', 'institutions');

    $createResponse = $this->postJson('/api/v1/admin/spaces', [
        'name' => 'Admin API Space '.$suffix,
        'slug' => 'admin-api-space-'.$suffix,
        'capacity' => 80,
        'status' => 'active',
        'institutions' => [(string) $firstInstitution->getKey()],
    ])->assertCreated();

    $spaceRouteKey = (string) $createResponse->json('data.record.route_key');
    $space = Space::query()->findOrFail($spaceRouteKey);

    expect($space->name)->toBe('Admin API Space '.$suffix)
        ->and($space->slug)->toBe('admin-api-space-'.$suffix)
        ->and($space->capacity)->toBe(80)
        ->and($space->institutions()->pluck('institutions.id')->all())->toContain($firstInstitution->getKey());

    $this->putJson('/api/v1/admin/spaces/'.$spaceRouteKey, [
        'name' => 'Admin API Space Updated '.$suffix,
        'slug' => 'admin-api-space-updated-'.$suffix,
        'capacity' => 120,
        'status' => 'inactive',
        'institutions' => [(string) $secondInstitution->getKey()],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Space Updated '.$suffix)
        ->assertJsonPath('data.record.attributes.slug', 'admin-api-space-updated-'.$suffix)
        ->assertJsonPath('data.record.attributes.capacity', 120)
        ->assertJsonPath('data.record.attributes.status', 'inactive');

    $space->refresh();

    expect($space->name)->toBe('Admin API Space Updated '.$suffix)
        ->and($space->slug)->toBe('admin-api-space-updated-'.$suffix)
        ->and($space->capacity)->toBe(120)
        ->and((string) $space->status)->toBe('inactive')
        ->and($space->institutions()->pluck('institutions.id')->all())->toContain($secondInstitution->getKey())
        ->and($space->institutions()->pluck('institutions.id')->all())->not->toContain($firstInstitution->getKey());
});

it('surfaces space update semantics through the admin api schema', function () {
    $admin = adminApiUser('super_admin');
    $space = Space::factory()->create([
        'slug' => 'admin-api-space-schema-'.Str::lower((string) Str::ulid()),
        'capacity' => 40,
    ]);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/spaces/schema?operation=update&recordKey='.$space->getKey())
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('slug'), 'uniqueness_scope'))->toBe('venue_spaces.slug:venue_id')
        ->and(data_get($fields->get('capacity'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('capacity'), 'normalization.empty_string_at_mutation_layer'))->toBe('null')
        ->and(data_get($fields->get('institutions'), 'relation'))->toBe('institutions')
        ->and(data_get($fields->get('institutions'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('institutions'), 'collection_semantics.submitted_array'))->toBe('replace_relation_sync')
        ->and(data_get($fields->get('institution_space_overrides'), 'clear_semantics.omitted'))->toBe('preserve_existing')
        ->and(data_get($fields->get('institution_space_overrides'), 'clear_semantics.empty_array'))->toBe('clear_all_overrides');
});

it('clears space capacity and institutions through the admin api', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();
    $space = Space::factory()->create([
        'slug' => 'admin-api-space-clear-'.Str::lower((string) Str::ulid()),
        'capacity' => 80,
    ]);
    $space->institutions()->attach($institution);

    Sanctum::actingAs($admin);

    $this->putJson('/api/v1/admin/spaces/'.$space->getRouteKey(), [
        'name' => $space->name,
        'slug' => $space->slug,
        'capacity' => null,
        'institutions' => null,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.capacity', null);

    $space->refresh()->load('institutions');

    expect($space->capacity)->toBeNull()
        ->and($space->institutions)->toBeEmpty();
});

it('clears space institution capacity overrides through the admin api without unlinking institutions', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();
    $space = Space::factory()->create([
        'slug' => 'admin-api-space-override-clear-'.Str::lower((string) Str::ulid()),
        'capacity' => 300,
    ]);
    $space->institutions()->attach($institution, ['capacity' => 120]);

    Sanctum::actingAs($admin);

    $this->putJson('/api/v1/admin/spaces/'.$space->getRouteKey(), [
        'name' => $space->name,
        'slug' => $space->slug,
    ])->assertOk();

    $space->refresh()->load('institutions');

    expect($space->institutions->firstOrFail()->pivot->capacity)->toBe(120);

    $this->putJson('/api/v1/admin/spaces/'.$space->getRouteKey(), [
        'name' => $space->name,
        'slug' => $space->slug,
        'institution_space_overrides' => [],
    ])->assertOk();

    $space->refresh()->load('institutions');

    expect($space->institutions)->toHaveCount(1)
        ->and($space->institutions->first()->getKey())->toBe($institution->getKey())
        ->and($space->institutions->first()->pivot->capacity)->toBeNull();
});

it('exposes donation channel write schema and can create and update donation channels through the api', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();

    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar']);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/donation-channels/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'donation-channels')
        ->assertJsonPath('data.schema.resource_key', 'donation-channels')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/donation-channels')
        ->json('data.schema');

    expect(collect($schema['fields'] ?? [])->pluck('name')->all())
        ->toContain('donatable_type', 'donatable_id', 'recipient', 'method', 'currency', 'iban', 'swift_bic', 'routing_code', 'status', 'qr', 'clear_qr');

    $statusField = collect($schema['fields'] ?? [])->firstWhere('name', 'status');

    expect(data_get($statusField, 'allowed_values'))->toBe(['pending', 'verified', 'rejected', 'inactive'])
        ->and(data_get($schema, 'defaults.status'))->toBe('pending');

    $this->postJson('/api/v1/admin/donation-channels', [
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Rejected Status',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '123456789012',
        'status' => 'unverified',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    $createResponse = $this->withHeaders(['Accept' => 'application/json'])->post('/api/v1/admin/donation-channels', [
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'label' => 'Tabung Jumaat API',
        'recipient' => 'Masjid API',
        'method' => 'bank_account',
        'currency' => 'usd',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '123456789012',
        'iban' => 'GB82WEST12345698765432',
        'swift_bic' => 'WESTGB2L',
        'status' => 'verified',
        'is_default' => true,
        'qr' => fakeGeneratedImageUpload('admin-api-donation-channel-qr.png', 640, 640),
    ])->assertCreated();

    $donationChannelRouteKey = (string) $createResponse->json('data.record.route_key');
    $donationChannel = DonationChannel::query()->findOrFail($donationChannelRouteKey);

    expect($donationChannel->donatable_type)->toBe('institution')
        ->and($donationChannel->donatable_id)->toBe($institution->getKey())
        ->and($donationChannel->label)->toBe('Tabung Jumaat API')
        ->and($donationChannel->recipient)->toBe('Masjid API')
        ->and($donationChannel->method)->toBe('bank_account')
        ->and($donationChannel->currency)->toBe('USD')
        ->and($donationChannel->bank_code)->toBe('MB2U0227')
        ->and($donationChannel->bank_name)->toBe('Malayan Banking Berhad')
        ->and($donationChannel->account_number)->toBe('123456789012')
        ->and($donationChannel->iban)->toBe('GB82WEST12345698765432')
        ->and($donationChannel->swift_bic)->toBe('WESTGB2L')
        ->and($donationChannel->duitnow_type)->toBeNull()
        ->and($donationChannel->ewallet_provider)->toBeNull()
        ->and($donationChannel->is_default)->toBeTrue()
        ->and($donationChannel->getMedia('qr'))->toHaveCount(1);

    $this->getJson('/api/v1/admin/donation-channels/schema?operation=update&recordKey='.$donationChannelRouteKey)
        ->assertOk()
        ->assertJsonPath('data.schema.method', 'PUT')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/donation-channels/'.$donationChannelRouteKey)
        ->assertJsonPath('data.schema.defaults.donatable_type', 'institution')
        ->assertJsonPath('data.schema.defaults.donatable_id', (string) $institution->getKey())
        ->assertJsonPath('data.schema.defaults.clear_qr', false);

    $this->putJson('/api/v1/admin/donation-channels/'.$donationChannelRouteKey, [
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'label' => 'Tabung Jumaat API Updated',
        'recipient' => 'Masjid API Updated',
        'method' => 'ewallet',
        'ewallet_provider' => 'tng',
        'ewallet_handle' => '60123456789',
        'ewallet_qr_payload' => 'duitnow://payment/ilmu360',
        'status' => 'inactive',
        'is_default' => false,
        'clear_qr' => true,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.label', 'Tabung Jumaat API Updated')
        ->assertJsonPath('data.record.attributes.method', 'ewallet')
        ->assertJsonPath('data.record.attributes.status', 'inactive');

    $donationChannel->refresh();

    expect($donationChannel->label)->toBe('Tabung Jumaat API Updated')
        ->and($donationChannel->recipient)->toBe('Masjid API Updated')
        ->and($donationChannel->method)->toBe('ewallet')
        ->and($donationChannel->bank_code)->toBeNull()
        ->and($donationChannel->bank_name)->toBeNull()
        ->and($donationChannel->account_number)->toBeNull()
        ->and($donationChannel->ewallet_provider)->toBe('tng')
        ->and($donationChannel->ewallet_handle)->toBe('60123456789')
        ->and($donationChannel->ewallet_qr_payload)->toBe('duitnow://payment/ilmu360')
        ->and($donationChannel->status)->toBe(DonationChannelStatus::Inactive)
        ->and($donationChannel->is_default)->toBeFalse()
        ->and($donationChannel->getMedia('qr'))->toBeEmpty();
});

it('surfaces donation channel update semantics through the admin api schema', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();
    $donationChannel = DonationChannel::factory()->create([
        'donatable_type' => (string) (new Institution)->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Schema Donation Channel',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '1234567890',
        'status' => 'verified',
    ]);

    Sanctum::actingAs($admin);

    $schema = $this->getJson('/api/v1/admin/donation-channels/schema?operation=update&recordKey='.$donationChannel->getKey())
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('donatable_type'), 'mutation_semantics'))->toBe('replace_scalar_with_canonical_owner_type')
        ->and(data_get($fields->get('method'), 'mutation_semantics'))->toBe('replace_scalar_with_method_partition_reset')
        ->and(data_get($fields->get('method'), 'switch_clears_fields.duitnow'))->toContain('bank_name', 'account_number')
        ->and(data_get($fields->get('label'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and($fields->has('reference_note'))->toBeFalse();
});

it('uses canonical donation channel owner types and clears method-specific strings through the admin api', function () {
    $admin = adminApiUser('super_admin');
    $institution = Institution::factory()->create();

    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/donation-channels', [
        'donatable_type' => 'institution',
        'donatable_id' => (string) $institution->getKey(),
        'label' => 'Canonical Donation Channel',
        'recipient' => 'Canonical Recipient',
        'method' => 'bank_account',
        'bank_code' => 'MB2U0227',
        'bank_name' => 'Malayan Banking Berhad',
        'account_number' => '1234567890',
        'status' => 'verified',
    ])->assertCreated();

    $donationChannelRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->putJson('/api/v1/admin/donation-channels/'.$donationChannelRouteKey, [
        'donatable_type' => (string) (new Institution)->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'label' => '',
        'recipient' => 'Alias Recipient',
        'method' => 'duitnow',
        'duitnow_type' => 'mobile',
        'duitnow_value' => '60112233445',
        'status' => 'verified',
        'is_default' => false,
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.label', null)
        ->assertJsonPath('data.record.attributes.method', 'duitnow');

    $donationChannel = DonationChannel::query()->findOrFail($donationChannelRouteKey);

    expect($donationChannel->donatable_type)->toBe((string) (new Institution)->getMorphClass())
        ->and($donationChannel->label)->toBeNull()
        ->and($donationChannel->bank_code)->toBeNull()
        ->and($donationChannel->bank_name)->toBeNull()
        ->and($donationChannel->account_number)->toBeNull()
        ->and($donationChannel->duitnow_type)->toBe('mobile')
        ->and($donationChannel->duitnow_value)->toBe('60112233445');
});
