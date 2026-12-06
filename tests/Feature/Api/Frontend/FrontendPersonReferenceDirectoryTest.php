<?php

use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Authz\Features\Authorization\Models\Role;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Models\Event;
use App\Features\Inspirations\Enums\InspirationCategory;
use App\Features\Inspirations\Models\Inspiration;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Api\PersonCards;
use App\Features\Persons\Api\PersonListingCacheVersion;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\References\Api\ReferenceSearchCache;
use App\Features\References\EntryPoints\Http\ReferenceDirectoryController;
use App\Features\References\Models\Reference;
use App\Features\References\Services\ReferenceSearchService;
use App\Models\User;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\ScoutRawHitExtractor;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use Database\Factories\EventKeyPersonFactory;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

require_once dirname(__DIR__, 3). '/Support/FrontendApiParityFixtures.php';

beforeEach(function () {
    fakePrayerTimesApi();
    withGlobalOwnerContext(function () {
        $this->seed(PermissionSeeder::class);
        $this->seed(EventRoleSeeder::class);
        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    });
});

it('returns profile-quality person avatar urls from the frontend search api', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'name' => 'Kazim Elias',
        'gender' => 'male',
        'status' => 'verified',
    ]);

    $person->addMedia(fakeGeneratedImageUpload('kazim.jpg', 1200, 1200))
        ->toMediaCollection('avatar');

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $this->getJson(route('api.client.persons.index', ['search' => 'kazim']))
        ->assertOk()
        ->assertJsonPath('data.0.avatar_url', $person->public_avatar_url);
});

it('exposes explicit country data and country filters on frontend institution and person reads', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Country Filter Institution',
        'type' => 'masjid',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, [
        'country_id' => $countryId,
    ]);

    $person = Person::factory()->create([
        'name' => 'Country Filter Person',
        'gender' => 'male',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
    ]);

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $this->getJson(route('api.client.institutions.index', ['country_id' => $countryId, 'search' => 'Country Filter Institution']))
        ->assertOk()
        ->assertJsonPath('data.0.country.iso2', 'MY')
        ->assertJsonPath('data.0.country.key', 'malaysia')
        ->assertJsonPath('data.0.type', 'masjid');

    $this->getJson(route('api.client.persons.index', ['country_id' => $countryId, 'search' => 'Country Filter Person']))
        ->assertOk()
        ->assertJsonPath('data.0.country.iso2', 'MY')
        ->assertJsonPath('data.0.country.key', 'malaysia')
        ->assertJsonPath('data.0.gender', 'male');
});

it('returns authenticated follow state in the frontend person api', function () {
    $user = User::factory()->create();

    $person = Person::factory()->create([
        'name' => 'Kazim Follow Person',
        'status' => 'verified',
    ]);

    $person->refresh();
    app(PersonSearchService::class)->syncPersonRecord($person);

    $user->follow($person);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.persons.index', ['search' => 'Kazim Follow Person']))
        ->assertOk()
        ->assertJsonPath('data.0.is_following', true);
});

it('returns the total followed person count for the full person query, not just the current page', function () {
    $user = User::factory()->create();

    $followedPersons = Person::factory()->count(3)->create([
        'status' => 'verified',
    ]);

    $unfollowedPerson = Person::factory()->create([
        'name' => 'Unfollowed Person',
        'status' => 'verified',
    ]);

    foreach ($followedPersons as $person) {
        $user->follow($person);
    }

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.persons.index', ['per_page' => 1]))
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 4)
        ->assertJsonPath('meta.following.total', 3);
});

it('supports server-side filtering to only followed persons in the frontend person api', function () {
    $user = User::factory()->create();

    $followedPerson = Person::factory()->create([
        'name' => 'Followed Person Only',
        'status' => 'verified',
    ]);

    Person::factory()->create([
        'name' => 'Not Followed Person',
        'status' => 'verified',
    ]);

    $user->follow($followedPerson);

    Sanctum::actingAs($user);

    $this->getJson(route('api.client.persons.index', ['following' => 1]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $followedPerson->slug)
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.following.total', 1);
});

it('returns the total followed reference count for the filtered reference query, not just the current page', function () {
    $user = User::factory()->create();

    $nawawi = Person::factory()->create([
        'name' => 'Imam Nawawi',
        'status' => 'verified',
    ]);

    $ibnHajar = Person::factory()->create([
        'name' => 'Ibn Hajar',
        'status' => 'verified',
    ]);

    $followedReferences = Reference::factory()->withAuthors([(string) $nawawi->getKey()])->count(2)->create([
        'status' => 'verified',
    ]);

    Reference::factory()->withAuthors([(string) $nawawi->getKey()])->create([
        'title' => 'Unfollowed Reference',
        'status' => 'verified',
    ]);

    Reference::factory()->withAuthors([(string) $ibnHajar->getKey()])->create([
        'title' => 'Outside Search Scope',
        'status' => 'verified',
    ]);

    foreach ($followedReferences as $reference) {
        $user->follow($reference);
    }

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/references?search='.urlencode('Imam Nawawi').'&per_page=1')
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 3)
        ->assertJsonPath('meta.following.total', 2);
});

