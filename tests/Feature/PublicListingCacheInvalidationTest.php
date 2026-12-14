<?php

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\EventHomepageStats;
use App\Features\Events\EntryPoints\Livewire\Pages\SubmitEvent\Create;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventKeyPerson;
use App\Features\Institutions\Api\InstitutionHomepageStats;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Api\PersonHomepageStats;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\References\Api\ReferenceHomepageStats;
use App\Features\References\Models\Reference;
use App\Models\User;
use App\Shared\Cache\DiscoveryCache;
use Database\Seeders\AIArmada\EventRoleSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    Cache::flush();

    fakePrayerTimesApi();
});

/**
 * @return list<string>
 */
function primeMajlisListingCache(): array
{
    $version = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.events_schedule'));
    $keys = [
        "default_schedule_page:country:global:per:12:{$version}",
        "homepage_featured_occurrences:{$version}",
    ];

    foreach ($keys as $key) {
        Cache::put($key, 'primed', now()->addMinutes(10));
    }

    return $keys;
}

/**
 * @return list<string>
 */
function primeHomepageStatsCache(): array
{
    $version = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.homepage_stats'));
    $keys = [
        "home:stats:events:active:{$version}",
        "home:stats:persons:active:{$version}",
        "home:stats:institutions:active:{$version}",
        "home:stats:references:active:{$version}",
    ];

    foreach ($keys as $key) {
        Cache::put($key, 'primed', now()->addMinutes(10));
    }

    return $keys;
}

/**
 * @param  list<string>  $keys
 */
function assertMajlisCacheWasCleared(array $keys): void
{
    $currentVersion = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.events_schedule'));

    expect($keys)->each->not->toEndWith(":{$currentVersion}");
}

/**
 * @param  list<string>  $keys
 */
function assertHomepageStatsCacheWasCleared(array $keys): void
{
    $currentVersion = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.homepage_stats'));

    expect($keys)->each->not->toEndWith(":{$currentVersion}");
}

it('reads homepage counts through their feature-owned caches', function (): void {
    Event::factory()->create([
        'status' => 'approved',
        'starts_at' => now()->addDays(7),
    ]);
    Person::factory()->create(['status' => 'verified']);
    Institution::factory()->create(['status' => 'verified']);
    Reference::factory()->create(['status' => 'verified', 'parent_id' => null]);

    $eventCount = Event::active()->count('id');
    $personCount = Person::active()->count('id');
    $institutionCount = Institution::active()->count('id');
    $referenceCount = Reference::active()->root()->count('id');

    expect(app(EventHomepageStats::class)->activeEventCount())->toBe($eventCount)
        ->and(app(PersonHomepageStats::class)->activePersonCount())->toBe($personCount)
        ->and(app(InstitutionHomepageStats::class)->activeInstitutionCount())->toBe($institutionCount)
        ->and(app(ReferenceHomepageStats::class)->rootReferenceCount())->toBe($referenceCount);

    $version = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.homepage_stats'));

    expect(Cache::has("home:stats:events:active:{$version}"))->toBeTrue()
        ->and(Cache::has("home:stats:persons:active:{$version}"))->toBeTrue()
        ->and(Cache::has("home:stats:institutions:active:{$version}"))->toBeTrue()
        ->and(Cache::has("home:stats:references:active:{$version}"))->toBeTrue();
});

