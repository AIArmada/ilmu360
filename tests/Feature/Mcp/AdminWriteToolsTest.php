<?php

use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminCreateEventTool;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminGetEventModerationSchemaTool;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminSearchEventsTool;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Api\Enums\InstitutionStatus;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Platform\Mcp\Servers\AdminServer;
use App\Platform\Mcp\Tools\Admin\AdminCreateRecordTool;
use App\Platform\Mcp\Tools\Admin\AdminGetWriteSchemaTool;
use App\Platform\Mcp\Tools\Admin\AdminUpdateRecordTool;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Carbon;

require_once dirname(__DIR__, 2). '/Support/AdminServerFixtures.php';

it('creates and updates persons through MCP write tools', function () {
    $countryId = ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'people',
            'payload' => [
                'name' => 'Admin MCP Created Person',
                'gender' => 'male',
                'status' => 'verified',
                'avatar' => adminMcpImageDescriptor('admin-mcp-avatar'),
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertOk();

    $person = Person::query()->where('name', 'Admin MCP Created Person')->firstOrFail();
    $personId = (string) $person->getKey();

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'people',
            'operation' => 'update',
            'record_key' => $personId,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'people')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('address'), 'required') === false
                    && data_get($fieldMap->get('address'), 'clear_semantics.empty_object') === 'invalid_without_country'
                    && data_get($fieldMap->get('address.country_id'), 'required_when_parent_present_on_update') === true
                    && data_get($fieldMap->get('language_ids'), 'collection_semantics.submitted_array') === 'replace_relation_sync'
                    && data_get($fieldMap->get('contactMethods'), 'collection_semantics.explicit_null') === 'clear_collection'
                    && in_array('x', data_get($fieldMap->get('social_media'), 'input_normalization.handle_platforms', []), true)
                    && data_get($fieldMap->get('social_media'), 'input_normalization.platform_aliases') === null
                    && data_get($fieldMap->get('name'), 'required') === true
                    && data_get($fieldMap->get('gender'), 'allowed_values') !== null;
            })
            ->etc());

    expect($person->name)->toBe('Admin MCP Created Person')
        ->and($person->status)->toBe('verified')
        ->and($person->allow_public_event_submission)->toBeTrue()
        ->and($person->getMedia('avatar'))->toHaveCount(1)
        ->and($person->getFirstMedia('avatar')?->file_name)->toEndWith('.png');

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'people',
            'record_key' => $personId,
            'payload' => [
                'name' => 'Admin MCP Updated Person',
                'gender' => 'male',
                'status' => 'verified',
                'allow_public_event_submission' => true,
                'gallery' => [
                    adminMcpImageDescriptor('admin-mcp-gallery'),
                ],
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.name', 'Admin MCP Updated Person')
            ->etc());

    expect($person->fresh()?->getMedia('gallery'))->toHaveCount(1);
});