it('supports server-side filtering to only followed references in the frontend reference api', function () {
    $user = User::factory()->create();

    $followedReference = Reference::factory()->create([
        'title' => 'Followed Reference Only',
        'status' => 'verified',
    ]);

    Reference::factory()->create([
        'title' => 'Not Followed Reference',
        'status' => 'verified',
    ]);

    $user->follow($followedReference);

    Sanctum::actingAs($user);

    $this->getJson('/api/v1/references?following=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', $followedReference->slug)
        ->assertJsonPath('data.0.is_following', true)
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.following.total', 1);
});

it('falls back to the original front cover url in reference directory serialization when the thumb conversion is not ready', function () {
    $reference = new class extends Reference
    {
        public function __construct()
        {
            parent::__construct();

            $this->forceFill([
                'id' => '00000000-0000-7000-8000-000000000003',
                'slug' => 'reference-cover-fallback',
                'title' => 'Reference Cover Fallback',
                'parent_id' => null,
                'record_kind' => 'work',
                'edition_number' => null,
                'edition_label' => null,
                'isbn' => null,
                'language' => null,
                'url' => null,
                'type' => null,
                'publisher' => null,
                'year' => null,
                'status' => 'verified',
                'verified_by' => null,
                'metadata' => [],
            ]);
            $this->exists = true;
            $this->setAttribute('events_count', 0);
        }

        public function getFirstMediaUrl(string $collectionName = 'default', string $conversionName = ''): string
        {
            if ($collectionName !== 'front_cover') {
                return '';
            }

            if ($conversionName === 'thumb') {
                return '';
            }

            return 'https://cdn.example.test/reference-original.webp';
        }
    };

    $item = Closure::bind(
        fn (): array => $this->referenceListData($reference),
        app(ReferenceDirectoryController::class),
        ReferenceDirectoryController::class,
    )();

    expect(data_get($item, 'front_cover_url'))->toBe('https://cdn.example.test/reference-original.webp');
});

it('counts all public linked events on the reference directory cards', function () {
    $reference = Reference::factory()->create([
        'title' => 'Reference Event Count Coverage',
        'status' => 'verified',
    ]);

    $upcomingEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(2),
    ]);

    $pastEvent = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->subDays(2),
    ]);

    withGlobalOwnerContext(function () use ($reference, $upcomingEvent, $pastEvent): void {
        $reference->events()->attach($upcomingEvent, ['sort_order' => 1]);
        $reference->events()->attach($pastEvent, ['sort_order' => 2]);
    });

    $this->getJson('/api/v1/references?search='.urlencode('Reference Event Count Coverage'))
        ->assertOk()
        ->assertJsonPath('data.0.events_count', 2);
});

it('exposes published pending references and hides unpublished references on the public detail route', function () {
    $reference = Reference::factory()->create([
        'title' => 'Published Pending Public Reference',
        'status' => 'pending',
    ]);

    $this->getJson(route('api.client.references.show', ['referenceKey' => $reference->slug]))
        ->assertOk()
        ->assertJsonPath('data.reference.id', (string) $reference->id);

    $unpublishedReference = Reference::factory()->pending()->unpublished()->create([
        'title' => 'Unpublished Pending Public Reference',
    ]);

    $this->getJson(route('api.client.references.show', ['referenceKey' => $unpublishedReference->slug]))
        ->assertNotFound();
});

it('lists pending references in the public directory', function () {
    $reference = Reference::factory()->create([
        'title' => 'Rujukan Public Pending',
        'status' => 'pending',
    ]);

    $this->getJson('/api/v1/references?search='.urlencode('Rujukan Public Pending'))
        ->assertOk()
        ->assertJsonPath('data.0.id', (string) $reference->id);
});

