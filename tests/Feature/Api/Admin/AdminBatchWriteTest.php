<?php

use AIArmada\Events\Features\Venues\Models\FacilityType;
use App\Features\Persons\Models\Person;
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

it('batch-creates admin resource records and returns per-row results', function () {
    $admin = adminApiUser('super_admin');
    ensureAdminApiMalaysiaCountryExists();

    Sanctum::actingAs($admin);

    $person1 = Person::factory()->create([
        'name' => 'Batch API Person One',
        'status' => 'verified',
    ]);

    $person2 = Person::factory()->create([
        'name' => 'Batch API Person Two',
        'status' => 'verified',
    ]);

    $response = $this->postJson('/api/v1/admin/people/batch', [
        'items' => [
            [
                'external_row_id' => 'row-A',
                'payload' => [
                    'name' => 'Batch Created Person Alpha',
                    'gender' => 'male',
                    'status' => 'verified',
                    'address' => ['country_id' => ensureAdminApiMalaysiaCountryExists()],
                ],
            ],
            [
                'external_row_id' => 'row-B',
                'payload' => [
                    'name' => 'Batch Created Person Beta',
                    'gender' => 'female',
                    'status' => 'verified',
                    'address' => ['country_id' => ensureAdminApiMalaysiaCountryExists()],
                ],
            ],
        ],
    ]);

    $response->assertCreated();

    expect($response->json('data.summary.total'))->toBe(2)
        ->and($response->json('data.summary.created'))->toBe(2)
        ->and($response->json('data.summary.validation_failed'))->toBe(0)
        ->and($response->json('data.summary.errors'))->toBe(0);

    $results = $response->json('data.results');

    expect($results)->toHaveCount(2)
        ->and($results[0]['status'])->toBe('created')
        ->and($results[0]['external_row_id'])->toBe('row-A')
        ->and($results[1]['status'])->toBe('created')
        ->and($results[1]['external_row_id'])->toBe('row-B');

    $this->assertDatabaseHas('persons', ['name' => 'Batch Created Person Alpha']);
    $this->assertDatabaseHas('persons', ['name' => 'Batch Created Person Beta']);
});

it('batch-creates records and returns per-row validation errors without rolling back successes', function () {
    $admin = adminApiUser('super_admin');
    ensureAdminApiMalaysiaCountryExists();

    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/v1/admin/people/batch', [
        'items' => [
            [
                'external_row_id' => 'row-ok',
                'payload' => [
                    'name' => 'Batch Valid Person',
                    'gender' => 'male',
                    'status' => 'verified',
                    'address' => ['country_id' => ensureAdminApiMalaysiaCountryExists()],
                ],
            ],
            [
                'external_row_id' => 'row-fail',
                'payload' => [
                    // Missing required name
                    'gender' => 'male',
                    'status' => 'verified',
                ],
            ],
        ],
    ]);

    $response->assertCreated();

    expect($response->json('data.summary.total'))->toBe(2)
        ->and($response->json('data.summary.created'))->toBe(1)
        ->and($response->json('data.summary.validation_failed'))->toBe(1);

    $results = collect($response->json('data.results'));

    $okResult = $results->firstWhere('external_row_id', 'row-ok');
    $failResult = $results->firstWhere('external_row_id', 'row-fail');

    expect($okResult['status'])->toBe('created')
        ->and($failResult['status'])->toBe('validation_failed')
        ->and($failResult['errors'])->toBeArray();

    $this->assertDatabaseHas('persons', ['name' => 'Batch Valid Person']);
});

it('batch-creates records with validate_only and returns previews without persisting', function () {
    $admin = adminApiUser('super_admin');
    ensureAdminApiMalaysiaCountryExists();

    Sanctum::actingAs($admin);

    $response = $this->postJson('/api/v1/admin/people/batch?validate_only=1', [
        'items' => [
            [
                'payload' => [
                    'name' => 'Dry Run Person',
                    'gender' => 'male',
                    'status' => 'verified',
                    'address' => ['country_id' => ensureAdminApiMalaysiaCountryExists()],
                ],
            ],
        ],
    ]);

    $response->assertOk();

    expect($response->json('data.validate_only'))->toBeTrue()
        ->and($response->json('data.results.0.status'))->toBe('preview');

    $this->assertDatabaseMissing('persons', ['name' => 'Dry Run Person']);
});

it('batch-updates admin resource records and returns per-row results', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $person1 = Person::factory()->create([
        'name' => 'Batch Update Person One',
        'status' => 'pending',
    ]);

    $person2 = Person::factory()->create([
        'name' => 'Batch Update Person Two',
        'status' => 'pending',
    ]);

    $response = $this->putJson('/api/v1/admin/people/batch', [
        'items' => [
            [
                'record_key' => (string) $person1->getKey(),
                'external_row_id' => 'update-A',
                'payload' => [
                    'name' => 'Batch Updated Person One',
                    'gender' => 'male',
                    'status' => 'verified',
                ],
            ],
            [
                'record_key' => (string) $person2->getKey(),
                'external_row_id' => 'update-B',
                'payload' => [
                    'name' => 'Batch Updated Person Two',
                    'gender' => 'female',
                    'status' => 'verified',
                ],
            ],
        ],
    ]);

    $response->assertOk();

    expect($response->json('data.summary.total'))->toBe(2)
        ->and($response->json('data.summary.updated'))->toBe(2)
        ->and($response->json('data.summary.validation_failed'))->toBe(0)
        ->and($response->json('data.summary.not_found'))->toBe(0);

    $results = $response->json('data.results');

    expect($results)->toHaveCount(2)
        ->and($results[0]['status'])->toBe('updated')
        ->and($results[0]['external_row_id'])->toBe('update-A')
        ->and($results[1]['status'])->toBe('updated')
        ->and($results[1]['external_row_id'])->toBe('update-B');

    $this->assertDatabaseHas('persons', ['name' => 'Batch Updated Person One']);
    $this->assertDatabaseHas('persons', ['name' => 'Batch Updated Person Two']);
});