it('requires an explicit person country when the address is mutated through admin MCP write tools', function () {
    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $person = Person::factory()->create([
        'name' => 'Admin MCP Person Address Guard',
        'gender' => 'male',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'people',
            'record_key' => (string) $person->getKey(),
            'payload' => [
                'name' => 'Admin MCP Person Address Guard',
                'gender' => 'male',
                'status' => 'verified',
                'address' => [],
            ],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.errors', fn ($errors): bool => (collect($errors)->get('address.country_id')[0] ?? null) === 'The address country is required.')
            ->etc());
});

it('creates and updates institutions through MCP write tools', function () {
    $countryId = ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'institutions',
            'payload' => [
                'name' => 'Admin MCP Institution',
                'type' => 'masjid',
                'status' => 'verified',
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertOk();

    $institution = Institution::query()->where('name', 'Admin MCP Institution')->firstOrFail();
    $institutionId = (string) $institution->getKey();
    $originalAddress = $institution->fresh()?->primaryAddress();
    $originalLat = $originalAddress?->latitude;
    $originalLng = $originalAddress?->longitude;

    expect($institution->display_name)->toBe('Admin MCP Institution')
        ->and($institution->status)->toBe(InstitutionStatus::Verified)
        ->and($institution->allow_public_event_submission)->toBeTrue();

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'institutions',
            'operation' => 'update',
            'record_key' => $institutionId,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'institutions')
            ->where('data.schema.operation', 'update')
            ->where('data.schema.transport', 'mcp')
            ->where('data.schema.tool', 'admin-update-record')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');
                $contactItemFields = collect(data_get($fieldMap->get('contactMethods'), 'item_schema.fields', []))->keyBy('name');

                return data_get($fieldMap->get('address'), 'required') === false
                    && data_get($fieldMap->get('address.country_id'), 'required') === false
                    && data_get($fieldMap->get('names'), 'mutation_semantics') === 'replace_collection'
                    && data_get($fieldMap->get('contactMethods'), 'collection_semantics.explicit_null') === 'clear_collection'
                    && $contactItemFields->has('type')
                    && $contactItemFields->has('value')
                    && in_array('x', data_get($fieldMap->get('social_media'), 'input_normalization.handle_platforms', []), true)
                    && data_get($fieldMap->get('social_media'), 'input_normalization.platform_aliases') === null;
            })
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'institutions',
            'record_key' => $institutionId,
            'payload' => [
                'name' => 'Admin MCP Institution Updated',
                'type' => 'masjid',
                'status' => 'pending',
                'allow_public_event_submission' => true,
                'slug' => 'attempted-admin-institution-injection',
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.name', 'Admin MCP Institution Updated')
            ->etc());

    expect($institution->fresh()?->slug)->not->toBe('attempted-admin-institution-injection')
        ->and(abs(((float) $institution->fresh()?->primaryAddress()?->latitude) - (float) $originalLat))->toBeLessThan(0.000001)
        ->and(abs(((float) $institution->fresh()?->primaryAddress()?->longitude) - (float) $originalLng))->toBeLessThan(0.000001);
});

it('surfaces venue and reference update semantics through admin MCP write schemas', function () {
    $admin = adminMcpUser('super_admin');
    $venue = Venue::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'venues',
            'operation' => 'update',
            'record_key' => (string) $venue->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'venues')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('name'), 'required') === false
                    && data_get($fieldMap->get('address'), 'required') === false
                    && data_get($fieldMap->get('address'), 'clear_semantics.empty_object') === 'delete_existing_address'
                    && data_get($fieldMap->get('facilities'), 'input_normalization.kind') === 'facility_codes_to_relation'
                    && data_get($fieldMap->get('contactMethods'), 'collection_semantics.explicit_null') === 'clear_collection'
                    && in_array('x', data_get($fieldMap->get('social_media'), 'input_normalization.handle_platforms', []), true)
                    && data_get($fieldMap->get('social_media'), 'input_normalization.platform_aliases') === null;
            })
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'references',
            'operation' => 'update',
            'record_key' => (string) $reference->getRouteKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'references')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('author_ids'), 'collection_semantics.explicit_null') === 'clear_collection'
                    && data_get($fieldMap->get('author_ids'), 'collection_semantics.submitted_array') === 'replace_relation_sync'
                    && data_get($fieldMap->get('publication_year'), 'normalization.empty_string_at_mutation_layer') === 'null'
                    && data_get($fieldMap->get('social_media'), 'collection_semantics.submitted_array') === 'replace_collection'
                    && in_array('x', data_get($fieldMap->get('social_media'), 'input_normalization.handle_platforms', []), true)
                    && data_get($fieldMap->get('social_media'), 'input_normalization.platform_aliases') === null;
            })
            ->etc());
});

