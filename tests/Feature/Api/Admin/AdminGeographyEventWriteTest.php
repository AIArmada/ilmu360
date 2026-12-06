<?php

use AIArmada\Events\Data\RegistrationMode as PackageRegistrationMode;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\Series;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Persistence\PrayerTimesCache;
use App\Features\References\Models\Reference;
use App\Platform\Language\Models\Language;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 3). '/Support/AdminApiFixtures.php';

beforeEach(function (): void {
    foreach (['parking', 'oku', 'women_section', 'ablution_area'] as $code) {
        FacilityType::factory()->create(['code' => $code, 'name' => Str::headline($code), 'is_active' => true]);
    }
});

it('exposes admin address-area write schema and can create and update address areas through the api', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $fixtures = ensureAdminApiSubdistrictFixtures();

    $this->getJson('/api/v1/admin/address-areas/meta')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'address-areas')
        ->assertJsonPath('data.resource.write_support.schema', true)
        ->assertJsonPath('data.resource.write_support.store', true)
        ->assertJsonPath('data.resource.write_support.update', true)
        ->assertJsonPath('data.resource.api_routes.collection', '/api/v1/admin/address-areas')
        ->assertJsonPath('data.resource.api_routes.schema', '/api/v1/admin/address-areas/schema');

    $this->getJson('/api/v1/admin/address-areas/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.schema.resource_key', 'address-areas')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/address-areas')
        ->assertJsonPath('data.schema.content_type', 'application/json');

    $createResponse = $this->postJson('/api/v1/admin/address-areas', [
        'country_id' => $fixtures['country_id'],
        'parent_id' => $fixtures['district_area_id'],
        'type' => 'subdistrict',
        'level' => 3,
        'name' => '  Admin API Created Address Area  ',
    ])->assertCreated();

    $addressAreaRouteKey = (string) $createResponse->json('data.record.route_key');

    $this->getJson('/api/v1/admin/address-areas/schema?operation=update&recordKey='.$addressAreaRouteKey)
        ->assertOk()
        ->assertJsonPath('data.schema.method', 'PUT')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/address-areas/'.$addressAreaRouteKey)
        ->assertJsonPath('data.schema.defaults.country_id', $fixtures['country_id'])
        ->assertJsonPath('data.schema.defaults.parent_id', $fixtures['district_area_id'])
        ->assertJsonPath('data.schema.defaults.type', 'subdistrict')
        ->assertJsonPath('data.schema.defaults.level', 3)
        ->assertJsonPath('data.schema.defaults.name', 'Admin API Created Address Area');

    $this->putJson('/api/v1/admin/address-areas/'.$addressAreaRouteKey, [
        'country_id' => $fixtures['country_id'],
        'parent_id' => $fixtures['area_tree_root_id'],
        'type' => 'district',
        'level' => 2,
        'name' => '  Admin API Updated Address Area  ',
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Updated Address Area')
        ->assertJsonPath('data.record.attributes.parent_id', $fixtures['area_tree_root_id'])
        ->assertJsonPath('data.record.attributes.type', 'district')
        ->assertJsonPath('data.record.attributes.level', 2);
});

it('surfaces address-area update semantics through the admin api schema', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $fixtures = ensureAdminApiSubdistrictFixtures();

    $createResponse = $this->postJson('/api/v1/admin/address-areas', [
        'country_id' => $fixtures['country_id'],
        'parent_id' => $fixtures['district_area_id'],
        'type' => 'subdistrict',
        'level' => 3,
        'name' => 'Admin API Schema Address Area',
    ])->assertCreated();

    $schema = $this->getJson('/api/v1/admin/address-areas/schema?operation=update&recordKey='.$createResponse->json('data.record.route_key'))
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('country_id'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('parent_id'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('level'), 'input_type'))->toBe('integer')
        ->and(data_get($fields->get('type'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('name'), 'normalization.trim'))->toBeTrue();
});

it('clamps admin collection per_page values to the supported maximum', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    Person::factory()->count(110)->create();

    $this->getJson('/api/v1/admin/people?per_page=500')
        ->assertOk()
        ->assertJsonPath('meta.pagination.per_page', 100)
        ->assertJsonCount(100, 'data');
});