it('clears majlis listing cache when event is submitted from public submit form', function () {
    $this->seed(EventRoleSeeder::class);

    $domainTag = submitEventTerm('domain');
    $disciplineTag = submitEventTerm('discipline');
    $institution = Institution::factory()->create(['status' => 'verified']);
    $person = Person::factory()->create(['status' => 'verified']);

    $keys = primeMajlisListingCache();
    $homepageKeys = primeHomepageStatsCache();

    setSubmitEventFormState(
        Livewire::test(Create::class),
        [
            'title' => 'Cache Bust Submit '.Str::random(6),
            'description' => 'Cache invalidation check',
            'event_date' => now()->addDays(6)->toDateString(),
            'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
            'event_category_ids' => eventCategoryId('kuliah_ceramah'),
            'event_format' => EventFormat::InPerson->value,
            'visibility' => EventVisibility::Public->value,
            'gender' => EventGenderRestriction::All->value,
            'age_group' => [EventAgeGroup::AllAges->value],
            'languages' => [languageId('ms')],
            'primary_organizer_id' => $institution->id,
            'persons' => [$person->id],
            'domain_tags' => [$domainTag->id],
            'discipline_tags' => [$disciplineTag->id],
            'submitter_name' => 'Cache Tester',
            'submitter_email' => 'cache-tester@example.com',
        ],
    )
        ->call('submit')
        ->assertHasNoErrors()
        ->assertRedirect(route('submit-event.success'));

    assertMajlisCacheWasCleared($keys);
    assertHomepageStatsCacheWasCleared($homepageKeys);
});

it('clears majlis listing cache when events are edited or deleted', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(7),
    ]);

    $keysAfterPrimeForUpdate = primeMajlisListingCache();
    $homepageKeysAfterPrimeForUpdate = primeHomepageStatsCache();
    $event->update(['title' => 'Updated '.Str::random(8)]);
    assertMajlisCacheWasCleared($keysAfterPrimeForUpdate);
    assertHomepageStatsCacheWasCleared($homepageKeysAfterPrimeForUpdate);

    $keysAfterPrimeForDelete = primeMajlisListingCache();
    $homepageKeysAfterPrimeForDelete = primeHomepageStatsCache();
    $event->delete();
    assertMajlisCacheWasCleared($keysAfterPrimeForDelete);
    assertHomepageStatsCacheWasCleared($homepageKeysAfterPrimeForDelete);
});

it('clears majlis listing cache when admin-managed related records are created', function () {
    $keysAfterInstitutionPrime = primeMajlisListingCache();
    $homepageKeysAfterInstitutionPrime = primeHomepageStatsCache();
    Institution::factory()->create(['status' => 'verified']);
    assertMajlisCacheWasCleared($keysAfterInstitutionPrime);
    assertHomepageStatsCacheWasCleared($homepageKeysAfterInstitutionPrime);

    $keysAfterPersonPrime = primeMajlisListingCache();
    $homepageKeysAfterPersonPrime = primeHomepageStatsCache();
    Person::factory()->create(['status' => 'verified']);
    assertMajlisCacheWasCleared($keysAfterPersonPrime);
    assertHomepageStatsCacheWasCleared($homepageKeysAfterPersonPrime);

    $keysAfterTagPrime = primeMajlisListingCache();
    submitEventTerm('issue');
    assertMajlisCacheWasCleared($keysAfterTagPrime);

    $keysAfterVenuePrime = primeMajlisListingCache();
    Venue::factory()->create(['status' => 'verified']);
    assertMajlisCacheWasCleared($keysAfterVenuePrime);
});

it('clears homepage stats cache when event key people are created or deleted', function () {
    $event = Event::factory()->create([
        'status' => 'approved',
        'starts_at' => now()->addDays(7),
    ]);
    $person = Person::factory()->create(['status' => 'verified']);

    $homepageKeysAfterCreate = primeHomepageStatsCache();
    $eventKeyPerson = EventKeyPerson::query()->create([
        'event_id' => $event->getKey(),
        'involveable_type' => 'person',
        'involveable_id' => $person->getKey(),
        'role_code' => EventKeyPersonRole::Speaker->value,
        'visibility' => 'public',
    ]);

    assertHomepageStatsCacheWasCleared($homepageKeysAfterCreate);

    $homepageKeysAfterDelete = primeHomepageStatsCache();
    $eventKeyPerson->delete();

    assertHomepageStatsCacheWasCleared($homepageKeysAfterDelete);
});