it('surfaces event series and donation channel update semantics through admin MCP write schemas', function () {
    $admin = adminMcpUser('super_admin');
    $event = Event::factory()->create([
        'status' => 'approved',
    ]);
    $series = Series::factory()->create([
        'description' => 'Series schema surface',
    ]);
    $institution = Institution::factory()->create();
    $donationChannel = DonationChannel::factory()->create([
        'donatable_type' => (string) (new Institution)->getMorphClass(),
        'donatable_id' => (string) $institution->getKey(),
        'recipient' => 'Schema Donation Channel',
        'method' => 'bank_account',
        'bank_code' => 'BCBB0235',
        'bank_name' => 'CIMB Bank Berhad',
        'account_number' => '1234567890',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'events',
            'operation' => 'update',
            'record_key' => (string) $event->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'events')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');
                $otherKeyPeopleFields = collect(data_get($fieldMap->get('other_key_people'), 'item_schema.fields', []))->keyBy('name');

                return data_get($fieldMap->get('title'), 'required') === false
                    && data_get($fieldMap->get('references'), 'collection_semantics.explicit_null') === 'clear_collection'
                    && data_get($fieldMap->get('persons'), 'collection_semantics.submitted_array') === 'replace_person_subset_and_rebuild_key_people'
                    && data_get($fieldMap->get('primary_organizer_id'), 'accepted_models') === [Institution::class, Person::class]
                    && data_get($fieldMap->get('registration_mode'), 'lock_behavior.when_event_has_registrations') === 'retain_current_value'
                    && $otherKeyPeopleFields->has('role_code')
                    && $otherKeyPeopleFields->has('display_name');
            })
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'series',
            'operation' => 'update',
            'record_key' => (string) $series->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'series')
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('slug'), 'uniqueness_scope') === 'series.slug'
                    && data_get($fieldMap->get('description'), 'clear_semantics.explicit_null') === 'clear_to_null'
                    && data_get($fieldMap->get('languages'), 'collection_semantics.submitted_array') === 'replace_relation_sync';
            })
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'donation-channels',
            'operation' => 'update',
            'record_key' => (string) $donationChannel->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.resource_key', 'donation-channels')
            ->where('data.schema.catalogs', fn ($catalogs): bool => collect($catalogs)->contains(
                fn ($catalog): bool => data_get($catalog, 'field') === 'bank_code'
                    && str_ends_with((string) data_get($catalog, 'endpoint'), '/donation-banks')
            ))
            ->where('data.schema.fields', function ($fields): bool {
                $fieldMap = collect($fields)->keyBy('name');

                return data_get($fieldMap->get('donatable_type'), 'mutation_semantics') === 'replace_scalar_with_canonical_owner_type'
                    && data_get($fieldMap->get('donatable_type'), 'accepted_aliases') === null
                    && data_get($fieldMap->get('bank_code'), 'canonical_bank_identifier') === true
                    && data_get($fieldMap->get('bank_name'), 'derived_from') === 'bank_code'
                    && data_get($fieldMap->get('routing_code'), 'supported_when') === 'owner_country_catalog_supports_routing_codes'
                    && data_get($fieldMap->get('method'), 'switch_clears_fields.ewallet') === ['bank_code', 'bank_name', 'account_number', 'iban', 'swift_bic', 'routing_code', 'duitnow_type', 'duitnow_value']
                    && data_get($fieldMap->get('label'), 'clear_semantics.explicit_null') === 'clear_to_null'
                    && ! $fieldMap->has('reference_note');
            })
            ->etc());
});