it('requires country_id when creating address areas through the admin api', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/admin/address-areas', [
        'parent_id' => null,
        'type' => 'state',
        'level' => 1,
        'name' => 'Admin API Invalid Address Area',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['country_id']);
});

it('exposes admin event write schema and can create and update events through the api', function () {
    ensureAdminApiMalaysiaCountryExists();
    $this->seed(EventRoleSeeder::class);

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Discipline');
    $sourceTag = adminApiEventTerm('source', 'Admin API Source');

    $this->getJson('/api/v1/admin/events/meta')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'events')
        ->assertJsonPath('data.resource.write_support.schema', true)
        ->assertJsonPath('data.resource.write_support.store', true)
        ->assertJsonPath('data.resource.write_support.update', true)
        ->assertJsonPath('data.resource.api_routes.collection', '/api/v1/admin/events')
        ->assertJsonPath('data.resource.api_routes.schema', '/api/v1/admin/events/schema');

    $this->getJson('/api/v1/admin/events/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.schema.resource_key', 'events')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/events')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.defaults.live_url', null);

    $createResponse = $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ]))->assertCreated();

    $eventRouteKey = (string) $createResponse->json('data.record.route_key');
    $event = Event::query()
        ->with(['references', 'series', 'classifications', 'keyPeople'])
        ->findOrFail($eventRouteKey);

    expect($event->title)->toBe('Admin API Event Created')
        ->and($event->live_url)->toBeNull()
        ->and($event->starts_at?->copy()->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'))->toBe('2026-05-20 20:00')
        ->and($event->accessPolicy?->registration_required)->toBeTrue()
        ->and($event->resolvedRegistrationMode())->toBe(PackageRegistrationMode::Required)
        ->and($event->references->pluck('id')->all())->toContain($reference->getKey())
        ->and($event->series->pluck('id')->all())->toContain($series->getKey())
        ->and($event->classifications->pluck('event_term_id')->all())->toContain($domainTag->getKey(), $disciplineTag->getKey())
        ->and($event->keyPeople)->toHaveCount(2);

    $this->putJson('/api/v1/admin/events/'.$eventRouteKey, adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'title' => 'Admin API Event Updated',
        'event_date' => '2026-06-01',
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'custom_time' => null,
        'end_time' => '22:30',
        'live_url' => 'https://youtube.com/watch?v=admin-api-event-live',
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
    ]))->assertOk()
        ->assertJsonPath('data.record.attributes.title', 'Admin API Event Updated')
        ->assertJsonPath('data.record.attributes.live_url', 'https://youtube.com/watch?v=admin-api-event-live');

    $event->refresh()->load(['references', 'series', 'classifications', 'keyPeople']);

    expect($event->title)->toBe('Admin API Event Updated')
        ->and($event->live_url)->toBe('https://youtube.com/watch?v=admin-api-event-live')
        ->and($event->starts_at?->copy()->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'))->toBe('2026-06-01 20:00')
        ->and($event->accessPolicy?->registration_required)->toBeFalse()
        ->and($event->references)->toBeEmpty()
        ->and($event->series)->toBeEmpty()
        ->and($event->classifications->pluck('event_term_id')->all())->toContain($sourceTag->getKey())
        ->and($event->classifications->pluck('event_term_id')->all())->not->toContain($domainTag->getKey(), $disciplineTag->getKey())
        ->and($event->keyPeople)->toBeEmpty()
        ->and($event->slug)->toContain($person->slug);
});

