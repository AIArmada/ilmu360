<?php

use AIArmada\Persons\Features\Titles\Models\Title;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\RegistrationScope;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminBatchCreateEventsTool;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminBatchUpdateEventsTool;
use App\Features\Events\EntryPoints\Mcp\Tools\AdminUpdateEventTool;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Models\Reference;
use App\Platform\Mcp\Servers\AdminServer;
use App\Platform\Mcp\Tools\Admin\AdminBatchCreateRecordsTool;
use App\Platform\Mcp\Tools\Admin\AdminBatchUpdateRecordsTool;
use Database\Seeders\AIArmada\EventRoleSeeder;

require_once dirname(__DIR__, 2). '/Support/AdminServerFixtures.php';

it('batch-creates admin resource records via the admin-batch-create-records MCP tool', function () {
    $admin = adminMcpUser('super_admin');
    $countryId = ensureMcpMalaysiaCountryExists();

    AdminServer::actingAs($admin)
        ->tool(AdminBatchCreateRecordsTool::class, [
            'resource_key' => 'people',
            'items' => [
                [
                    'external_row_id' => 'mcp-row-1',
                    'payload' => [
                        'name' => 'MCP Batch Person Alpha',
                        'gender' => 'male',
                        'status' => 'verified',
                        'address' => [
                            'country_id' => $countryId,
                        ],
                    ],
                ],
                [
                    'external_row_id' => 'mcp-row-2',
                    'payload' => [
                        'name' => 'MCP Batch Person Beta',
                        'gender' => 'female',
                        'status' => 'verified',
                        'address' => [
                            'country_id' => $countryId,
                        ],
                    ],
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.summary.total', 2)
            ->where('data.summary.created', 2)
            ->where('data.summary.validation_failed', 0)
            ->where('data.validate_only', false)
            ->has('data.results', 2)
            ->where('data.results.0.status', 'created')
            ->where('data.results.0.external_row_id', 'mcp-row-1')
            ->where('data.results.1.status', 'created')
            ->where('data.results.1.external_row_id', 'mcp-row-2')
            ->etc()
        );

    $this->assertDatabaseHas('persons', ['name' => 'MCP Batch Person Alpha']);
    $this->assertDatabaseHas('persons', ['name' => 'MCP Batch Person Beta']);
});

it('batch-creates records with validate_only via the admin-batch-create-records MCP tool without persisting', function () {
    $admin = adminMcpUser('super_admin');
    $countryId = ensureMcpMalaysiaCountryExists();

    AdminServer::actingAs($admin)
        ->tool(AdminBatchCreateRecordsTool::class, [
            'resource_key' => 'people',
            'items' => [
                [
                    'payload' => [
                        'name' => 'MCP Dry Run Person',
                        'gender' => 'male',
                        'status' => 'verified',
                        'address' => [
                            'country_id' => $countryId,
                        ],
                    ],
                ],
            ],
            'validate_only' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.validate_only', true)
            ->where('data.results.0.status', 'preview')
            ->etc()
        );

    $this->assertDatabaseMissing('persons', ['name' => 'MCP Dry Run Person']);
});

it('batch-updates admin resource records via the admin-batch-update-records MCP tool', function () {
    $admin = adminMcpUser('super_admin');

    $person = Person::factory()->create([
        'name' => 'MCP Batch Update Before',
        'status' => 'pending',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchUpdateRecordsTool::class, [
            'resource_key' => 'people',
            'items' => [
                [
                    'record_key' => (string) $person->getKey(),
                    'external_row_id' => 'mcp-update-1',
                    'payload' => [
                        'name' => 'MCP Batch Update After',
                        'gender' => 'male',
                        'status' => 'verified',
                    ],
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.summary.total', 1)
            ->where('data.summary.updated', 1)
            ->where('data.results.0.status', 'updated')
            ->where('data.results.0.external_row_id', 'mcp-update-1')
            ->etc()
        );

    $this->assertDatabaseHas('persons', ['name' => 'MCP Batch Update After']);
});

it('batch-creates events via the admin-batch-create-events MCP tool with person_keys and reference_keys resolved', function () {
    $this->seed(EventRoleSeeder::class);

    $admin = adminMcpUser('super_admin');

    $person = Person::factory()->create([
        'name' => 'MCP Batch Event Person',
        'slug' => 'mcp-batch-event-person',
        'gender' => 'male',
        'status' => 'verified',
    ]);

    $institution = Institution::factory()->create([
        'name' => 'MCP Batch Institution',
        'slug' => 'mcp-batch-institution',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchCreateEventsTool::class, [
            'apply_defaults' => true,
            'items' => [
                [
                    'external_row_id' => 'event-row-1',
                    'title' => 'MCP Batch Event Alpha',
                    'event_date' => '2026-07-15',
                    'prayer_time' => EventPrayerTime::LainWaktu->value,
                    'custom_time' => '20:00',
                    'timezone' => 'Asia/Kuala_Lumpur',
                    'event_format' => EventFormat::Physical->value,
                    'visibility' => EventVisibility::Public->value,
                    'gender' => EventGenderRestriction::All->value,
                    'age_group' => [EventAgeGroup::AllAges->value],
                    'event_category_ids' => [eventCategoryId('lain_lain')],
                    'primary_organizer_key' => $institution->slug,
                    'institution_key' => $institution->slug,
                    'person_keys' => [$person->slug],
                    'status' => 'draft',
                ],
                [
                    'external_row_id' => 'event-row-2',
                    'title' => 'MCP Batch Event Beta',
                    'event_date' => '2026-07-16',
                    'prayer_time' => EventPrayerTime::LainWaktu->value,
                    'custom_time' => '21:00',
                    'timezone' => 'Asia/Kuala_Lumpur',
                    'event_format' => EventFormat::Physical->value,
                    'visibility' => EventVisibility::Public->value,
                    'gender' => EventGenderRestriction::All->value,
                    'age_group' => [EventAgeGroup::AllAges->value],
                    'event_category_ids' => [eventCategoryId('lain_lain')],
                    'primary_organizer_key' => $institution->slug,
                    'status' => 'draft',
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.summary.total', 2)
            ->where('data.summary.created', 2)
            ->where('data.results.0.status', 'created')
            ->where('data.results.0.external_row_id', 'event-row-1')
            ->where('data.results.1.status', 'created')
            ->where('data.results.1.external_row_id', 'event-row-2')
            ->etc()
        );

    $this->assertDatabaseHas('events', ['title' => 'MCP Batch Event Alpha']);
    $this->assertDatabaseHas('events', ['title' => 'MCP Batch Event Beta']);
});

it('does not apply schema defaults during persisted admin-batch-create-events writes', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'slug' => 'mcp-batch-defaults-institution',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchCreateEventsTool::class, [
            'apply_defaults' => true,
            'items' => [
                [
                    'external_row_id' => 'missing-default-fields',
                    'title' => 'MCP Batch Event Missing Persisted Defaults',
                    'event_date' => '2026-07-17',
                    'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
                    'event_category_ids' => [eventCategoryId('lain_lain')],
                    'primary_organizer_key' => $institution->slug,
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.summary.total', 1)
            ->where('data.summary.validation_failed', 1)
            ->where('data.results.0.status', 'validation_failed')
            ->where('data.results.0.external_row_id', 'missing-default-fields')
            ->has('data.results.0.errors.timezone')
            ->has('data.results.0.errors.event_format')
            ->etc()
        );

    $this->assertDatabaseMissing('events', ['title' => 'MCP Batch Event Missing Persisted Defaults']);
});

it('batch-creates events with validate_only via admin-batch-create-events without persisting', function () {
    $admin = adminMcpUser('super_admin');
    $institution = Institution::factory()->create([
        'slug' => 'mcp-batch-dry-run-institution',
        'status' => 'verified',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchCreateEventsTool::class, [
            'apply_defaults' => true,
            'items' => [
                [
                    'title' => 'MCP Batch Dry Run Event',
                    'event_date' => '2026-08-01',
                    'prayer_time' => EventPrayerTime::LainWaktu->value,
                    'custom_time' => '20:00',
                    'event_category_ids' => [eventCategoryId('lain_lain')],
                    'primary_organizer_key' => $institution->slug,
                    'registration_mode' => RegistrationScope::Event->value,
                    'status' => 'draft',
                ],
            ],
            'validate_only' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.validate_only', true)
            ->where('data.results.0.status', 'preview')
            ->etc()
        );

    $this->assertDatabaseMissing('events', ['title' => 'MCP Batch Dry Run Event']);
});

it('updates an event via the admin-update-event MCP tool with person_keys resolved', function () {
    $this->seed(EventRoleSeeder::class);

    $admin = adminMcpUser('super_admin');

    $event = adminMcpStableEvent([
        'title' => 'Original Event Title',
    ]);

    $person = Person::factory()->create(['slug' => 'test-update-person']);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateEventTool::class, [
            'event_key' => $event->getRouteKey(),
            'title' => 'Updated Event Title',
            'person_keys' => [$person->slug],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.title', 'Updated Event Title')
            ->etc()
        );

    $this->assertDatabaseHas('events', [
        'id' => $event->id,
        'title' => 'Updated Event Title',
    ]);

    expect($event->refresh()->persons->contains($person))->toBeTrue();
});

it('detaches persons and references when empty route-key arrays are provided via admin-update-event', function () {
    $admin = adminMcpUser('super_admin');

    $event = adminMcpStableEvent([
        'title' => 'Event With Existing Relations',
    ]);

    $person = Person::factory()->create(['slug' => 'detach-update-person']);
    $reference = Reference::factory()->create(['slug' => 'detach-update-reference']);

    $event->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'role_code' => 'person',
        'sort_order' => 1,
    ]);
    $event->references()->attach($reference->id);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateEventTool::class, [
            'event_key' => $event->getRouteKey(),
            'person_keys' => [],
            'reference_keys' => [],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.title', 'Event With Existing Relations')
            ->etc()
        );

    $event->refresh()->load(['persons', 'references']);

    expect($event->persons)->toBeEmpty()
        ->and($event->references)->toBeEmpty();
});

it('preserves persons and references when route-key arrays are omitted via admin-update-event', function () {
    $this->seed(EventRoleSeeder::class);

    $admin = adminMcpUser('super_admin');

    $event = adminMcpStableEvent([
        'title' => 'Event Preserve Existing Relations',
    ]);

    $person = Person::factory()->create(['slug' => 'preserve-update-person']);
    $reference = Reference::factory()->create(['slug' => 'preserve-update-reference']);

    $event->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $person->id,
        'role_code' => 'person',
        'sort_order' => 1,
    ]);
    $event->references()->attach($reference->id);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateEventTool::class, [
            'event_key' => $event->getRouteKey(),
            'title' => 'Event Preserve Existing Relations Updated',
            'person_keys' => [(string) $person->getKey()],
            'reference_keys' => [(string) $reference->getKey()],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.record.title', 'Event Preserve Existing Relations Updated')
            ->etc()
        );

    $event->refresh()->load(['persons', 'references']);

    expect($event->persons->contains($person))->toBeTrue()
        ->and($event->references->contains($reference))->toBeTrue();
});

it('updates an event with validate_only via admin-update-event without persisting', function () {
    $admin = adminMcpUser('super_admin');

    $event = adminMcpStableEvent([
        'title' => 'Event Before Dry Run',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminUpdateEventTool::class, [
            'event_key' => $event->getRouteKey(),
            'title' => 'Should Not Persist',
            'validate_only' => true,
        ])
        ->assertOk();

    $this->assertDatabaseHas('events', [
        'id' => $event->id,
        'title' => 'Event Before Dry Run',
    ]);
});

it('batch-updates events and resolves person_keys via admin-batch-update-events', function () {
    $this->seed(EventRoleSeeder::class);

    $admin = adminMcpUser('super_admin');

    $eventA = adminMcpStableEvent([
        'title' => 'Batch Update Event Alpha',
    ]);
    $eventB = adminMcpStableEvent([
        'title' => 'Batch Update Event Beta',
    ]);
    $person = Person::factory()->create(['slug' => 'batch-update-person']);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchUpdateEventsTool::class, [
            'items' => [
                [
                    'event_key' => $eventA->getRouteKey(),
                    'title' => 'Updated Alpha',
                    'external_row_id' => 'row-alpha',
                    'person_keys' => [$person->slug],
                ],
                [
                    'event_key' => $eventB->getRouteKey(),
                    'title' => 'Updated Beta',
                    'external_row_id' => 'row-beta',
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.results.0.status', 'updated')
            ->where('data.results.1.status', 'updated')
            ->etc()
        );

    $this->assertDatabaseHas('events', ['id' => $eventA->id, 'title' => 'Updated Alpha']);
    $this->assertDatabaseHas('events', ['id' => $eventB->id, 'title' => 'Updated Beta']);
    expect($eventA->refresh()->persons->contains($person))->toBeTrue();
});

it('batch-updates events detach or preserve persons and references based on route-key array presence', function () {
    $this->seed(EventRoleSeeder::class);

    $admin = adminMcpUser('super_admin');

    $eventToDetach = adminMcpStableEvent([
        'title' => 'Batch Detach Relations Event',
    ]);
    $eventToPreserve = adminMcpStableEvent([
        'title' => 'Batch Preserve Relations Event',
    ]);

    $detachPerson = Person::factory()->create(['slug' => 'batch-detach-person']);
    $preservePerson = Person::factory()->create(['slug' => 'batch-preserve-person']);
    $detachReference = Reference::factory()->create(['slug' => 'batch-detach-reference']);
    $preserveReference = Reference::factory()->create(['slug' => 'batch-preserve-reference']);

    $eventToDetach->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $detachPerson->id,
        'role_code' => 'person',
        'sort_order' => 1,
    ]);
    $eventToPreserve->keyPeople()->create([
        'involveable_type' => 'person',
        'involveable_id' => $preservePerson->id,
        'role_code' => 'person',
        'sort_order' => 1,
    ]);
    $eventToDetach->references()->attach($detachReference->id);
    $eventToPreserve->references()->attach($preserveReference->id);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchUpdateEventsTool::class, [
            'items' => [
                [
                    'event_key' => $eventToDetach->getRouteKey(),
                    'person_keys' => [],
                    'reference_keys' => [],
                ],
                [
                    'event_key' => $eventToPreserve->getRouteKey(),
                    'title' => 'Batch Preserve Relations Event Updated',
                    'person_keys' => [(string) $preservePerson->getKey()],
                    'reference_keys' => [(string) $preserveReference->getKey()],
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.results.0.status', 'updated')
            ->where('data.results.1.status', 'updated')
            ->etc()
        );

    $eventToDetach->refresh()->load(['persons', 'references']);
    $eventToPreserve->refresh()->load(['persons', 'references']);

    expect($eventToDetach->persons)->toBeEmpty()
        ->and($eventToDetach->references)->toBeEmpty()
        ->and($eventToPreserve->persons->contains($preservePerson))->toBeTrue()
        ->and($eventToPreserve->references->contains($preserveReference))->toBeTrue();
});

it('batch-updates events with validate_only via admin-batch-update-events without persisting', function () {
    $admin = adminMcpUser('super_admin');

    $event = adminMcpStableEvent([
        'title' => 'Batch Dry Run Event',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchUpdateEventsTool::class, [
            'items' => [
                [
                    'event_key' => $event->getRouteKey(),
                    'title' => 'Should Not Persist Batch',
                ],
            ],
            'validate_only' => true,
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.validate_only', true)
            ->where('data.results.0.status', 'preview')
            ->etc()
        );

    $this->assertDatabaseHas('events', [
        'id' => $event->id,
        'title' => 'Batch Dry Run Event',
    ]);
});

it('batch-updates events returns unresolved_key for invalid event key via admin-batch-update-events', function () {
    $admin = adminMcpUser('super_admin');

    $event = adminMcpStableEvent([
        'title' => 'Valid Event For Batch Update',
    ]);

    AdminServer::actingAs($admin)
        ->tool(AdminBatchUpdateEventsTool::class, [
            'items' => [
                [
                    'event_key' => $event->getRouteKey(),
                    'title' => 'Valid Update',
                ],
                [
                    'event_key' => '00000000-0000-0000-0000-000000000000',
                    'title' => 'Should Not Update',
                ],
            ],
        ])
        ->assertOk()
        ->assertStructuredContent(fn ($json) => $json
            ->where('data.results.0.status', 'updated')
            ->where('data.results.1.status', 'not_found')
            ->etc()
        );
});