it('creates and updates events through MCP write tools', function () {
    $this->seed(EventRoleSeeder::class);

    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'slug' => 'masjid-tengku-ampuan-jemaah-bukit-jelutong-petaling-selangor-my',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminMcpEventTerm('domain', 'Admin MCP Domain');
    $disciplineTag = adminMcpEventTerm('discipline', 'Admin MCP Discipline');
    $sourceTag = adminMcpEventTerm('source', 'Admin MCP Source');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'payload' => adminMcpEventPayload([
                'institution' => $institution,
                'person' => $person,
                'reference' => $reference,
                'series' => $series,
                'domain_tag' => $domainTag,
                'discipline_tag' => $disciplineTag,
            ]),
        ])
        ->assertOk();

    $event = Event::query()->where('title', 'Admin MCP Event Created')->with(['references', 'series', 'classifications', 'keyPeople'])->firstOrFail();
    $eventId = (string) $event->getKey();
    $oldPath = route('events.show', $event, false);

    $trackedProperty = TrackedProperty::query()
        ->withoutOwnerScope()
        ->whereNull('owner_type')
        ->whereNull('owner_id')
        ->where('slug', (string) config('signals.integrations.browser.tracked_property.slug', 'ilmu360'))
        ->first();

    expect($trackedProperty)->not->toBeNull();

    SignalEvent::query()
        ->withoutOwnerScope()
        ->create([
            'tracked_property_id' => (string) $trackedProperty?->getKey(),
            'occurred_at' => now(),
            'event_name' => (string) config('signals.defaults.page_view_event_name', 'page_view'),
            'event_category' => 'page_view',
            'path' => $oldPath,
            'url' => url($oldPath),
            'currency' => 'MYR',
            'revenue_minor' => 0,
        ]);

    expect($event->live_url)->toBeNull()
        ->and($event->accessPolicy?->registration_required)->toBeTrue()
        ->and($event->references->pluck('id')->all())->toContain($reference->getKey())
        ->and($event->series->pluck('id')->all())->toContain($series->getKey())
        ->and($event->classifications->pluck('event_term_id')->all())->toContain($domainTag->getKey(), $disciplineTag->getKey())
        ->and($event->keyPeople)->toHaveCount(2);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateRecordTool::class, [
            'resource_key' => 'events',
            'record_key' => $eventId,
            'payload' => adminMcpEventPayload([
                'institution' => $institution,
                'person' => $person,
                'reference' => $reference,
                'series' => $series,
                'domain_tag' => $domainTag,
                'discipline_tag' => $disciplineTag,
            ], [
                'title' => 'Admin MCP Event Updated',
                'event_date' => '2026-06-10',
                'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
                'custom_time' => null,
                'live_url' => 'https://youtube.com/watch?v=admin-mcp-event-live',
                'primary_organizer_id' => $person->getKey(),
                'institution_id' => null,
                'references' => [],
                'series' => [],
                'domain_tags' => [],
                'discipline_tags' => [],
                'source_tags' => [(string) $sourceTag->getKey()],
                'persons' => [],
                'other_key_people' => [],
                'registration_required' => false,
            ]),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.title', 'Admin MCP Event Updated')
            ->where('data.record.attributes.live_url', 'https://youtube.com/watch?v=admin-mcp-event-live')
            ->etc());

    $event->refresh()->load(['references', 'series', 'classifications', 'keyPeople']);

    expect($event->title)->toBe('Admin MCP Event Updated')
        ->and($event->live_url)->toBe('https://youtube.com/watch?v=admin-mcp-event-live')
        ->and($event->accessPolicy?->registration_required)->toBeFalse()
        ->and($event->references)->toBeEmpty()
        ->and($event->series)->toBeEmpty()
        ->and($event->classifications->pluck('event_term_id')->all())->toContain($sourceTag->getKey())
        ->and($event->classifications->pluck('event_term_id')->all())->not->toContain($domainTag->getKey(), $disciplineTag->getKey())
        ->and($event->keyPeople)->toBeEmpty();

    $this->get($oldPath)
        ->assertRedirect(route('events.show', $event));
});