it('batch-updates returns not_found for missing record keys', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $response = $this->putJson('/api/v1/admin/people/batch', [
        'items' => [
            [
                'record_key' => '00000000-0000-0000-0000-000000000000',
                'payload' => [
                    'name' => 'Ghost Person',
                    'gender' => 'male',
                    'status' => 'verified',
                ],
            ],
        ],
    ]);

    $response->assertOk();

    expect($response->json('data.summary.not_found'))->toBe(1)
        ->and($response->json('data.results.0.status'))->toBe('not_found');
});

it('batch-updates returns error for items missing record_key', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $response = $this->putJson('/api/v1/admin/people/batch', [
        'items' => [
            [
                'payload' => [
                    'name' => 'No Key Person',
                    'gender' => 'male',
                    'status' => 'verified',
                ],
            ],
        ],
    ]);

    $response->assertOk();

    expect($response->json('data.results.0.status'))->toBe('error');
});

it('rejects batch operations on non-writable resources', function () {
    $admin = adminApiUser('super_admin');

    Sanctum::actingAs($admin);

    $this->postJson('/api/v1/admin/users/batch', [
        'items' => [['payload' => ['name' => 'Test']]],
    ])->assertNotFound();
});

it('rejects invalid admin batch sizes and shapes before processing', function (array $payload) {
    Sanctum::actingAs(adminApiUser('super_admin'));

    $this->postJson('/api/v1/admin/people/batch', $payload)->assertUnprocessable();
    $this->putJson('/api/v1/admin/people/batch', $payload)->assertUnprocessable();
})->with([
    'missing items' => [[]],
    'empty items' => [['items' => []]],
    'oversized batch' => [['items' => array_fill(0, 101, ['payload' => []])]],
    'non-list items' => [['items' => ['row' => ['payload' => []]]]],
    'scalar row' => [['items' => ['invalid']]],
]);

it('rejects unauthenticated batch create requests', function () {
    $this->postJson('/api/v1/admin/people/batch', [
        'items' => [['payload' => ['name' => 'Test']]],
    ])->assertUnauthorized();
});

it('rejects unauthenticated batch update requests', function () {
    $this->putJson('/api/v1/admin/people/batch', [
        'items' => [['record_key' => 'some-key', 'payload' => ['name' => 'Test']]],
    ])->assertUnauthorized();
});

it('creates edition and part references with an explicit parent through the admin api', function () {
    Sanctum::actingAs(adminApiUser('super_admin'));

    Language::query()->firstOrCreate(
        ['code' => 'ar'],
        ['name' => 'Arabic', 'native' => 'العربية', 'dir' => 'rtl'],
    );

    $work = Reference::factory()->create(['title' => 'Edition API Work', 'type' => 'book', 'status' => 'verified']);

    $editionResponse = $this->postJson('/api/v1/admin/references', [
        'title' => $work->title,
        'type' => 'book',
        'record_kind' => 'edition',
        'parent_id' => $work->id,
        'edition_number' => 3,
        'publisher' => 'Edition Press',
        'publication_year' => 2024,
        'isbn' => '9780306406157',
        'language' => 'ar',
        'url' => 'https://example.com/edition-api-work',
        'status' => 'verified',
    ])->assertCreated();
    $edition = withGlobalOwnerContext(fn (): Reference => Reference::query()->where('slug', $editionResponse->json('data.record.route_key'))->firstOrFail());

    expect($edition->parent_id)->toBe((string) $work->id)
        ->and($edition->record_kind)->toBe('edition')
        ->and($edition->edition_number)->toBe(3)
        ->and($edition->isbn)->toBe('9780306406157')
        ->and($edition->socialProfiles()->count())->toBe(0);

    $partResponse = $this->postJson('/api/v1/admin/references', [
        'title' => $work->title,
        'type' => 'book',
        'record_kind' => 'part',
        'parent_id' => $edition->id,
        'part_type' => 'volume',
        'part_number' => '2',
        'status' => 'verified',
    ])->assertCreated();
    $part = withGlobalOwnerContext(fn (): Reference => Reference::query()->where('slug', $partResponse->json('data.record.route_key'))->firstOrFail());

    expect($part->parent_id)->toBe((string) $edition->id)
        ->and($part->isPart())->toBeTrue()
        ->and($part->displayTitle())->toContain('Edition API Work', 'Cetakan 3', 'Jilid 2');
});

it('returns 422 for invalid reference bibliographic inputs through the admin api', function (string $field, mixed $value) {
    Sanctum::actingAs(adminApiUser('super_admin'));

    $this->postJson('/api/v1/admin/references', [
        'title' => 'Invalid Bibliographic Reference',
        'type' => 'book',
        'status' => 'verified',
        $field => $value,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'ISBN checksum' => ['isbn', '9780306406158'],
    'edition number' => ['edition_number', 0],
    'language length' => ['language', 'long-language-code'],
    'URL scheme' => ['url', 'ftp://example.com/reference'],
    'year format' => ['publication_year', 'not-a-year'],
]);