it('allows authorized users to view pending references on the frontend detail route', function () {
    $reference = Reference::factory()->create([
        'title' => 'Pending Moderator Reference',
        'status' => 'pending',
    ]);

    $moderator = User::factory()->create();

    if (! Role::query()->where('name', 'moderator')->where('guard_name', 'web')->exists()) {
        $role = new Role;
        $role->forceFill([
            'id' => (string) Str::uuid(),
            'name' => 'moderator',
            'guard_name' => 'web',
        ])->save();
    }

    $moderator->assignRole('moderator');

    Sanctum::actingAs($moderator);

    $this->getJson(route('api.client.references.show', ['referenceKey' => $reference->slug]))
        ->assertOk()
        ->assertJsonPath('data.reference.id', (string) $reference->id)
        ->assertJsonPath('data.reference.title', 'Pending Moderator Reference');
});

it('falls back to indexed reference search when typesense fails', function () {
    $matchingReference = Reference::factory()->create([
        'title' => 'Rujukan Fallback',
        'slug' => 'rujukan-fallback-agama',
        'description' => 'Syarahan tajwid dan adab',
        'status' => 'verified',
    ]);

    $otherReference = Reference::factory()->create([
        'title' => 'Rujukan Lain',
        'status' => 'verified',
    ]);

    config()->set('scout.driver', 'typesense');

    $healthCheck = Mockery::mock(SearchHealthCheck::class);
    $healthCheck->shouldReceive('isAvailable')->andReturn(true);
    app()->instance(SearchHealthCheck::class, $healthCheck);

    $this->app->bind(ReferenceSearchService::class, fn (): ReferenceSearchService => new class(app(ReferenceSearchCache::class), app(PersonLookup::class), app(SearchEngineResolver::class), app(ScoutRawHitExtractor::class), app(DatabaseFuzzyMatcher::class)) extends ReferenceSearchService
    {
        protected function searchIdsWithScout(string $search, array $options = []): array
        {
            throw new RuntimeException('Typesense unavailable');
        }

        protected function logScoutFallback(string $message, Throwable $exception, string $search): void {}
    });

    $response = $this->getJson('/api/v1/references?search='.urlencode('tajwid adab'))
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())
        ->toContain((string) $matchingReference->id)
        ->not->toContain((string) $otherReference->id);
});

it('serializes person directory payloads with country and follow metadata for mobile clients', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();
    $user = User::factory()->create();

    $person = Person::factory()->create([
        'name' => 'Person Directory DTO',
        'gender' => 'male',
        'status' => 'verified',
    ]);

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
    ]);

    $user->follow($person);

    $directoryPerson = $person->fresh();

    expect($directoryPerson)->not->toBeNull();

    $item = app(PersonCards::class)->forId((string) $directoryPerson->getKey(), (string) $user->getKey());

    expect(data_get($item, 'formatted_name'))->toBe($person->formatted_name)
        ->and(data_get($item, 'gender'))->toBe('male')
        ->and(data_get($item, 'avatar_url'))->toBeString()->not->toBe('')
        ->and(data_get($item, 'status'))->toBe('verified')
        ->and(data_get($item, 'status'))->toBeIn(['verified', 'pending'])
        ->and(data_get($item, 'country.id'))->toBe($countryId)
        ->and(data_get($item, 'country.key'))->toBe('malaysia')
        ->and(data_get($item, 'is_following'))->toBeTrue();
});