it('emulates production yasin create flow with validate-only then actual create', function () {
    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $arguments = [
        'title' => 'Majlis Bacaan Yasin',
        'description' => '<p></p>',
        'event_date' => '2026-05-07',
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'timezone' => 'Asia/Kuala_Lumpur',
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'children_allowed' => true,
        'is_muslim_only' => false,
        'event_category_ids' => [eventCategoryId('aktiviti_keagamaan')],
        'primary_organizer_key' => (string) $institution->slug,
        'institution_key' => (string) $institution->slug,
        'registration_required' => false,
        'status' => 'pending',
    ];

    AdminServer::actingAs($admin)
        ->tool(AdminCreateEventTool::class, [
            'validate_only' => true,
            'apply_defaults' => false,
            ...$arguments,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.preview.validate_only', true)
            ->where('data.preview.operation', 'create')
            ->where('data.preview.warnings', [])
            ->where('data.preview.normalized_payload.title', 'Majlis Bacaan Yasin')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateEventTool::class, [
            'validate_only' => false,
            'apply_defaults' => false,
            ...$arguments,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.title', 'Majlis Bacaan Yasin')
            ->where('data.record.attributes.starts_on_local_date', '2026-05-07')
            ->where('data.record.attributes.prayer_display_text', 'Selepas Maghrib')
            ->where('data.record.attributes.status', 'pending')
            ->etc());

    $createdEvent = Event::query()
        ->where('title', 'Majlis Bacaan Yasin')
        ->firstOrFail();

    AdminServer::actingAs($admin)
        ->tool(AdminGetEventModerationSchemaTool::class, [
            'record_key' => (string) $createdEvent->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.defaults.action', 'approve')
            ->where('data.schema.fields.0.allowed_values', ['approve', 'request_changes', 'reject', 'cancel'])
            ->etc());

    expect(
        (string) ($createdEvent->fresh()?->status)
    )->toBe('pending');
});

it('creates a tazkirah event with person_keys via admin-create-event', function () {
    $this->seed(EventRoleSeeder::class);

    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $person = Person::factory()->create([
        'status' => 'verified',
    ]);

    $reference = Reference::factory()->create([
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminCreateEventTool::class, [
            'title' => 'Tazkirah Test With Person',
            'description' => '<p>Test tazkirah</p>',
            'event_date' => '2026-06-15',
            'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
            'timezone' => 'Asia/Kuala_Lumpur',
            'event_format' => EventFormat::Physical->value,
            'visibility' => EventVisibility::Public->value,
            'gender' => EventGenderRestriction::All->value,
            'age_group' => [EventAgeGroup::AllAges->value],
            'children_allowed' => false,
            'is_muslim_only' => true,
            'event_category_ids' => [eventCategoryId('aktiviti_keagamaan')],
            'primary_organizer_key' => (string) $institution->slug,
            'institution_key' => (string) $institution->slug,
            'person_keys' => [(string) $person->slug],
            'reference_keys' => [(string) $reference->slug],
            'languages' => [languageId('ms')],
            'registration_required' => false,
            'status' => 'pending',
            'validate_only' => false,
            'apply_defaults' => false,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.attributes.title', 'Tazkirah Test With Person')
            ->where('data.record.attributes.status', 'pending')
            ->etc());

    $created = Event::query()->where('title', 'Tazkirah Test With Person')->firstOrFail();
    $created->load(['keyPeople', 'references']);

    expect($created->keyPeople)->toHaveCount(1)
        ->and((string) $created->keyPeople->first()?->involveable_id)->toBe((string) $person->getKey())
        ->and($created->references)->toHaveCount(1)
        ->and((string) $created->references->first()?->getKey())->toBe((string) $reference->getKey());
});

it('allows admin event create payload to control workflow-ready status', function () {
    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $basePayload = [
        'description' => '<p>Workflow status payload test</p>',
        'event_date' => '2026-05-08',
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'timezone' => 'Asia/Kuala_Lumpur',
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'children_allowed' => true,
        'is_muslim_only' => false,
        'event_category_ids' => [eventCategoryId('aktiviti_keagamaan')],
        'primary_organizer_id' => (string) $institution->getKey(),
        'institution_id' => (string) $institution->getKey(),
        'registration_required' => false,
        'status' => 'draft',
    ];

    AdminServer::actingAs($admin)
        ->tool(AdminGetWriteSchemaTool::class, [
            'resource_key' => 'events',
            'operation' => 'create',
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'status'), 'allowed_values') === ['draft', 'pending', 'approved'])
            ->where('data.schema.fields', fn ($fields): bool => data_get(collect($fields)->firstWhere('name', 'status'), 'default') === 'draft')
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'payload' => array_replace($basePayload, [
                'title' => 'Admin MCP Draft Status Payload Event',
                'status' => 'draft',
            ]),
        ])
        ->assertOk();

    $draftEvent = Event::query()->where('title', 'Admin MCP Draft Status Payload Event')->firstOrFail();

    expect((string) $draftEvent->status)->toBe('draft')
        ->and($draftEvent->published_at)->toBeNull();

    AdminServer::actingAs($admin)
        ->tool(AdminGetEventModerationSchemaTool::class, [
            'record_key' => (string) $draftEvent->getKey(),
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.schema.fields.0.allowed_values', ['submit_for_moderation'])
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'payload' => array_replace($basePayload, [
                'title' => 'Admin MCP Approved Status Payload Event',
                'status' => 'approved',
            ]),
        ])
        ->assertOk();

    $approvedEvent = Event::query()->where('title', 'Admin MCP Approved Status Payload Event')->firstOrFail();

    expect((string) $approvedEvent->status)->toBe('approved')
        ->and($approvedEvent->published_at)->not->toBeNull();
});

it('surfaces admin event validation failures through MCP write tools', function () {
    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminMcpEventTerm('domain', 'Admin MCP Validation Domain');
    $disciplineTag = adminMcpEventTerm('discipline', 'Admin MCP Validation Discipline');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'payload' => adminMcpEventPayload([
                'institution' => $institution,
                'person' => $person,
                'reference' => $reference,
                'series' => $series,
                'domain_tag' => $domainTag,
                'discipline_tag' => $disciplineTag,
            ], [
                'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
                'persons' => [],
            ]),
        ])
        ->assertHasErrors(['Sekurang-kurangnya seorang penceramah diperlukan untuk jenis majlis ini.']);
});