it('clears majlis listing cache when geography records are created updated or deleted', function () {
    $keysAfterCountryCreate = primeMajlisListingCache();
    $country = ensureTestAddressCountry(
        iso2: 'TL',
        name: 'Testland',
        iso3: 'TST',
        timezones: ['UTC'],
        phoneCode: '999',
    );
    assertMajlisCacheWasCleared($keysAfterCountryCreate);

    $keysAfterCountryUpdate = primeMajlisListingCache();
    $country->update(['name' => 'Updated Testland']);
    assertMajlisCacheWasCleared($keysAfterCountryUpdate);

    $keysAfterStateCreate = primeMajlisListingCache();
    $state = createTestAddressArea('Alpha State', 1, country: $country);
    assertMajlisCacheWasCleared($keysAfterStateCreate);

    $keysAfterStateUpdate = primeMajlisListingCache();
    $state->update(['name' => 'Updated Alpha State']);
    assertMajlisCacheWasCleared($keysAfterStateUpdate);

    $keysAfterDistrictCreate = primeMajlisListingCache();
    $district = createTestAddressArea('Alpha District', 2, parent: $state, country: $country);
    assertMajlisCacheWasCleared($keysAfterDistrictCreate);

    $keysAfterDistrictUpdate = primeMajlisListingCache();
    $district->update(['name' => 'Updated Alpha District']);
    assertMajlisCacheWasCleared($keysAfterDistrictUpdate);

    $keysAfterSubdistrictCreate = primeMajlisListingCache();
    $subdistrict = createTestAddressArea('Alpha Subdistrict', 3, parent: $district, country: $country);
    assertMajlisCacheWasCleared($keysAfterSubdistrictCreate);

    $keysAfterSubdistrictUpdate = primeMajlisListingCache();
    $subdistrict->update(['name' => 'Updated Alpha Subdistrict']);
    assertMajlisCacheWasCleared($keysAfterSubdistrictUpdate);

    $keysAfterSubdistrictDelete = primeMajlisListingCache();
    $subdistrict->delete();
    assertMajlisCacheWasCleared($keysAfterSubdistrictDelete);

    $keysAfterDistrictDelete = primeMajlisListingCache();
    $district->delete();
    assertMajlisCacheWasCleared($keysAfterDistrictDelete);

    $keysAfterStateDelete = primeMajlisListingCache();
    $state->delete();
    assertMajlisCacheWasCleared($keysAfterStateDelete);

    $keysAfterCountryDelete = primeMajlisListingCache();
    $country->delete();
    assertMajlisCacheWasCleared($keysAfterCountryDelete);
});

it('never consumes or overwrites shared homepage counts under an active owner', function (): void {
    $owner = User::factory()->create();
    $version = app(DiscoveryCache::class)->version((string) config('discovery.cache.versions.homepage_stats'));
    $keys = [
        "home:stats:events:active:{$version}",
        "home:stats:institutions:active:{$version}",
        "home:stats:persons:active:{$version}",
        "home:stats:references:active:{$version}",
    ];

    foreach ($keys as $key) {
        Cache::put($key, 987654321, 300);
    }

    OwnerContext::withOwner($owner, function (): void {
        expect(app(EventHomepageStats::class)->activeEventCount())->toBe(Event::active()->count('id'))
            ->and(app(InstitutionHomepageStats::class)->activeInstitutionCount())->toBe(Institution::active()->count('id'))
            ->and(app(PersonHomepageStats::class)->activePersonCount())->toBe(Person::active()->count('id'))
            ->and(app(ReferenceHomepageStats::class)->rootReferenceCount())->toBe(Reference::active()->root()->count('id'));
    });

    foreach ($keys as $key) {
        expect(Cache::get($key))->toBe(987654321);
    }
});

