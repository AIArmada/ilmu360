<?php

use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Events\Features\Venues\Models\FacilityType;
use AIArmada\References\Enums\ReferenceStatus;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Platform\Language\Models\Language;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once dirname(__DIR__, 3).'/Support/AdminApiFixtures.php';

beforeEach(function (): void {
    foreach (['parking', 'oku', 'women_section', 'ablution_area'] as $code) {
        FacilityType::factory()->create(['code' => $code, 'name' => Str::headline($code), 'is_active' => true]);
    }
});

it('requires a record key when requesting an admin update schema', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/institutions/schema?operation=update')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['recordKey'])
        ->assertJsonPath('error.code', 'validation_error');
});

it('exposes admin venue write schema and can create and update venues through the api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/venues/meta')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'venues')
        ->assertJsonPath('data.resource.write_support.schema', true)
        ->assertJsonPath('data.resource.write_support.store', true)
        ->assertJsonPath('data.resource.write_support.update', true)
        ->assertJsonPath('data.resource.api_routes.collection', '/api/v1/admin/venues')
        ->assertJsonPath('data.resource.api_routes.schema', '/api/v1/admin/venues/schema');

    $venueSchema = $this->getJson('/api/v1/admin/venues/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.schema.resource_key', 'venues')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/venues')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.defaults.type', 'dewan')
        ->assertJsonPath('data.schema.defaults.status', 'verified')
        ->assertJsonPath('data.schema.catalogs.0.field', 'address.country_id')
        ->json('data.schema');

    $statusField = collect($venueSchema['fields'] ?? [])->firstWhere('name', 'status');

    expect(data_get($statusField, 'allowed_values'))->toBe(['pending', 'verified', 'rejected', 'inactive']);

    $createResponse = $this->postJson('/api/v1/admin/venues', [
        'name' => 'Admin API Venue',
        'type' => 'dewan',
        'status' => 'verified',
        'facilities' => ['parking', 'oku'],
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Dewan Serbaguna API',
        ],
        'contactMethods' => [
            [
                'type' => 'phone',
                'value' => '0312345678',
                'purpose' => 'general',
                'is_public' => true,
            ],
        ],
        'social_media' => [
            [
                'platform' => 'website',
                'url' => 'https://example.com/venues/admin-api-venue',
            ],
        ],
    ])->assertCreated();

    $venueRouteKey = (string) $createResponse->json('data.record.route_key');
    $venue = withGlobalOwnerContext(
        fn (): Venue => Venue::query()->with(['addresses', 'contactMethods', 'socialProfiles'])->findOrFail($venueRouteKey),
    );

    expect($venue->name)->toBe('Admin API Venue')
        ->and($venue->slug)->toBe('admin-api-venue-my')
        ->and($venue->status)->toBe('verified')
        ->and((string) $venue->status)->toBeIn(['verified', 'pending'])
        ->and($venue->facilities->load('facilityType')->pluck('facilityType.code')->all())->toEqualCanonicalizing([
            'oku',
            'parking',
        ])
        ->and($venue->primaryAddress()?->country_id)->toBe(ensureAdminApiMalaysiaCountryExists())
        ->and($venue->contactMethods)->toHaveCount(1)
        ->and($venue->contactMethods->first()?->value)->toBe('0312345678')
        ->and($venue->socialProfiles)->toHaveCount(1)
        ->and($venue->socialProfiles->first()?->platform)->toBe('website');

    $this->putJson('/api/v1/admin/venues/'.$venueRouteKey, [
        'status' => 'unverified',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    $this->putJson('/api/v1/admin/venues/'.$venueRouteKey, [
        'name' => 'Admin API Venue Updated',
        'type' => 'auditorium',
        'status' => 'inactive',
        'facilities' => ['women_section', 'ablution_area'],
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Auditorium API Baharu',
        ],
        'contactMethods' => [
            [
                'type' => 'whatsapp',
                'value' => '60123456789',
                'purpose' => 'support',
                'is_public' => false,
            ],
        ],
        'social_media' => [
            [
                'platform' => 'facebook',
                'url' => 'https://facebook.com/admin-api-venue-updated',
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.name', 'Admin API Venue Updated')
        ->assertJsonPath('data.record.attributes.slug', 'admin-api-venue-updated-my')
        ->assertJsonPath('data.record.attributes.venue_type', 'auditorium')
        ->assertJsonPath('data.record.attributes.status', 'inactive');

    $venue = withGlobalOwnerContext(
        fn (): Venue => $venue->refresh()->load(['addresses', 'contactMethods', 'socialProfiles']),
    );

    expect($venue->name)->toBe('Admin API Venue Updated')
        ->and($venue->slug)->toBe('admin-api-venue-updated-my')
        ->and($venue->getRawOriginal('venue_type'))->toBe('auditorium')
        ->and((string) $venue->status)->toBe('inactive')
        ->and($venue->facilities->load('facilityType')->pluck('facilityType.code')->all())->toEqualCanonicalizing([
            'women_section',
            'ablution_area',
        ])
        ->and($venue->primaryAddress()?->line1)->toBe('Auditorium API Baharu')
        ->and($venue->contactMethods)->toHaveCount(1)
        ->and($venue->contactMethods->first()?->getRawOriginal('type'))->toBe('whatsapp')
        ->and($venue->socialProfiles)->toHaveCount(1)
        ->and($venue->socialProfiles->first()?->getRawOriginal('platform'))->toBe('facebook');

    $this->putJson('/api/v1/admin/venues/'.$venueRouteKey, [
        'name' => 'Admin API Venue Updated',
        'type' => 'auditorium',
        'status' => 'inactive',
        'address' => [
            'google_maps_url' => 'https://example.com/venues/admin-api-venue-updated',
            'latitude' => 3.147,
            'longitude' => 101.694,
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.address.line1', 'Auditorium API Baharu')
        ->assertJsonPath('data.record.attributes.address.google_maps_url', fn (string $url): bool => str_contains($url, 'google.com/maps/search'))
        ->assertJsonPath('data.record.attributes.address.latitude', fn (mixed $latitude): bool => (float) $latitude === 3.147)
        ->assertJsonPath('data.record.attributes.address.longitude', fn (mixed $longitude): bool => (float) $longitude === 101.694);
});

it('surfaces venue update semantics and destructive empty-address behavior through the admin api schema', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/venues', [
        'name' => 'Admin API Venue Schema Surface',
        'type' => 'dewan',
        'status' => 'verified',
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Dewan Schema',
        ],
    ])->assertCreated();

    $schema = $this->getJson('/api/v1/admin/venues/schema?operation=update&recordKey='.$createResponse->json('data.record.route_key'))
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('name'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('type'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('status'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('address'), 'required'))->toBeFalse()
        ->and(data_get($fields->get('address'), 'clear_semantics.empty_object'))->toBe('delete_existing_address')
        ->and(data_get($fields->get('address.country_id'), 'required_on_update'))->toBeFalse()
        ->and(data_get($fields->get('facilities'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('facilities'), 'input_normalization.kind'))->toBe('facility_codes_to_relation')
        ->and(data_get($fields->get('contactMethods'), 'collection_semantics.submitted_array'))->toBe('replace_collection')
        ->and(data_get($fields->get('social_media'), 'input_normalization.handle_platforms'))->toContain('x')
        ->and(data_get($fields->get('social_media'), 'input_normalization.platform_aliases'))->toBeNull();
});

it('replaces venue collections and deletes the address on an empty object through the admin api', function () {
    ensureAdminApiMalaysiaCountryExists();

    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/venues', [
        'name' => 'Admin API Venue Collections',
        'type' => 'dewan',
        'status' => 'verified',
        'facilities' => ['parking', 'oku'],
        'address' => [
            'country_id' => ensureAdminApiMalaysiaCountryExists(),
            'line1' => 'Dewan Koleksi',
        ],
        'contactMethods' => [[
            'type' => 'phone',
            'value' => '0312345678',
            'purpose' => 'general',
            'is_public' => true,
        ]],
        'social_media' => [[
            'platform' => 'website',
            'url' => 'https://example.com/venues/admin-api-venue-collections',
        ], [
            'platform' => 'instagram',
            'handle' => 'asal_venue',
        ]],
    ])->assertCreated();

    $venueRouteKey = (string) $createResponse->json('data.record.route_key');
    $venue = withGlobalOwnerContext(
        fn (): Venue => Venue::query()->with(['contactMethods', 'socialProfiles'])->findOrFail($venueRouteKey),
    );
    $originalContactIds = $venue->contactMethods->modelKeys();
    $originalSocialMediaIds = $venue->socialProfiles->modelKeys();

    $this->putJson('/api/v1/admin/venues/'.$venueRouteKey, [
        'facilities' => ['women_section'],
        'contactMethods' => [[
            'type' => 'whatsapp',
            'value' => '+60123456789',
            'purpose' => 'support',
            'is_public' => false,
        ]],
        'social_media' => [[
            'platform' => 'facebook',
            'url' => 'https://facebook.com/admin-api-venue-collections-updated',
        ]],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.contacts.0.type', 'whatsapp')
        ->assertJsonPath('data.record.attributes.social_media.0.platform', 'facebook')
        ->assertJsonPath('data.record.attributes.social_media.0.handle', 'admin-api-venue-collections-updated')
        ->assertJsonPath('data.record.attributes.social_media.0.url', 'https://facebook.com/admin-api-venue-collections-updated');

    $venue = withGlobalOwnerContext(
        fn (): Venue => $venue->refresh()->load(['contactMethods', 'socialProfiles']),
    );

    expect($venue->facilities->load('facilityType')->pluck('facilityType.code')->all())->toBe([
        'women_section',
    ])
        ->and($venue->contactMethods)->toHaveCount(1)
        ->and($venue->contactMethods->first()?->getRawOriginal('type'))->toBe('whatsapp')
        ->and(collect($venue->contactMethods->modelKeys())->intersect($originalContactIds)->all())->toBeEmpty()
        ->and($venue->socialProfiles)->toHaveCount(1)
        ->and($venue->socialProfiles->first()?->getRawOriginal('platform'))->toBe('facebook')
        ->and($venue->socialProfiles->first()?->handle)->toBe('admin-api-venue-collections-updated')
        ->and($venue->socialProfiles->first()?->url)->toBe('https://facebook.com/admin-api-venue-collections-updated')
        ->and(collect($venue->socialProfiles->modelKeys())->intersect($originalSocialMediaIds)->all())->toBeEmpty();

    $this->putJson('/api/v1/admin/venues/'.$venueRouteKey, [
        'address' => [],
        'facilities' => null,
        'contactMethods' => null,
        'social_media' => [],
    ])->assertOk();

    $venue = withGlobalOwnerContext(
        fn (): Venue => $venue->refresh()->load(['contactMethods', 'socialProfiles']),
    );

    expect($venue->primaryAddress())->toBeNull()
        ->and($venue->facilities->load('facilityType')->pluck('facilityType.code')->all())->toBeEmpty()
        ->and($venue->contactMethods)->toBeEmpty()
        ->and($venue->socialProfiles)->toBeEmpty();
});

it('lists admin geography catalogs and exposes catalog metadata through admin write schemas', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $fixtures = ensureAdminApiSubdistrictFixtures();

    $this->getJson('/api/v1/admin/catalogs/countries')
        ->assertOk()
        ->assertJsonFragment([
            'id' => $fixtures['country_id'],
            'label' => 'Malaysia',
            'iso2' => 'MY',
            'key' => 'malaysia',
        ]);

    $this->getJson('/api/v1/admin/catalogs/states?country_id='.$fixtures['country_id'])
        ->assertOk()
        ->assertJsonFragment([
            'id' => $fixtures['state_id'],
        ]);

    $this->getJson('/api/v1/admin/catalogs/administrative-districts?state_id='.$fixtures['state_id'])
        ->assertOk()
        ->assertJsonFragment([
            'id' => $fixtures['district_area_id'],
        ]);

    $this->getJson('/api/v1/admin/catalogs/administrative-subdivisions?administrative_district='.$fixtures['district_area_id'])
        ->assertOk()
        ->assertJsonFragment([
            'id' => $fixtures['subdivision_area_id'],
            'label' => $fixtures['subdistrict_name'],
        ]);

    $institutionSchema = $this->getJson('/api/v1/admin/institutions/schema?operation=create')
        ->assertOk()
        ->json('data.schema.catalogs');

    $institutionCatalogs = collect(is_array($institutionSchema) ? $institutionSchema : [])->keyBy('field');

    expect($institutionCatalogs->get('address.country_id')['endpoint'] ?? null)->toBe('/api/v1/admin/catalogs/countries')
        ->and($institutionCatalogs->get('address.area_assignments.administrative_district')['query']['country_id'] ?? null)->toBe('{address.country_id}')
        ->and($institutionCatalogs->get('address.area_assignments.administrative_subdivision')['query']['administrative_district'] ?? null)->toBe('{address.area_assignments.administrative_district}');

    $addressAreaSchema = $this->getJson('/api/v1/admin/address-areas/schema?operation=create')
        ->assertOk()
        ->json('data.schema.catalogs');

    $addressAreaCatalogs = collect(is_array($addressAreaSchema) ? $addressAreaSchema : [])->keyBy('field');

    expect($addressAreaCatalogs->get('country_id')['endpoint'] ?? null)->toBe('/api/v1/admin/catalogs/countries');
});

it('lists admin city catalog options scoped by state', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $fixtures = ensureAdminApiSubdistrictFixtures();
    $city = City::query()->create([
        'state_id' => $fixtures['state_id'],
        'country_id' => $fixtures['country_id'],
        'name' => 'Admin API Catalog City',
    ]);

    $this->getJson('/api/v1/admin/catalogs/cities?state_id='.$fixtures['state_id'])
        ->assertOk()
        ->assertJsonFragment([
            'id' => (string) $city->getKey(),
            'label' => 'Admin API Catalog City',
        ]);
});

it('exposes admin reference write schema and can create and update references through the api', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $this->getJson('/api/v1/admin/references/meta')
        ->assertOk()
        ->assertJsonPath('data.resource.key', 'references')
        ->assertJsonPath('data.resource.write_support.schema', true)
        ->assertJsonPath('data.resource.write_support.store', true)
        ->assertJsonPath('data.resource.write_support.update', true)
        ->assertJsonPath('data.resource.api_routes.collection', '/api/v1/admin/references')
        ->assertJsonPath('data.resource.api_routes.schema', '/api/v1/admin/references/schema');

    $this->getJson('/api/v1/admin/references/schema?operation=create')
        ->assertOk()
        ->assertJsonPath('data.schema.resource_key', 'references')
        ->assertJsonPath('data.schema.method', 'POST')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/references')
        ->assertJsonPath('data.schema.content_type', 'multipart/form-data')
        ->assertJsonPath('data.schema.defaults.type', 'book');

    Language::query()->firstOrCreate(
        ['code' => 'ms'],
        ['name' => 'Malay', 'native' => 'Bahasa Melayu', 'dir' => 'ltr'],
    );

    $author = Person::factory()->create([
        'name' => 'Admin API Author',
        'status' => 'verified',
    ]);

    $createResponse = $this->postJson('/api/v1/admin/references', [
        'title' => 'Admin API Reference',
        'author_ids' => [(string) $author->getKey()],
        'type' => 'book',
        'publication_year' => 2024,
        'publisher' => 'Admin API Press',
        'isbn' => '978-0-306-40615-7',
        'language' => 'ms',
        'url' => 'https://example.com/references/admin-api-reference',
        'description' => 'Admin API reference description.',
        'status' => 'verified',
        'social_media' => [
            [
                'platform' => 'website',
                'url' => 'https://example.com/references/admin-api-reference',
            ],
        ],
    ])->assertCreated();

    $referenceRouteKey = (string) $createResponse->json('data.record.route_key');
    $reference = withGlobalOwnerContext(
        fn (): Reference => Reference::query()->with('socialProfiles')->where('slug', $referenceRouteKey)->firstOrFail(),
    );
    $referenceId = (string) $reference->getKey();

    expect($reference->title)->toBe('Admin API Reference')
        ->and($reference->slug)->toBe('admin-api-reference')
        ->and($reference->record_kind)->toBe('work')
        ->and($reference->isbn)->toBe('9780306406157')
        ->and($reference->language)->toBe('ms')
        ->and($reference->url)->toBe('https://example.com/references/admin-api-reference')
        ->and($reference->status)->toBe(ReferenceStatus::Verified)
        ->and($reference->published_at)->not->toBeNull()
        ->and($reference->status)->toBeIn([ReferenceStatus::Verified, ReferenceStatus::Pending])
        ->and($reference->authorIdsValue())->toBe([(string) $author->getKey()])
        ->and($reference->socialProfiles)->toHaveCount(1)
        ->and($reference->socialProfiles->first()?->platform)->toBe('website');

    $this->getJson('/api/v1/admin/references/'.$referenceRouteKey)
        ->assertOk()
        ->assertJsonPath('data.record.route_key', $referenceRouteKey)
        ->assertJsonPath('data.record.attributes.slug', 'admin-api-reference')
        ->assertJsonPath('data.record.attributes.author_ids', [(string) $author->getKey()])
        ->assertJsonPath('data.record.attributes.authors.0.name', 'Admin API Author');

    $this->getJson('/api/v1/admin/references/'.$referenceId)->assertNotFound();

    $this->getJson('/api/v1/admin/references/schema?operation=update&recordKey='.$referenceRouteKey)
        ->assertOk()
        ->assertJsonPath('data.schema.method', 'PUT')
        ->assertJsonPath('data.schema.endpoint', '/api/v1/admin/references/'.$referenceRouteKey)
        ->assertJsonPath('data.schema.defaults.title', 'Admin API Reference');

    $editor = Person::factory()->create([
        'name' => 'Admin API Editor',
        'status' => 'verified',
    ]);

    $this->putJson('/api/v1/admin/references/'.$referenceRouteKey, [
        'title' => 'Admin API Reference Updated',
        'author_ids' => [(string) $editor->getKey()],
        'type' => 'article',
        'publication_year' => null,
        'publisher' => 'Admin API Review',
        'description' => 'Updated admin API reference description.',
        'status' => 'inactive',
        'social_media' => [
            [
                'platform' => 'youtube',
                'url' => 'https://youtube.com/watch?v=admin-api-reference-updated',
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.title', 'Admin API Reference Updated')
        ->assertJsonPath('data.record.attributes.slug', 'admin-api-reference-updated')
        ->assertJsonPath('data.record.attributes.type', 'article')
        ->assertJsonPath('data.record.attributes.author_ids', [(string) $editor->getKey()])
        ->assertJsonPath('data.record.attributes.authors.0.name', 'Admin API Editor');

    $reference = withGlobalOwnerContext(
        fn (): Reference => $reference->refresh()->load('socialProfiles'),
    );

    expect($reference->title)->toBe('Admin API Reference Updated')
        ->and($reference->slug)->toBe('admin-api-reference-updated')
        ->and($reference->type)->toBe('article')
        ->and($reference->year)->toBeNull()
        ->and($reference->publisher)->toBe('Admin API Review')
        ->and($reference->status)->toBe(ReferenceStatus::Inactive)
        ->and($reference->socialProfiles)->toHaveCount(1)
        ->and($reference->socialProfiles->first()?->platform)->toBe('youtube');

    $this->getJson('/api/v1/admin/references/'.$reference->getRouteKey())
        ->assertOk()
        ->assertJsonPath('data.record.route_key', 'admin-api-reference-updated')
        ->assertJsonPath('data.record.attributes.slug', 'admin-api-reference-updated');
});

it('surfaces reference update semantics and social-media normalization rules through the admin api schema', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $createResponse = $this->postJson('/api/v1/admin/references', [
        'title' => 'Admin API Reference Schema Surface',
        'type' => 'book',
        'status' => 'verified',
    ])->assertCreated();

    $schema = $this->getJson('/api/v1/admin/references/schema?operation=update&recordKey='.$createResponse->json('data.record.route_key'))
        ->assertOk()
        ->json('data.schema');

    $fields = collect($schema['fields'] ?? [])->keyBy('name');

    expect(data_get($fields->get('author_ids'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('author_ids'), 'collection_semantics.submitted_array'))->toBe('replace_relation_sync')
        ->and(data_get($fields->get('language'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('language'), 'normalization.empty_string_at_mutation_layer'))->toBe('null')
        ->and(data_get($fields->get('publication_year'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('publisher'), 'clear_semantics.explicit_null'))->toBe('clear_to_null')
        ->and(data_get($fields->get('social_media'), 'collection_semantics.explicit_null'))->toBe('clear_collection')
        ->and(data_get($fields->get('social_media'), 'collection_semantics.submitted_array'))->toBe('replace_collection')
        ->and(data_get($fields->get('social_media'), 'input_normalization.handle_platforms'))->toContain('x')
        ->and(data_get($fields->get('social_media'), 'input_normalization.platform_aliases'))->toBeNull();
});

it('clears normalized reference scalars and replaces canonicalized social media through the admin api', function () {
    $admin = adminApiUser('super_admin');
    Sanctum::actingAs($admin);

    $oldAuthor = Person::factory()->create([
        'name' => 'Penulis Lama',
        'status' => 'verified',
    ]);

    $createResponse = $this->postJson('/api/v1/admin/references', [
        'title' => 'Admin API Reference Collections',
        'author_ids' => [(string) $oldAuthor->getKey()],
        'type' => 'book',
        'publication_year' => '2024',
        'publisher' => 'Penerbit Lama',
        'status' => 'verified',
        'social_media' => [[
            'platform' => 'website',
            'url' => 'https://example.com/references/admin-api-reference-collections',
        ], [
            'platform' => 'instagram',
            'handle' => 'asal_reference',
        ]],
    ])->assertCreated();

    $referenceRouteKey = (string) $createResponse->json('data.record.route_key');
    $reference = withGlobalOwnerContext(
        fn (): Reference => Reference::query()->with('socialProfiles')->where('slug', $referenceRouteKey)->firstOrFail(),
    );
    $originalSocialMediaIds = $reference->socialProfiles->modelKeys();

    $this->putJson('/api/v1/admin/references/'.$referenceRouteKey, [
        'title' => 'Admin API Reference Collections Updated',
        'author_ids' => null,
        'type' => 'book',
        'publication_year' => '',
        'publisher' => '',
        'status' => 'verified',
        'social_media' => [[
            'platform' => 'youtube',
            'url' => 'https://youtube.com/admin-api-reference-collections-updated',
        ]],
    ])->assertOk()
        ->assertJsonPath('data.record.attributes.title', 'Admin API Reference Collections Updated')
        ->assertJsonPath('data.record.attributes.author_ids', [])
        ->assertJsonPath('data.record.attributes.authors', [])
        ->assertJsonPath('data.record.attributes.publication_year', null)
        ->assertJsonPath('data.record.attributes.publisher', null)
        ->assertJsonPath('data.record.attributes.social_media.0.platform', 'youtube')
        ->assertJsonPath('data.record.attributes.social_media.0.handle', 'admin-api-reference-collections-updated')
        ->assertJsonPath('data.record.attributes.social_media.0.url', 'https://youtube.com/admin-api-reference-collections-updated');

    $reference = withGlobalOwnerContext(
        fn (): Reference => $reference->refresh()->load('socialProfiles'),
    );

    $updatedReferenceRouteKey = (string) $reference->getRouteKey();

    expect($reference->authorIdsValue())->toBeEmpty()
        ->and($reference->year)->toBeNull()
        ->and($reference->publisher)->toBeNull()
        ->and($reference->socialProfiles)->toHaveCount(1)
        ->and($reference->socialProfiles->first()?->getRawOriginal('platform'))->toBe('youtube')
        ->and($reference->socialProfiles->first()?->handle)->toBe('admin-api-reference-collections-updated')
        ->and($reference->socialProfiles->first()?->url)->toBe('https://youtube.com/admin-api-reference-collections-updated')
        ->and(collect($reference->socialProfiles->modelKeys())->intersect($originalSocialMediaIds)->all())->toBeEmpty();

    $this->putJson('/api/v1/admin/references/'.$updatedReferenceRouteKey, [
        'title' => 'Admin API Reference Collections Updated',
        'type' => 'book',
        'status' => 'verified',
        'social_media' => null,
    ])->assertOk();

    expect(withGlobalOwnerContext(fn (): Reference => $reference->fresh()->load('socialProfiles'))->socialProfiles)->toBeEmpty();
});