it('resolves admin event starts through cached provider clocks when the flag is on', function () {
    ensureAdminApiMalaysiaCountryExists();
    Http::preventStrayRequests();
    config(['prayer.enabled' => true]);
    $this->seed(EventRoleSeeder::class);

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Provider Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Provider Discipline');

    app(PrayerTimesCache::class)->putMonthly('WLY01', '2026-06', [
        '2026-06-01' => prayerCacheDto('2026-06-01'),
    ], 'MY');

    $createResponse = $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'title' => 'Admin API Provider Clock Event',
        'event_date' => '2026-06-01',
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'custom_time' => null,
        'end_time' => '22:30',
    ]))->assertCreated();

    Http::assertNothingSent();

    $event = Event::query()->findOrFail((string) $createResponse->json('data.record.route_key'));

    // Seeded DTO: maghrib 19:02 MYT + the SelepasMaghrib offset.
    $offset = EventPrayerTime::SelepasMaghrib->getDefaultOffset()?->minutes() ?? 0;
    $expected = Carbon::parse('2026-06-01 19:02:00', 'Asia/Kuala_Lumpur')->addMinutes($offset);

    expect($event->starts_at?->copy()->timezone('Asia/Kuala_Lumpur')->format('Y-m-d H:i'))
        ->toBe($expected->format('Y-m-d H:i'));

    $expression = EventTimeExpression::query()
        ->where('event_id', $event->getKey())
        ->where('anchor_type', 'prayer')
        ->first();

    expect($expression?->metadata['prayer']['source'])->toBe('jakim:v2/WLY01');
});

it('surfaces event update semantics and sparse relation rules through the admin api schema', function () {
    ensureAdminApiMalaysiaCountryExists();
    $this->seed(EventRoleSeeder::class);

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Schema Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Schema Discipline');

    $createResponse = $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ]))->assertCreated();

    $schema = $this->getJson('/api/v1/admin/events/schema?operation=update&recordKey='.$createResponse->json('data.record.route_key'))
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');
    $otherKeyPeopleFields = collect(data_get($fields->get('other_key_people'), 'item_schema.fields', []))->keyBy('name');

    expect(data_get($fields->get('title'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('event_date'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('event_category_ids'), 'collection_semantics.empty_array'))->toBe('invalid_minimum_size')
        ->and(data_get($fields->get('languages'), 'collection_semantics.submitted_array'))->toBe('replace_relation_sync')
        ->and(data_get($fields->get('references'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('domain_tags'), 'taxonomy_code'))->toBe('domain')
        ->and(data_get($fields->get('primary_organizer_id'), 'accepted_models'))->toBe([Institution::class, Person::class])
        ->and(data_get($fields->get('persons'), 'collection_semantics.submitted_array'))->toBe('replace_person_subset_and_rebuild_key_people')
        ->and(data_get($fields->get('persons'), 'collection_semantics.item_ids_preserved'))->toBeFalse()
        ->and(data_get($fields->get('other_key_people'), 'collection_semantics.ordering'))->toBe('payload_order_sets_order_column_after_persons')
        ->and($otherKeyPeopleFields->keys()->all())->toContain('role_code', 'involveable_type', 'involveable_id', 'display_name', 'visibility', 'notes')
        ->and(data_get($fields->get('registration_mode'), 'lock_behavior.when_event_has_registrations'))->toBe('retain_current_value');
});

it('supports sparse event updates while replacing submitted relation collections through the admin api', function () {
    ensureAdminApiMalaysiaCountryExists();
    $this->seed(EventRoleSeeder::class);

    $languageMalay = Language::where('code', 'ms')->first() ?? Language::query()->create([
        'code' => 'ms',
        'name' => 'Malay',
        'native' => 'Bahasa Melayu',
        'dir' => 'ltr',
    ]);

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $secondPerson = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Sparse Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Sparse Discipline');
    $sourceTag = adminApiEventTerm('source', 'Admin API Sparse Source');

    $createResponse = $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'languages' => [$languageMalay->id],
        'source_tags' => [(string) $sourceTag->getKey()],
    ]))->assertCreated();

    $eventRouteKey = (string) $createResponse->json('data.record.route_key');
    $event = Event::query()
        ->with(['references', 'series', 'classifications', 'keyPeople', 'languages'])
        ->findOrFail($eventRouteKey);
    $originalKeyPeopleIds = $event->keyPeople->modelKeys();

    $this->putJson('/api/v1/admin/events/'.$eventRouteKey, [
        'live_url' => null,
        'references' => null,
        'series' => [],
        'languages' => [],
        'domain_tags' => [],
        'persons' => [(string) $person->getKey(), (string) $secondPerson->getKey()],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.title', 'Admin API Event Created')
        ->assertJsonPath('data.record.attributes.live_url', null);

    $event->refresh()->load(['references', 'series', 'classifications', 'keyPeople', 'languages']);

    expect($event->title)->toBe('Admin API Event Created')
        ->and($event->live_url)->toBeNull()
        ->and($event->references)->toBeEmpty()
        ->and($event->series)->toBeEmpty()
        ->and($event->languages)->toBeEmpty()
        ->and($event->classifications->pluck('event_term_id')->all())->toContain($disciplineTag->getKey(), $sourceTag->getKey())
        ->and($event->classifications->pluck('event_term_id')->all())->not->toContain($domainTag->getKey())
        ->and($event->keyPeople)->toHaveCount(3)
        ->and($event->keyPeople->where('role_code', EventKeyPersonRole::Speaker->value)->pluck('involveable_id')->all())->toEqualCanonicalizing([
            (string) $person->getKey(),
            (string) $secondPerson->getKey(),
        ])
        ->and($event->keyPeople->where('role_code', EventKeyPersonRole::Moderator->value)->count())->toBe(1)
        ->and(collect($event->keyPeople->modelKeys())->intersect($originalKeyPeopleIds)->all())->toBeEmpty();
});