it('returns default autofill hints and conditional requirement feedback for admin MCP dry runs', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'validate_only' => true,
            'apply_defaults' => true,
            'payload' => [
                'title' => 'AI Feedback Event Preview',
                'event_date' => '2026-06-10',
            ],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.feedback.validate_only', true)
            ->where('error.details.feedback.apply_defaults', true)
            ->where('error.details.feedback.normalized_payload.timezone', 'Asia/Kuala_Lumpur')
            ->where('error.details.feedback.normalized_payload.event_format', EventFormat::Physical->value)
            ->where('error.details.feedback.normalized_payload.prayer_time', EventPrayerTime::LainWaktu->value)
            ->where('error.details.feedback.issues.0.field', 'custom_time')
            ->where('error.details.feedback.issues.0.severity', 'blocking_error')
            ->where('error.details.feedback.issues.0.required_because.prayer_time', EventPrayerTime::LainWaktu->value)
            ->etc());
});

it('returns enum suggestions for invalid admin MCP dry-run values', function () {
    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'validate_only' => true,
            'apply_defaults' => true,
            'payload' => [
                'title' => 'AI Feedback Invalid Enum Preview',
                'event_date' => '2026-06-10',
                'custom_time' => '8:30 PM',
                'event_format' => 'physicl',
            ],
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.feedback.issues.0.field', 'event_format')
            ->where('error.details.feedback.issues.0.allowed_values.0', EventFormat::Physical->value)
            ->where('error.details.feedback.issues.0.closest_valid_value', EventFormat::Physical->value)
            ->where('error.details.feedback.issues.0.suggested', EventFormat::Physical->value)
            ->where('error.details.feedback.issues.0.severity', 'blocking_error')
            ->etc());
});

it('returns structured admin MCP validation feedback outside validate-only previews', function () {
    ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminMcpEventTerm('domain', 'Admin MCP Feedback Domain');
    $disciplineTag = adminMcpEventTerm('discipline', 'Admin MCP Feedback Discipline');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'events',
            'payload' => adminMcpEventPayload([
                'institution' => $institution,
                'person' => $person,
                'reference' => $reference,
                'series' => $series,
                'domain_tag' => $domainTag,
                'discipline_tag' => $disciplineTag,
            ], [
                'event_format' => 'physicl',
            ]),
        ])
        ->assertStructuredContent(fn ($json) => $json
            ->where('error.code', 'validation_error')
            ->where('error.details.feedback.validate_only', false)
            ->where('error.details.feedback.apply_defaults', false)
            ->where('error.details.feedback.issues.0.field', 'event_format')
            ->where('error.details.feedback.issues.0.closest_valid_value', EventFormat::Physical->value)
            ->etc());
});