it('invalidates a location restored by an independent writer waiting on the event lock', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');

    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => EventVisibility::Public,
        'published_at' => now()->subDay(),
        'starts_at' => now()->addDays(7),
        'default_venue_id' => null,
    ]);
    $original = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $replacement = Venue::factory()->create(['status' => 'verified', 'visibility' => 'public']);
    $event->syncLocation((string) $original->getKey());

    $connection = $event->getConnection();
    $database = (string) $connection->scalar('select current_database()');
    expect($database)->toMatch('/^ilmu360_test(?:_test_[1-9][0-9]*)?$/')
        ->and($connection->transactionLevel())->toBe(0);

    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $cache = app(DiscoveryCache::class);
    $before = $cache->version($versionKey);
    $parentPid = (int) $connection->scalar('select pg_backend_pid()');

    $worker = <<<'PHP'
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (! $app->environment('testing') || preg_match('/^ilmu360_test(?:_test_[1-9][0-9]*)?$/', $argv[1]) !== 1) {
        throw new RuntimeException('Refusing a non-test discovery race database.');
    }
    $connection = Illuminate\Support\Facades\DB::connection();
    if ($connection->scalar('select current_database()') !== $argv[1]) {
        throw new RuntimeException('Discovery worker connected to the wrong database.');
    }
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    if (config('cache.prefix') !== $argv[4]) {
        throw new RuntimeException('Discovery worker uses a different cache prefix.');
    }
    AIArmada\CommerceSupport\Support\OwnerContext::setForRequest(null);
    $connection->statement("SET lock_timeout = '30s'");
    echo 'READY '.(int) $connection->scalar('select pg_backend_pid()').PHP_EOL;
    flush();
    app(App\Features\Events\Api\EventLocations::class)->sync($argv[2], $argv[3]);
    echo 'COMMITTED'.PHP_EOL;
    PHP;

    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', $database, (string) $event->getKey(),
        (string) $original->getKey(), (string) config('cache.prefix'),
    ], base_path(), [
        'APP_ENV' => 'testing',
        'DB_CONNECTION' => (string) config('database.default'),
        'DB_DATABASE' => $database,
        'DB_URL' => '',
        'DB_HOST' => (string) $connection->getConfig('host'),
        'DB_PORT' => (string) $connection->getConfig('port'),
        'DB_USERNAME' => (string) $connection->getConfig('username'),
        'DB_PASSWORD' => (string) $connection->getConfig('password'),
        'CACHE_PREFIX' => (string) config('cache.prefix'),
        'CACHE_STORE' => 'array',
        'QUEUE_CONNECTION' => 'sync',
        'SESSION_DRIVER' => 'array',
        'MAIL_MAILER' => 'array',
        'DISCOVERY_GENERATION_STORE' => 'database',
    ], null, 60);

    $connection->beginTransaction();

    try {
        $event->syncLocation((string) $replacement->getKey());
        $replacementVersion = $cache->version($versionKey);
        expect($replacementVersion)->not->toBe($before);

        $process->start();
        $ready = $process->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'READY '));
        expect($ready)->toBeTrue($process->getErrorOutput());
        preg_match('/READY ([0-9]+)/', $process->getOutput(), $matches);
        expect($matches)->toHaveCount(2);

        $workerPid = (int) $matches[1];
        $deadline = microtime(true) + 15;
        $blocked = false;

        do {
            $blocked = (bool) $connection->scalar('select cast(? as integer) = any(pg_blocking_pids(cast(? as integer)))', [$parentPid, $workerPid]);

            if (! $blocked) {
                usleep(10_000);
            }
        } while (! $blocked && $process->isRunning() && microtime(true) < $deadline);

        expect($blocked)->toBeTrue('The independent writer must wait for the event lock before the replacement commits.');
        $connection->commit();

        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('COMMITTED')
            ->and($cache->version($versionKey))->not->toBe($replacementVersion)
            ->and(EventLocation::query()->where('event_id', $event->getKey())->whereNull('event_occurrence_id')->whereNull('event_session_id')->where('location_role', 'primary')->value('venue_id'))->toBe((string) $original->getKey());
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $process->stop();
    }
});