it('clears event poster when clear_poster is submitted as a form-style boolean', function () {
    ensureAdminApiMalaysiaCountryExists();
    $this->seed(EventRoleSeeder::class);

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Poster Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Poster Discipline');

    $createResponse = $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'poster' => fakeGeneratedImageUpload('admin-api-event-poster.png', 1200, 1600),
    ]))->assertCreated()
        ->assertJsonPath('data.record.attributes.has_poster', true);

    $eventRouteKey = (string) $createResponse->json('data.record.route_key');
    $event = Event::query()->findOrFail($eventRouteKey);

    expect($event->getMedia('poster'))->toHaveCount(1);

    $this->putJson('/api/v1/admin/events/'.$eventRouteKey, [
        'clear_poster' => '1',
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.has_poster', false)
        ->assertJsonPath('data.record.attributes.poster_url', null);

    $event->refresh();

    expect($event->getMedia('poster'))->toBeEmpty();

    $this->getJson('/api/v1/admin/events/schema?operation=update&recordKey='.$eventRouteKey)
        ->assertOk()
        ->assertJsonPath('data.schema.current_media.poster', []);
});

it('rejects admin event writes that omit required persons for person-led event types', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Person Validation Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Person Validation Discipline');

    $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'event_category_ids' => [eventCategoryId('kuliah_ceramah')],
        'persons' => [],
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['persons']);
});

it('rejects admin event writes with organizer ids that do not resolve to institutions or persons', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Organizer Validation Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Organizer Validation Discipline');
    $venue = Venue::factory()->create();

    $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'primary_organizer_id' => (string) $venue->getKey(),
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['primary_organizer_id']);
});

it('rejects admin event writes with conflicting location selections', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $otherInstitution = Institution::factory()->create([
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->verified()->create();
    $series = Series::factory()->create();
    $domainTag = adminApiEventTerm('domain', 'Admin API Location Validation Domain');
    $disciplineTag = adminApiEventTerm('discipline', 'Admin API Location Validation Discipline');
    $venue = Venue::factory()->create();
    $space = Space::factory()->create([
        'slug' => 'admin-api-space-conflict-'.Str::lower((string) Str::ulid()),
    ]);
    $otherInstitution->spaces()->attach($space);

    $this->postJson('/api/v1/admin/events', adminApiEventPayload([
        'institution' => $institution,
        'person' => $person,
        'reference' => $reference,
        'series' => $series,
        'domain_tag' => $domainTag,
        'discipline_tag' => $disciplineTag,
    ], [
        'venue_id' => (string) $venue->getKey(),
        'space_ids' => [(string) $space->getKey()],
    ]))->assertUnprocessable()
        ->assertJsonValidationErrors(['institution_id', 'venue_id', 'space_ids']);
});