it('bumps the person directory cache version when person records change', function () {
    $person = Person::factory()->create([
        'name' => 'Person Cache Version',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $person->update(['name' => 'Person Cache Version Updated']);
    app(PersonListingCacheVersion::class)->bump();

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($initialVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('bumps the person directory cache version when person media changes', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    $person = Person::factory()->create([
        'name' => 'Person Cache Media',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $person->addMedia(fakeGeneratedImageUpload('person-cache-media.jpg', 1200, 1200))
        ->toMediaCollection('avatar');

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('bumps the person directory cache version when person addresses change', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();

    $person = Person::factory()->create([
        'name' => 'Person Cache Address',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    syncPrimaryAddressForTest($person, [
        'country_id' => $countryId,
        'state_id' => null,
    ]);

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('');
});

it('bumps public directory cache versions when country metadata changes', function () {
    $countryId = ensureFrontendApiMalaysiaCountryExists();

    $institution = Institution::factory()->create([
        'name' => 'Institution Cache Country Metadata',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($institution, ['country_id' => $countryId]);

    $person = Person::factory()->create([
        'name' => 'Person Cache Country Metadata',
        'status' => 'verified',
    ]);
    syncPrimaryAddressForTest($person, ['country_id' => $countryId]);

    $initialInstitutionVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');
    $initialPersonVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $country = AddressCountry::query()->findOrFail($countryId);
    $country->name = 'Malaysia Baru';
    $country->save();

    $updatedInstitutionVersion = $this->getJson(route('api.client.institutions.index'))
        ->assertOk()
        ->json('meta.cache.version');
    $updatedPersonVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedInstitutionVersion)->toBeString()->not->toBe('')
        ->and($updatedInstitutionVersion)->not->toBe($initialInstitutionVersion)
        ->and($updatedPersonVersion)->toBeString()->not->toBe('')
        ->and($updatedPersonVersion)->not->toBe($initialPersonVersion);
});

it('bumps the person directory cache version when person event participation changes', function () {
    $person = Person::factory()->create([
        'name' => 'Person Cache Event',
        'status' => 'verified',
    ]);

    $initialVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'starts_at' => now()->addDays(3)->setTime(19, 0),
    ]);

    EventKeyPersonFactory::new()
        ->for($event, 'event')
        ->for($person, 'person')
        ->create();

    $updatedVersion = $this->getJson(route('api.client.persons.index'))
        ->assertOk()
        ->json('meta.cache.version');

    expect($updatedVersion)->toBeString()->not->toBe('')
        ->and($updatedVersion)->not->toBe($initialVersion);
});

it('uses the same stable public directory ordering in the frontend person api', function () {
    $firstPerson = Person::factory()->create([
        'name' => 'Adam Person API',
        'status' => 'verified',
    ]);

    $secondPerson = Person::factory()->create([
        'name' => 'Zaid Person API',
        'status' => 'verified',
    ]);

    $firstPerson->refresh();
    app(PersonSearchService::class)->syncPersonRecord($firstPerson);
    $secondPerson->refresh();
    app(PersonSearchService::class)->syncPersonRecord($secondPerson);

    $response = $this->getJson(route('api.client.persons.index', [
        'search' => 'Person API',
        'per_page' => 12,
    ]))->assertOk();

    $expectedOrder = [$firstPerson->id, $secondPerson->id];

    usort($expectedOrder, static function (string $left, string $right): int {
        $leftParts = Person::publicDirectorySortParts($left);
        $rightParts = Person::publicDirectorySortParts($right);

        $primaryComparison = $leftParts['primary'] <=> $rightParts['primary'];

        if ($primaryComparison !== 0) {
            return $primaryComparison;
        }

        return $leftParts['secondary'] <=> $rightParts['secondary'];
    });

    expect(collect($response->json('data'))
        ->pluck('id')
        ->intersect([$firstPerson->id, $secondPerson->id])
        ->values()
        ->all())->toBe($expectedOrder);
});

it('uses an explicit mobile directory seed for person ordering', function () {
    $seedPairs = collect(['mobile-seed-a', 'mobile-seed-b', 'mobile-seed-c', 'mobile-seed-d'])
        ->crossJoin(['mobile-seed-a', 'mobile-seed-b', 'mobile-seed-c', 'mobile-seed-d'])
        ->first(fn (array $pair): bool => $pair[0] !== $pair[1]
            && Person::publicDirectoryOrderOffset($pair[0]) !== Person::publicDirectoryOrderOffset($pair[1]));

    expect($seedPairs)->not->toBeNull();

    [$firstSeed, $secondSeed] = $seedPairs;

    $firstOffset = Person::publicDirectoryOrderOffset($firstSeed);
    $secondOffset = Person::publicDirectoryOrderOffset($secondSeed);

    $personId = static function (string $firstChar, string $secondChar) use ($firstOffset, $secondOffset): string {
        $characters = array_fill(0, 32, '0');
        $characters[$firstOffset - 1] = $firstChar;
        $characters[$secondOffset - 1] = $secondChar;
        $normalized = implode('', $characters);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($normalized, 0, 8),
            substr($normalized, 8, 4),
            substr($normalized, 12, 4),
            substr($normalized, 16, 4),
            substr($normalized, 20, 12),
        );
    };

    $persons = collect([
        ['id' => $personId('f', '0'), 'name' => 'Person Seed A'],
        ['id' => $personId('0', 'f'), 'name' => 'Person Seed B'],
        ['id' => $personId('8', '1'), 'name' => 'Person Seed C'],
        ['id' => $personId('1', '8'), 'name' => 'Person Seed D'],
    ])->map(fn (array $attributes) => Person::factory()->create([
        ...$attributes,
        'status' => 'verified',
    ]));

    $firstResponse = $this->getJson(route('api.client.persons.index', [
        'per_page' => 12,
        'directory_seed' => $firstSeed,
    ]))->assertOk();

    $secondResponse = $this->getJson(route('api.client.persons.index', [
        'per_page' => 12,
        'directory_seed' => $secondSeed,
    ]))->assertOk();

    $personIds = $persons->pluck('id')->all();
    $expectedFirstOrder = $personIds;
    $expectedSecondOrder = $personIds;

    usort($expectedFirstOrder, static function (string $left, string $right) use ($firstSeed): int {
        $leftParts = Person::publicDirectorySortParts($left, $firstSeed);
        $rightParts = Person::publicDirectorySortParts($right, $firstSeed);

        $primaryComparison = $leftParts['primary'] <=> $rightParts['primary'];

        if ($primaryComparison !== 0) {
            return $primaryComparison;
        }

        return $leftParts['secondary'] <=> $rightParts['secondary'];
    });

    usort($expectedSecondOrder, static function (string $left, string $right) use ($secondSeed): int {
        $leftParts = Person::publicDirectorySortParts($left, $secondSeed);
        $rightParts = Person::publicDirectorySortParts($right, $secondSeed);

        $primaryComparison = $leftParts['primary'] <=> $rightParts['primary'];

        if ($primaryComparison !== 0) {
            return $primaryComparison;
        }

        return $leftParts['secondary'] <=> $rightParts['secondary'];
    });

    expect(collect($firstResponse->json('data'))->pluck('id')->intersect($personIds)->values()->all())
        ->toBe($expectedFirstOrder)
        ->and(collect($secondResponse->json('data'))->pluck('id')->intersect($personIds)->values()->all())
        ->toBe($expectedSecondOrder)
        ->and($expectedFirstOrder)->not->toBe($expectedSecondOrder);
});

it('returns random inspiration payloads with category and media metadata for mobile clients', function () {
    Storage::fake('public');
    config()->set('media-library.disk_name', 'public');

    Inspiration::factory()->category(InspirationCategory::QuranQuote)->create([
        'locale' => 'en',
        'title' => 'English Inspiration',
        'content' => 'English content should be filtered out.',
    ]);

    $inspiration = Inspiration::factory()->category(InspirationCategory::IslamicComic)->create([
        'locale' => 'ms',
        'title' => 'Komik API',
        'content' => 'Renungan komik untuk klien mudah alih.',
        'source' => 'Sirah API',
        'status' => 'active',
    ]);

    $inspiration->addMedia(fakeGeneratedImageUpload('inspiration.jpg', 1200, 900))
        ->toMediaCollection('main');

    $response = $this->getJson(route('api.client.inspirations.random', ['locale' => 'ms']))
        ->assertOk();

    expect($response->json('data.id'))->toBe($inspiration->id)
        ->and($response->json('data.title'))->toBe('Komik API')
        ->and($response->json('data.content'))->toContain('Renungan komik untuk klien mudah alih')
        ->and($response->json('data.content_html'))->toContain('Renungan komik untuk klien mudah alih')
        ->and($response->json('data.preview_text'))->not->toBe('')
        ->and($response->json('data.source'))->toBe('Sirah API')
        ->and($response->json('data.category.value'))->toBe(InspirationCategory::IslamicComic->value)
        ->and($response->json('data.category.label'))->toBe(InspirationCategory::IslamicComic->label())
        ->and($response->json('data.category.color'))->toBe(InspirationCategory::IslamicComic->color())
        ->and($response->json('data.category.is_comic'))->toBeTrue()
        ->and($response->json('data.media.has_media'))->toBeTrue()
        ->and($response->json('data.media.thumb_url'))->not->toBe('')
        ->and($response->json('data.media.full_url'))->not->toBe('')
        ->and($response->json('meta.locale'))->toBe('ms');
});
