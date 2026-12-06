<?php

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use App\Features\DonationChannels\Models\DonationChannel;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\EventListPayloadPresenter;
use App\Features\Institutions\Api\Enums\InstitutionNameType;
use App\Features\Institutions\Api\Enums\InstitutionType;
use App\Features\Institutions\Api\InstitutionCards;
use App\Features\Institutions\Api\InstitutionSearchCache;
use App\Features\Institutions\EntryPoints\Http\InstitutionDirectoryController;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Features\Persons\Api\PersonSearchCache;
use App\Features\Persons\Api\PersonWorkflow;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3).'/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

it('searches persons api by formatted title parts used on the public directory', function () {
    $matchingPerson = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($matchingPerson);

    $otherPerson = Person::factory()->create([
        'name' => 'Fatimah Binti Omar',
        'status' => 'verified',
    ]);

    $response = $this->getJson('/api/v1/persons?search='.urlencode('aisyah'))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toContain((string) $matchingPerson->id)
        ->not->toContain((string) $otherPerson->id);
});

it('falls back to local person and institution search on the frontend unified search api when typesense fails', function () {
    $institution = Institution::factory()->create([
        'name' => 'Masjid Nur Hikmah',
        'status' => 'verified',
    ]);

    $person = Person::factory()->create([
        'name' => 'Nur Hikmah Hassan',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);
    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(PersonSearchService::class, fn (): PersonSearchService => new class(app(PersonWorkflow::class), app(PersonSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $this->app->bind(InstitutionSearchService::class, fn (): InstitutionSearchService => new class(app(InstitutionSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends InstitutionSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $response = $this->getJson('/api/v1/search?search='.urlencode('Nur Hikmah'))
        ->assertOk();

    expect(collect($response->json('data.persons.items'))->pluck('id')->all())
        ->toContain((string) $person->id)
        ->and(collect($response->json('data.institutions.items'))->pluck('id')->all())
        ->toContain((string) $institution->id);
});

it('returns full unified search totals while limiting person and institution previews', function () {
    foreach (range(1, 6) as $index) {
        $person = Person::factory()->create([
            'name' => sprintf('Audit Search Total Person %d', $index),
            'status' => 'verified',
        ]);

        app(PersonSearchService::class)->syncPersonRecord($person);

        Institution::factory()->create([
            'name' => sprintf('Audit Search Total Institution %d', $index),
            'status' => 'verified',
        ]);
    }

    Person::factory()->create([
        'name' => 'Other Search Person',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Other Search Institution',
        'status' => 'verified',
    ]);

    $response = $this->getJson('/api/v1/search?search='.urlencode('Audit Search Total'))
        ->assertOk();

    expect($response->json('data.persons.total'))->toBe(6)
        ->and($response->json('data.institutions.total'))->toBe(6)
        ->and($response->json('data.persons.items'))->toHaveCount(4)
        ->and($response->json('data.institutions.items'))->toHaveCount(4);
});

it('uses the same fuzzy person and institution resolution in the unified search api as the directory endpoints', function () {
    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Al Hidayah',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);

    $personDirectoryResponse = $this->getJson('/api/v1/persons?search='.urlencode('Aisyh'))
        ->assertOk();
    $personUnifiedResponse = $this->getJson('/api/v1/search?search='.urlencode('Aisyh'))
        ->assertOk();

    expect(collect($personDirectoryResponse->json('data'))->pluck('id')->all())
        ->toContain((string) $person->id)
        ->and(collect($personUnifiedResponse->json('data.persons.items'))->pluck('id')->all())
        ->toContain((string) $person->id);

    $institutionDirectoryResponse = $this->getJson('/api/v1/institutions?search='.urlencode('Hidayh'))
        ->assertOk();
    $institutionUnifiedResponse = $this->getJson('/api/v1/search?search='.urlencode('Hidayh'))
        ->assertOk();

    expect(collect($institutionDirectoryResponse->json('data'))->pluck('id')->all())
        ->toContain((string) $institution->id)
        ->and(collect($institutionUnifiedResponse->json('data.institutions.items'))->pluck('id')->all())
        ->toContain((string) $institution->id);
});

it('falls back to local person directory search when typesense fails', function () {
    $person = Person::factory()->create([
        'name' => 'Aisyah Binti Hassan',
        'status' => 'verified',
    ]);

    app(PersonSearchService::class)->syncPersonRecord($person);
    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(PersonSearchService::class, fn (): PersonSearchService => new class(app(PersonWorkflow::class), app(PersonSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends PersonSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $this->getJson('/api/v1/persons?search='.urlencode('aisyah'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $person->id);
});

it('falls back to database institution directory search when typesense fails', function () {
    $institution = Institution::factory()
        ->create([
            'name' => 'Masjid Sultan Salahuddin Abdul Aziz Shah',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'Masjid Biru',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(InstitutionSearchService::class, fn (): InstitutionSearchService => new class(app(InstitutionSearchCache::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends InstitutionSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $this->getJson('/api/v1/institutions?search='.urlencode('Masjid Biru'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $institution->id);
});

it('serializes event list payloads with card image metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'status' => 'verified',
    ]);

    $event = Event::factory()->for($institution)->create([
        'title' => 'Poster API Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $event->addMedia(fakeGeneratedImageUpload('event-poster.jpg', 1200, 1600))
        ->toMediaCollection('poster');

    $item = app(EventListPayloadPresenter::class)
        ->forEvent($event->fresh(['institution.media', 'venue', 'persons.media', 'keyPeople.person']))
        ->toArray();

    expect(data_get($item, 'has_poster'))->toBeTrue()
        ->and(data_get($item, 'poster_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'card_image_url'))->toBeString()->not->toBe('');
});

it('returns card image metadata on public events index responses', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'type' => 'masjid',
        'status' => 'verified',
    ]);

    $posterEvent = Event::factory()->for($institution)->create([
        'title' => 'Home Poster Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDay(),
    ]);

    $posterEvent->addMedia(fakeGeneratedImageUpload('home-poster.jpg', 1200, 1600))
        ->toMediaCollection('poster');

    $person = Person::factory()->create([
        'gender' => 'male',
    ]);
    $posterEvent->persons()->attach($person);

    $placeholderEvent = Event::factory()->create([
        'title' => 'Home Placeholder Event',
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(2),
    ]);

    $posterResponse = $this->getJson('/api/v1/events?include=institution,venue,persons&filter[search]=Home%20Poster%20Event&per_page=1')
        ->assertOk();
    $placeholderResponse = $this->getJson('/api/v1/events?include=institution,venue,persons&filter[search]=Home%20Placeholder%20Event&per_page=1')
        ->assertOk();

    $posterItem = $posterResponse->json('data.0');

    expect($posterResponse->json('data.0.has_poster'))->toBeTrue()
        ->and($posterResponse->json('data.0.card_image_url'))->toBeString()->not->toBe('')
        ->and($posterResponse->json('data.0.poster_url'))->toBeString()->not->toBe('')
        ->and(array_keys($posterItem))->not->toContain('media', 'references', 'key_people')
        ->and(data_get($posterItem, 'institution.media'))->toBeNull()
        ->and(data_get($posterItem, 'institution.type'))->toBe('masjid')
        ->and(data_get($posterItem, 'persons.0.id'))->toBe((string) $person->getKey())
        ->and(data_get($posterItem, 'persons.0.gender'))->toBe('male')
        ->and(data_get($posterItem, 'persons.0.pivot'))->toBeNull()
        ->and($placeholderResponse->json('data.0.has_poster'))->toBeFalse()
        ->and($placeholderResponse->json('data.0.card_image_url'))->toContain('images/placeholders/event-wide-v1.jpg')
        ->and($placeholderResponse->json('data.0.poster_url'))->toBeNull();
});

it('serializes institution directory payloads with card media aliases for mobile clients', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();
    $user = User::factory()->create();

    $institution = Institution::factory()->create([
        'name' => 'Masjid API Directory',
        'type' => 'masjid',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        'country_id' => $malaysiaId,
    ]);

    $institution->addMedia(fakeGeneratedImageUpload('directory-logo.jpg', 640, 640))
        ->toMediaCollection('logo');

    $institution->addMedia(fakeGeneratedImageUpload('directory-cover.jpg', 1600, 900))
        ->toMediaCollection('cover');

    Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => 'public',
        'starts_at' => now()->addDays(3),
    ]);

    $user->follow($institution);

    $directoryInstitution = $institution->fresh(['addresses.country', 'media']);

    expect($directoryInstitution)->not->toBeNull();

    $directoryInstitution?->forceFill([
        'events_count' => withGlobalOwnerContext(fn () => Event::query()
            ->where('institution_id', $institution->getKey())
            ->whereNotNull('events.published_at')
            ->whereIn('events.status', Event::PUBLIC_STATUSES)
            ->where('events.visibility', EventVisibility::Public)
            ->count()),
    ]);

    $item = app(InstitutionCards::class)->forId((string) $directoryInstitution->getKey(), (string) $user->getKey());

    expect(data_get($item, 'display_name'))->toBe($institution->display_name)
        ->and(data_get($item, 'type'))->toBe('masjid')
        ->and(data_get($item, 'events_count'))->toBe(1)
        ->and(data_get($item, 'public_image_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'logo_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'is_following'))->toBeTrue()
        ->and($item)->toHaveKey('location')
        ->and($item)->not->toHaveKey('event_count')
        ->and($item)->not->toHaveKey('image_url')
        ->and($item)->not->toHaveKey('location_text');
});

it('returns authenticated follow state in the frontend institution api', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    $user = User::factory()->create();

    $institution = Institution::factory()->create([
        'name' => 'Masjid Follow Institution',
        'status' => 'verified',
    ]);

    $user->follow($institution);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['search' => 'Masjid Follow Institution']))
        ->assertOk()
        ->assertJsonPath('data.0.is_following', true);
});

it('reads follow state from the configured engagement follows table', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    $user = User::factory()->create();

    $institution = Institution::factory()->create([
        'name' => 'Configured Follow Table Institution',
        'status' => 'verified',
    ]);
    $person = Person::factory()->create([
        'name' => 'Configured Follow Table Person',
        'status' => 'verified',
    ]);
    $reference = Reference::factory()->create([
        'title' => 'Configured Follow Table Reference',
        'status' => 'verified',
    ]);

    $overrideTable = 'engagement_follows_config_override';

    Schema::create($overrideTable, function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('follower_type');
        $table->uuid('follower_id');
        $table->string('followable_type');
        $table->uuid('followable_id');
        $table->string('status');
        $table->string('owner_type')->nullable();
        $table->uuid('owner_id')->nullable();
        $table->timestamps();
    });

    foreach ([$institution, $person, $reference] as $subject) {
        DB::table($overrideTable)->insert([
            'id' => (string) Str::uuid(),
            'follower_type' => (new User)->getMorphClass(),
            'follower_id' => $user->getKey(),
            'followable_type' => $subject->getMorphClass(),
            'followable_id' => $subject->getKey(),
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    config()->set('engagement.database.tables.follows', $overrideTable);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.following.total', 1);

    $this->getJson(route('api.client.persons.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.following.total', 1);

    $this->getJson(route('api.client.references.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.following.total', 1);
});

it('returns the total followed institution count for the full institution query, not just the current page', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    $user = User::factory()->create();

    $followedInstitutions = Institution::factory()->count(3)->create([
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Unfollowed Institution',
        'status' => 'verified',
    ]);

    foreach ($followedInstitutions as $institution) {
        $user->follow($institution);
    }

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['per_page' => 1]))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 4)
        ->assertJsonPath('meta.following.total', 3);
});

it('supports server-side filtering to only followed institutions in the frontend institution api', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    $user = User::factory()->create();

    $followedInstitution = Institution::factory()->create([
        'name' => 'Followed Institution Only',
        'status' => 'verified',
    ]);

    Institution::factory()->create([
        'name' => 'Not Followed Institution',
        'status' => 'verified',
    ]);

    $user->follow($followedInstitution);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $followedInstitution->slug)
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.following.total', 1);
});

it('returns enum-backed institution type filters and supports server-side type filtering in the frontend institution api', function () {
    $masjid = Institution::factory()->create([
        'name' => 'Masjid Type Filter Match',
        'status' => 'verified',
        'type' => InstitutionType::Masjid,
    ]);

    Institution::factory()->create([
        'name' => 'Surau Type Filter Miss',
        'status' => 'verified',
        'type' => InstitutionType::Surau,
    ]);

    $response = $this->getJson(route('api.client.institutions.index', ['type' => InstitutionType::Masjid->value]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $masjid->slug)
        ->assertJsonPath('meta.pagination.total', 1);

    expect($response->json('meta.types'))->toBe(array_map(
        static fn (InstitutionType $type): array => [
            'value' => $type->value,
            'label' => $type->getLabel(),
        ],
        InstitutionType::cases(),
    ));
});

it('bumps the institution directory cache version when institution records change', function () {
    $institution = Institution::factory()
        ->create([
            'name' => 'Institution Cache Version',
            'status' => 'verified',
        ]);

    $institution->names()->create([
        'name_type' => InstitutionNameType::Nickname,
        'full_name' => 'ICV',
        'language_code' => 'ms',
        'is_primary' => true,
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $institution->names()->updateOrCreate(
        ['name_type' => InstitutionNameType::Nickname],
        ['full_name' => 'ICV Updated', 'language_code' => 'ms', 'is_primary' => true]
    );
    $institution->touch();

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($initialVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('serves the institution directory cache metadata without requiring country timestamps', function () {
    ensureFrontendApiMalaysiaCountryExists();

    Institution::factory()->create([
        'name' => 'Institution Cache Metadata',
        'status' => 'verified',
    ]);

    $response = $this->getJson(route('api.client.institutions.index'))
        ->assertOk();

    expect($response->json('meta.cache.version'))->toBeString()->not->toBe('');
});

it('serves the person directory cache metadata without requiring country timestamps', function () {
    ensureFrontendApiMalaysiaCountryExists();

    Person::factory()->create([
        'name' => 'Person Cache Metadata',
        'status' => 'verified',
    ]);

    $response = $this->getJson(route('api.client.persons.index'))
        ->assertOk();

    expect($response->json('meta.cache.version'))->toBeString()->not->toBe('');
});

it('bumps the institution directory cache version when institution media changes', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Media',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $institution->addMedia(fakeGeneratedImageUpload('institution-cache-logo.jpg', 800, 800))
        ->toMediaCollection('logo');

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('bumps the institution directory cache version when institution addresses change', function () {
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Address',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    syncPrimaryAddressForTest($institution, [
        'country_id' => $malaysiaId,
        'line1' => 'Alamat Direktori Baharu',
    ]);

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('bumps the institution directory cache version when public institution events change', function () {
    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Event',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    Event::factory()->for($institution)->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
    ]);

    $updatedVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('keeps placeholder institution imagery when no real media exists', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');
    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Masjid Tanpa Media',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        'country_id' => $malaysiaId,
    ]);

    $directoryInstitution = $institution->fresh(['addresses.country', 'media']);

    expect($directoryInstitution)->not->toBeNull();

    $item = app(InstitutionCards::class)->forId((string) $directoryInstitution->getKey());

    expect(data_get($item, 'cover_url'))->toBeNull()
        ->and(data_get($item, 'logo_url'))->toBeString()->toContain('/images/placeholders/institution.png')
        ->and(data_get($item, 'public_image_url'))->toBe(data_get($item, 'logo_url'))
        ->and($item)->not->toHaveKey('image_url');
});

it('exposes the institution public image url in the frontend institution detail payload', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $institution = Institution::factory()->create([
        'name' => 'Masjid Detail API',
        'type' => 'masjid',
        'status' => 'verified',
    ]);

    $institution->addMedia(fakeGeneratedImageUpload('detail-logo.jpg', 800, 800))
        ->toMediaCollection('logo');

    $response = $this->getJson(route('api.client.institutions.show', ['institutionKey' => $institution->slug]))
        ->assertOk();

    expect($response->json('data.institution.media.public_image_url'))->toBe($institution->public_image_url)
        ->and($response->json('data.institution.media.cover_url'))->toBeNull()
        ->and($response->json('data.institution.media.public_image_url'))->toBe($response->json('data.institution.media.logo_url'))
        ->and($response->json('data.institution.type'))->toBe('masjid');
});

it('returns institution follow state on the authenticated detail route response', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Follow State API',
        'status' => 'verified',
    ]);

    $user->follow($institution);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.institutions.show', ['institutionKey' => $institution->slug]))
        ->assertOk()
        ->assertJsonPath('data.institution.followers_count', 1)
        ->assertJsonPath('data.institution.is_following', true);
});

it('returns institution follow state on the detail route for bearer token requests', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    $user = User::factory()->create();
    $institution = Institution::factory()->create([
        'name' => 'Masjid Bearer Follow State API',
        'status' => 'verified',
    ]);

    $user->follow($institution);

    $token = $user->createToken('mobile-app')->plainTextToken;

    $this->withToken($token)
        ->getJson(route('api.client.institutions.show', ['institutionKey' => $institution->slug]))
        ->assertOk()
        ->assertJsonPath('data.institution.followers_count', 1)
        ->assertJsonPath('data.institution.is_following', true);
});

it('serializes institution detail payloads with address and donation metadata for mobile clients', function () {
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });

    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $user = User::factory()->create();
    $country = AddressCountry::query()->findOrFail($countryId);
    $geo = createTestPackageGeography('Pahang Detail API', 'Temerloh Detail API', 'Lanchang Detail API', country: $country);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Detail DTO',
        'status' => 'verified',
        'description' => 'Institution detail serializer coverage',
    ]);

    $institution->addMedia(fakeGeneratedImageUpload('detail-dto-logo.jpg', 800, 800))
        ->toMediaCollection('logo');
    $institution->addMedia(fakeGeneratedImageUpload('detail-dto-cover.jpg', 1600, 900))
        ->toMediaCollection('cover');

    syncPrimaryAddressForTest($institution, [
        ...$geo['address'],
        'line1' => 'Jalan Masjid 1',
        'postcode' => '28000',
        'latitude' => 3.4501,
        'longitude' => 102.4194,
        'google_maps_url' => 'https://maps.google.com/?q=3.4501,102.4194',
        'waze_url' => 'https://waze.com/ul?ll=3.4501,102.4194',
    ]);

    $donationChannel = DonationChannel::factory()->create([
        'donatable_type' => $institution->getMorphClass(),
        'donatable_id' => $institution->getKey(),
        'label' => 'Tabung Utama',
        'recipient' => 'Masjid Detail DTO',
        'method' => 'bank_account',
        'bank_name' => 'Malayan Banking Berhad',
        'bank_code' => 'MB2U0227',
        'account_number' => '1234567890',
        'is_default' => true,
    ]);
    $donationChannel->verify();

    $donationChannel->addMedia(fakeGeneratedImageUpload('institution-qr.png', 600, 600))
        ->toMediaCollection('qr');

    $user->follow($institution);

    $detailInstitution = $institution->fresh([
        'media',
        'addresses.country',
        'contactMethods',
        'socialProfiles',
        'donationChannels.media',
    ]);

    expect($detailInstitution)->not->toBeNull();

    $item = Closure::bind(
        fn (): array => $this->institutionDetailData($detailInstitution, $user),
        app(InstitutionDirectoryController::class),
        InstitutionDirectoryController::class,
    )();

    expect(data_get($item, 'address.country_id'))->toBe($countryId)
        ->and(data_get($item, 'country.iso2'))->toBe('MY')
        ->and(data_get($item, 'country.key'))->toBe('malaysia')
        ->and(data_get($item, 'map_lat'))->toBe(3.4501)
        ->and(data_get($item, 'map_lng'))->toBe(102.4194)
        ->and(data_get($item, 'is_following'))->toBeTrue()
        ->and(data_get($item, 'person_count'))->toBe(0)
        ->and(data_get($item, 'media.public_image_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'media.logo_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'media.cover_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'donation_channels'))->toHaveCount(1)
        ->and(data_get($item, 'donation_channels.0.label'))->toBe('Tabung Utama')
        ->and(data_get($item, 'donation_channels.0.method_display'))->toBe('Bank Account')
        ->and(data_get($item, 'donation_channels.0.currency'))->toBe('MYR')
        ->and(data_get($item, 'donation_channels.0.iban'))->toBeNull()
        ->and(data_get($item, 'donation_channels.0.swift_bic'))->toBeNull()
        ->and(data_get($item, 'donation_channels.0.is_default'))->toBeTrue()
        ->and(data_get($item, 'donation_channels.0.qr_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'waze_url'))->toContain('waze.com');
});

it('exposes 7-item institution detail lists with canonical address lines and qr urls', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $malaysiaId = ensureFrontendApiMalaysiaCountryExists();
    $country = AddressCountry::query()->findOrFail($malaysiaId);
    $geo = createTestPackageGeography('Selangor', 'Petaling', 'Shah Alam', country: $country);

    $institution = Institution::factory()->create([
        'name' => 'Masjid Detail Payload',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($institution, [
        ...$geo['address'],
        'line1' => 'Persiaran Masjid',
        'line2' => 'Seksyen 14',
        'postcode' => '40000',
        'latitude' => 3.0733,
        'longitude' => 101.5185,
        'google_maps_url' => 'https://www.google.com/maps/search/?api=1&query=3.0733%2C101.5185',
        'waze_url' => 'https://www.waze.com/ul?ll=3.0733,101.5185&navigate=yes',
    ]);

    $channel = $institution->donationChannels()->create([
        'method' => 'bank_account',
        'bank_code' => 'BIMB0340',
        'bank_name' => 'Bank Islam',
        'account_number' => '123456789012',
        'recipient' => 'Tabung Masjid Detail',
        'label' => 'QR Infaq',
    ]);
    $channel->verify();

    $channel->addMedia(fakeGeneratedImageUpload('qr.png', 300, 300))
        ->toMediaCollection('qr');

    foreach (range(1, 8) as $index) {
        $startsAt = now()->addDays($index);

        Event::factory()->create([
            'institution_id' => $institution->id,
            'status' => 'approved',
            'visibility' => EventVisibility::Public->value,
            'published_at' => now()->subDay(),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
        ]);
    }

    foreach (range(1, 8) as $index) {
        $startsAt = now()->subDays($index);

        Event::factory()->create([
            'institution_id' => $institution->id,
            'status' => 'approved',
            'visibility' => EventVisibility::Public->value,
            'published_at' => now()->subDays(2),
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addHour(),
        ]);
    }

    $response = $this->getJson(route('api.client.institutions.show', [
        'institutionKey' => $institution->slug,
        'upcoming_per_page' => 7,
        'past_per_page' => 7,
    ]))->assertOk();

    expect($response->json('data.institution.address_line'))->toBe('Shah Alam, Petaling, Selangor')
        ->and($response->json('data.institution.donation_channels.0.qr_url'))->toBeString()
        ->and($response->json('data.institution.donation_channels.0.qr_full_url'))->toBe($channel->getFirstMediaUrl('qr'))
        ->and(count($response->json('data.upcoming_events')))->toBe(7)
        ->and(count($response->json('data.past_events')))->toBe(7)
        ->and($response->json('data.upcoming_total'))->toBe(8)
        ->and($response->json('data.past_total'))->toBe(8);

    $response->assertJsonMissingPath('data.institution.street_address_line')
        ->assertJsonMissingPath('data.institution.locality_address_line')
        ->assertJsonMissingPath('data.institution.regional_address_line');
});