it('rejects malformed MCP media descriptors through write tools', function () {
    $countryId = ensureMcpMalaysiaCountryExists();

    $admin = adminMcpUser('super_admin');

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'people',
            'payload' => [
                'name' => 'Person With Media',
                'gender' => 'male',
                'status' => 'verified',
                'avatar' => 'base64-data',
                'address' => [
                    'country_id' => $countryId,
                ],
            ],
        ])
        ->assertHasErrors(['This MCP media field must be a file descriptor object.']);

    AdminServer::actingAs($admin)
        ->tool(AdminCreateRecordTool::class, [
            'resource_key' => 'references',
            'payload' => [
                'title' => 'Reference With Media',
                'type' => 'book',
                'status' => 'verified',
                'front_cover' => 'base64-data',
            ],
        ])
        ->assertHasErrors(['This MCP media field must be a file descriptor object.']);
});

it('searches /majlis-style events through the dedicated admin MCP tool', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $matchingEvent = Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'title' => 'Admin MCP Majlis Search Match',
        'status' => 'approved',
        'is_muslim_only' => true,
        'starts_at' => Carbon::parse('2026-05-25 12:00:00', 'UTC'),
    ]);

    Event::factory()->create([
        'institution_id' => $institution->getKey(),
        'title' => 'Admin MCP Majlis Search Non Match',
        'status' => 'approved',
        'is_muslim_only' => false,
        'starts_at' => Carbon::parse('2026-05-25 12:00:00', 'UTC'),
    ]);

    // Verify event exists before searching to catch database issues early
    expect(Event::whereHas('audiences', fn ($query) => $query
        ->where('audience_type', 'religion')
        ->where('value', 'muslim_only'))
        ->count())->toBeGreaterThanOrEqual(1);

    AdminServer::actingAs($admin)
        ->tool(AdminSearchEventsTool::class, [
            'is_muslim_only' => true,
            'time_scope' => 'all',
            'per_page' => 10,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.search.query', null)
            ->where('meta.search.sort', 'time')
            ->where('meta.search.filters.is_muslim_only', true)
            ->etc());
});

it('searches events by institution, person, and reference through admin-search-events MCP tool', function () {
    $admin = adminMcpUser('super_admin');

    $institution = Institution::factory()->create([
        'name' => 'Markaz Ikhlas MCP Admin',
        'status' => 'verified',
    ]);

    Event::factory()->create([
        'institution_id' => $institution->id,
        'title' => 'MCP Admin Institution Match Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $person = Person::factory()->create([
        'name' => 'Ustaz Akram MCP Admin',
        'status' => 'verified',
    ]);

    $personEvent = Event::factory()->create([
        'title' => 'MCP Admin Person Match Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $personEvent->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'display_name' => $person->name,
        'role_code' => 'person',
        'sort_order' => 1,
    ]);

    $reference = Reference::factory()->create([
        'title' => 'Kitab MCP Admin Search Reference',
        'status' => 'verified',
    ]);

    $referenceEvent = Event::factory()->create([
        'title' => 'MCP Admin Reference Match Event',
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
        'starts_at' => now()->addDay(),
    ]);

    $referenceEvent->references()->attach($reference->id);

    AdminServer::actingAs($admin)
        ->tool(AdminSearchEventsTool::class, [
            'query' => 'Markaz Ikhlas MCP Admin',
            'time_scope' => 'all',
            'per_page' => 10,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.search.query', 'Markaz Ikhlas MCP Admin')
            ->where('data', fn ($items): bool => collect($items)->pluck('title')->contains('MCP Admin Institution Match Event'))
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminSearchEventsTool::class, [
            'query' => 'Akram MCP Admin',
            'time_scope' => 'all',
            'per_page' => 10,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.search.query', 'Akram MCP Admin')
            ->where('data', fn ($items): bool => collect($items)->pluck('title')->contains('MCP Admin Person Match Event'))
            ->etc());

    AdminServer::actingAs($admin)
        ->tool(AdminSearchEventsTool::class, [
            'query' => 'MCP Admin Search Reference',
            'time_scope' => 'all',
            'per_page' => 10,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('meta.search.query', 'MCP Admin Search Reference')
            ->where('data', fn ($items): bool => collect($items)->pluck('title')->contains('MCP Admin Reference Match Event'))
            ->etc());
});
