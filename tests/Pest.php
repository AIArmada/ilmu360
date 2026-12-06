<?php

use AIArmada\Addressing\Features\AddressLifecycle\Actions\SyncAddressAreaAssignmentsAction;
use AIArmada\Addressing\Features\AddressLifecycle\Models\Address;
use AIArmada\Addressing\Features\Geography\Models\AddressArea;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaRelationship;
use AIArmada\Addressing\Features\Geography\Models\AddressAreaStateLink;
use AIArmada\Addressing\Features\Geography\Models\AddressCountry;
use AIArmada\Addressing\Features\Geography\Models\City;
use AIArmada\Addressing\Features\Geography\Models\State;
use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\CommerceSupport\Features\ReferenceData\Models\Timezone;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Events\Data\ScheduleKind;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use AIArmada\Events\Features\Taxonomy\Models\EventTaxonomy;
use AIArmada\Events\Features\Taxonomy\Models\EventTerm;
use AIArmada\Membership\Actions\AddMemberAction;
use AIArmada\Membership\Enums\MemberRole;
use AIArmada\Signals\Features\Ingestion\Models\TrackedProperty;
use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Actions\Scheduling\SyncEventScheduleAction;
use App\Features\Events\Api\AdminEventWriter;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventChangeType;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventVisibility;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventChangePublisher;
use App\Features\Events\Api\EventChangeSeverity;
use App\Features\Events\Api\EventSubmissionOptionsCache;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventChangeAnnouncement;
use App\Features\Identity\Persistence\OAuthTransactionStore;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\Prayer\Api\PrayerTimesDTO;
use App\Features\Prayer\Services\PrayerProviderRegistry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\AIArmada\EventTaxonomySeeder;
use Database\Seeders\DonationBankCatalogSeeder;
use Database\Seeders\TitleCategorySeeder;
use Database\Seeders\TitleSeeder;
use Filament\Forms\Components\Select;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Prayer\FailingPrayerCacheStore;
use Tests\TestCase;

pest()->tia()->locally();

function submittedOccurrenceByTitle(string $title): EventOccurrence
{
    return EventOccurrence::query()->where('title', $title)->sole();
}

/**
 * @param  array<string, mixed>  $data
 */
function attachTestInstitutionAddress(Institution $institution, array $data): void
{
    $defaults = [
        'line1' => null,
        'line2' => null,
        'postcode' => null,
        'country_id' => null,
        'state_id' => null,
        'city_id' => null,
        'country' => null,
        'country_code' => null,
        'state' => null,
        'city' => null,
        'latitude' => null,
        'longitude' => null,
        'google_maps_url' => null,
        'google_place_id' => null,
        'google_feature_id' => null,
        'google_cid' => null,
        'google_entity_id' => null,
        'formatted_address' => null,
        'components' => [],
        'metadata' => [],
        'navigation_links' => [],
        'waze_url' => null,
    ];

    foreach (['latitude', 'longitude'] as $coordinate) {
        $value = $data[$coordinate] ?? null;
        $defaults[$coordinate] = isset($value) && $value !== '' ? (float) $value : null;
    }

    $address = Address::factory()->create(array_intersect_key(array_replace($defaults, $data), $defaults));
    $institution->attachAddress($address, type: 'main', isPrimary: true);

    $stateId = $data['state_id'] ?? null;

    app(SyncAddressAreaAssignmentsAction::class)->execute(
        (string) $address->getKey(),
        is_array($data['area_assignments'] ?? null) ? $data['area_assignments'] : [],
        is_string($stateId) ? $stateId : null,
        ['source' => 'ilmu360'],
    );

}

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

$committedDatabaseTests = [
    __DIR__.'/Feature/AiBudgetPolicyTest.php',
    __DIR__.'/Feature/EventMediaExtractionServiceTest.php',
    __DIR__.'/Feature/SubmitEventAiExtractionTest.php',
];

pest()->use(DatabaseTruncation::class)->in(...$committedDatabaseTests);
pest()->use(RefreshDatabase::class)->in('Browser', ...array_values(array_diff(glob(__DIR__.'/Feature/*') ?: [], $committedDatabaseTests)));

pest()->extend(TestCase::class)
    ->beforeEach(function () {
        static $livewireOwnerContextListenersRegistered = false;

        PreventRequestForgery::except('*');

        setPermissionsTeamId(null);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        OwnerContext::setForRequest(null);

        if (! $livewireOwnerContextListenersRegistered) {
            Livewire::listen('pre-mount', static function (mixed ...$_): void {
                ensureTestLivewireOwnerContext();
            });
            Livewire::listen('mount', static function (mixed ...$_): void {
                ensureTestLivewireOwnerContext();
            });
            Livewire::listen('hydrate', static function (mixed ...$_): void {
                ensureTestLivewireOwnerContext();
            });

            $livewireOwnerContextListenersRegistered = true;
        }

        $compiledViewPath = storage_path('framework/views/testing_'.ParallelTesting::token());
        $mediaTemporaryPath = storage_path('media-library/temp/testing_'.ParallelTesting::token());

        File::ensureDirectoryExists($compiledViewPath);
        File::ensureDirectoryExists($mediaTemporaryPath);
        config()->set('view.compiled', $compiledViewPath);
        config()->set('media-library.temporary_directory_path', $mediaTemporaryPath);
        // Optimizer binaries add per-conversion process overhead in tests and
        // no test asserts optimizer output.
        config()->set('media-library.image_optimizers', []);

        if (app()->resolved('blade.compiler')) {
            $compiler = app('blade.compiler');

            (function () use ($compiledViewPath): void {
                $this->cachePath = $compiledViewPath;
            })->bindTo($compiler, $compiler)();
        }

        if ($this->schemaHasTableForTest((string) config('signals.database.tables.tracked_properties', 'signal_tracked_properties'))) {
            try {
                TrackedProperty::query()->firstOrCreate(
                    ['slug' => 'ilmu360'],
                    [
                        'name' => config('app.name').' Website',
                        'write_key' => Str::random(40),
                        'domain' => parse_url((string) config('app.url'), PHP_URL_HOST),
                        'type' => (string) config('signals.defaults.property_type', 'website'),
                        'timezone' => (string) config('signals.defaults.timezone', config('app.timezone', 'UTC')),
                        'currency' => (string) config('signals.defaults.currency', 'MYR'),
                        'is_active' => true,
                    ],
                );
            } catch (Throwable) {
                // parallel process already seeded
            }
        }

        config()->set('services.turnstile.enabled', false);
        config()->set('services.turnstile.site_key');
        config()->set('services.turnstile.secret_key');
        config()->set('services.turnstile.expected_action', 'submit_event');
        config()->set('services.turnstile.hostnames', ['ilmu360.test']);

        // Bust submission option and default listing caches to prevent stale data in tests
        app(EventSubmissionOptionsCache::class)->invalidate();
        app(PublicListingsCacheInvalidator::class)->bustMajlisListing();

        // Seed title categories and titles for tests
        try {
            ensureTestMalaysiaCountry();
            app(TitleCategorySeeder::class)->run();
            app(TitleSeeder::class)->run();
        } catch (Throwable) {
            // idempotent
        }

        // Install the bootstrap donation bank catalog for the countries that
        // exist in the test database; the catalog table is the runtime source.
        try {
            seedDonationBankCatalogForTests();
        } catch (Throwable) {
            // table already initialized by a concurrent worker
        }

        // Seed common languages for tests that use the submit event form
        $testLanguageData = [
            ['code' => 'ar', 'name' => 'Arabic', 'native' => 'العربية', 'dir' => 'rtl'],
            ['code' => 'zh', 'name' => 'Chinese', 'native' => '中文', 'dir' => 'ltr'],
            ['code' => 'en', 'name' => 'English', 'native' => 'English', 'dir' => 'ltr'],
            ['code' => 'id', 'name' => 'Indonesian', 'native' => 'Bahasa Indonesia', 'dir' => 'ltr'],
            ['code' => 'jv', 'name' => 'Javanese', 'native' => 'ꦧꦱꦗꦮ', 'dir' => 'ltr'],
            ['code' => 'ms', 'name' => 'Malay', 'native' => 'bahasa Melayu', 'dir' => 'ltr'],
            ['code' => 'ta', 'name' => 'Tamil', 'native' => 'தமிழ்', 'dir' => 'ltr'],
        ];

        $now = now()->toIso8601ZuluString();

        try {
            DB::table('languages')->insertOrIgnore(array_map(static fn (array $row): array => [
                'id' => (string) str()->uuid(),
                ...$row,
                'created_at' => $now,
                'updated_at' => $now,
            ], $testLanguageData));
        } catch (Throwable) {
            // parallel process already seeded
        }
    })
    ->in('Feature', 'Browser');

/*
|--------------------------------------------------------------------------
| Real-Driver Proofs
|--------------------------------------------------------------------------
|
| These proofs start an isolated PostgreSQL 18 fixture, build a fresh worker
| database from every migration, and race independent OS processes. Setup is
| inherent, not accidental: one worker database costs about five seconds.
| They stay in CI (sharded) but are excluded from the default local run:
|
|     composer test            # without real-driver proofs
|     composer test:drivers    # only real-driver proofs
|
*/

pest()->group('real-driver')->in(
    'Feature/ShareTracking/CommittedShareSignalLateArrivalRaceTest.php',
    'Feature/ShareTracking/CommittedShareSignalRaceTest.php',
    'Feature/ShareTracking/ShareMetricRaceTest.php',
    'Feature/ShareTracking/Wp1RealDriverCollisionTest.php',
    'Feature/ShareTracking/Wp1RealDriverContactUniquenessTest.php',
    'Feature/ShareTracking/Wp2RealDriverOutcomeTest.php',
    'Feature/ShareTracking/Wp2RealDriverRaceTest.php',
    'Feature/ShareTracking/Wp3RealDriverRaceTest.php',
    'Feature/ShareTracking/Wp3SocialProfileSchemaTest.php',
    'Feature/ShareTracking/Wp3VendorSchemaTest.php',
);

/**
 * Get a language UUID by its ISO 639-1 code for use in tests.
 */
function languageId(string $code): ?string
{
    return DB::table('languages')->where('code', $code)->value('id');
}

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', fn () => $this->toBe(1));

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function addTestMember(Model $subject, Model $user, MemberRole|string $role = MemberRole::Viewer): void
{
    withGlobalOwnerContext(function () use ($role, $subject, $user): void {
        app(AddMemberAction::class)->handle(
            $subject,
            $user,
            is_string($role) ? MemberRole::from($role) : $role,
        );
    });
}

/**
 * @template TReturn
 *
 * @param  callable(): TReturn  $callback
 * @return TReturn
 */
function withGlobalOwnerContext(callable $callback): mixed
{
    return OwnerContext::withOwner(null, $callback);
}

function ensureTestLivewireOwnerContext(): void
{
    if (OwnerContext::hasOverride() || OwnerContext::resolve() instanceof Model) {
        return;
    }

    OwnerContext::setForRequest(null);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function syncPrimaryAddressForTest(mixed $model, array $attributes): Address
{
    if (! method_exists($model, 'primaryAddress') || ! method_exists($model, 'attachAddress')) {
        throw new InvalidArgumentException('Model does not support primary-address syncing in tests.');
    }

    $normalizedAttributes = normalizeTestAddressAttributes($attributes);
    $assignments = $normalizedAttributes['area_assignments'] ?? [];
    unset($normalizedAttributes['area_assignments']);

    /** @var Address|null $existingAddress */
    $existingAddress = $model->primaryAddress();

    if ($existingAddress instanceof Address) {
        $existingAddress->fill($normalizedAttributes)->save();
        app(SyncAddressAreaAssignmentsAction::class)->execute((string) $existingAddress->getKey(), $assignments, $existingAddress->state_id);
        $model->refresh();

        return $existingAddress->fresh() ?? $existingAddress;
    }

    $address = Address::query()->create($normalizedAttributes);

    $model->attachAddress($address, type: 'primary', isPrimary: true);
    app(SyncAddressAreaAssignmentsAction::class)->execute((string) $address->getKey(), $assignments, $address->state_id);
    $model->refresh();

    return $address;
}

/**
 * @param  array<string, mixed>  $attributes
 * @return array<string, mixed>
 */
function normalizeTestAddressAttributes(array $attributes): array
{
    $attributes['area_assignments'] ??= [];

    if (! array_key_exists('country_code', $attributes) || $attributes['country_code'] === null) {
        $countryId = $attributes['country_id'] ?? null;

        if (is_string($countryId) && $countryId !== '') {
            $country = AddressCountry::query()->find($countryId);

            if ($country instanceof AddressCountry) {
                $attributes['country_code'] = $country->iso2;
            }
        }
    }

    return $attributes;
}

/**
 * Create records for package models that guard attributes from mass assignment.
 *
 * @param  class-string<Model>  $modelClass
 * @param  array<string, mixed>  $attributes
 */
function createTestRecord(string $modelClass, array $attributes): Model
{
    return OwnerContext::withOwner(null, function () use ($modelClass, $attributes): Model {
        $record = new $modelClass;
        $record->forceFill($attributes);
        $record->save();

        return $record;
    });
}

function fakeGeneratedImageUpload(string $name = 'image.png', int $width = 1200, int $height = 800): UploadedFile
{
    static $encodedImages = [];

    $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'png';
    $quality = match ($extension) {
        'jpg', 'jpeg', 'webp' => 90,
        default => -1,
    };
    $key = $extension.':'.$width.':'.$height.':'.$quality;

    if (! isset($encodedImages[$key])) {
        $image = imagecreatetruecolor($width, $height);

        if ($image === false) {
            throw new RuntimeException('Unable to create image fixture.');
        }

        $background = imagecolorallocate($image, 24, 90, 160);
        $overlay = imagecolorallocate($image, 245, 248, 250);

        imagefill($image, 0, 0, $background);
        imagefilledrectangle(
            $image,
            (int) ($width * 0.12),
            (int) ($height * 0.12),
            (int) ($width * 0.88),
            (int) ($height * 0.88),
            $overlay,
        );

        ob_start();

        try {
            $encoded = match ($extension) {
                'jpg', 'jpeg' => imagejpeg($image, null, $quality),
                'gif' => imagegif($image),
                'webp' => function_exists('imagewebp') && imagewebp($image, null, $quality),
                default => imagepng($image),
            };
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        if (! $encoded || $bytes === false || $bytes === '') {
            throw new RuntimeException('Unable to encode image fixture.');
        }

        $encodedImages[$key] = $bytes;
    }

    $temporaryPath = tempnam(sys_get_temp_dir(), 'ilmu360-test-image-');

    if ($temporaryPath === false) {
        throw new RuntimeException('Unable to allocate temporary image fixture path.');
    }

    $imagePath = $temporaryPath.'.'.$extension;

    if (! rename($temporaryPath, $imagePath)) {
        unlink($temporaryPath);

        throw new RuntimeException('Unable to prepare temporary image fixture path.');
    }

    register_shutdown_function(static function () use ($imagePath): void {
        if (is_file($imagePath)) {
            unlink($imagePath);
        }
    });

    if (file_put_contents($imagePath, $encodedImages[$key]) !== strlen($encodedImages[$key])) {
        throw new RuntimeException('Unable to write image fixture.');
    }

    $mimeType = match ($extension) {
        'jpg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        default => 'image/png',
    };

    return new UploadedFile($imagePath, $name, $mimeType, null, true);
}

function fakePrayerTimesApi(): void
{
    // Submit-event feature tests do not exercise real notification delivery.
    Notification::fake();

    Http::fake([
        'api.aladhan.com/*' => Http::response([
            'code' => 200,
            'status' => 'OK',
            'data' => [
                'timings' => [
                    'Fajr' => '05:50',
                    'Dhuhr' => '13:15',
                    'Asr' => '16:40',
                    'Maghrib' => '19:25',
                    'Isha' => '20:35',
                ],
            ],
        ], 200),
    ]);
}

function prayerCacheDto(string $date = '2026-10-15', string $source = 'jakim:v2/WLY01'): PrayerTimesDTO
{
    $day = CarbonImmutable::parse($date.' 00:00:00', 'UTC');

    return new PrayerTimesDTO(
        timesUtc: [
            // Pre-dawn local clocks live on the previous UTC day, exactly
            // as real +08 provider rows serialize them.
            'fajr' => $day->subDay()->setTime(21, 50),
            'sunrise' => $day->subDay()->setTime(22, 57),
            'dhuhr' => $day->setTime(5, 2),
            'asr' => $day->setTime(8, 18),
            'maghrib' => $day->setTime(11, 2),
            'isha' => $day->setTime(12, 11),
        ],
        source: $source,
        fetchedAt: CarbonImmutable::now('UTC'),
        timezoneUsed: 'Asia/Kuala_Lumpur',
        date: $date,
        zoneOrCell: 'WLY01',
    );
}

/**
 * Stamps a hand-built monthly DTO with the owning provider's current
 * canonical fingerprint so the row survives calc pruning exactly like a
 * provider-warmed row. Unknown sources and authoritative rows pass
 * through unstamped.
 */
function prayerWithCalcFingerprint(PrayerTimesDTO $dto, string $zone = 'WLY01', string $country = 'MY'): PrayerTimesDTO
{
    $registry = app(PrayerProviderRegistry::class);

    foreach ($registry->allProviders() as $provider) {
        if (! str_starts_with($dto->source, $provider->key().':')) {
            continue;
        }

        $fingerprint = $provider->calcFingerprint($registry->canonicalZoneQuery($country, $zone, $dto->date));

        if ($fingerprint === null) {
            return $dto;
        }

        return new PrayerTimesDTO(
            timesUtc: $dto->timesUtc,
            source: $dto->source,
            fetchedAt: $dto->fetchedAt,
            timezoneUsed: $dto->timezoneUsed,
            date: $dto->date,
            zoneOrCell: $dto->zoneOrCell,
            calcFingerprint: $fingerprint,
        );
    }

    return $dto;
}

/**
 * Rewrites an event's prayer expression to the given offset through the
 * real schedule writer, keeping provenance intact. Returns the new
 * persisted start instant.
 */
function rewritePrayerExpressionOffset(Event $event, PrayerOffset $offset, CarbonImmutable $starts): CarbonImmutable
{
    $expression = EventTimeExpression::query()
        ->where('event_id', $event->getKey())
        ->where('anchor_type', 'prayer')
        ->whereNull('event_occurrence_id')
        ->whereNull('event_session_id')
        ->firstOrFail();

    $meta = $expression->metadata['prayer'] ?? [];
    $meta = is_array($meta) ? $meta : [];

    $scheduleKind = $event->schedule_kind;
    $scheduleKind = $scheduleKind instanceof ScheduleKind
        ? $scheduleKind
        : (ScheduleKind::tryFrom((string) $scheduleKind) ?? ScheduleKind::Single);

    app(SyncEventScheduleAction::class)->execute(
        event: $event->fresh() ?? $event,
        scheduleKind: $scheduleKind,
        startsAt: $starts,
        endsAt: $starts->addHours(2),
        timezone: is_string($event->timezone) && $event->timezone !== '' ? $event->timezone : 'Asia/Kuala_Lumpur',
        timingMode: TimingMode::PrayerRelative,
        prayerReference: $expression->anchor_code,
        prayerOffset: $offset->minutes(),
        prayerDisplayText: $offset->displayText(PrayerReference::from((string) $expression->anchor_code)),
        prayerSource: $meta['source'] ?? null,
        prayerFetchedAt: $meta['fetched_at'] ?? null,
        prayerZone: $meta['zone'] ?? null,
        prayerDate: $meta['prayer_date'] ?? null,
        prayerLat: isset($meta['lat']) && is_numeric($meta['lat']) ? (float) $meta['lat'] : null,
        prayerLng: isset($meta['lng']) && is_numeric($meta['lng']) ? (float) $meta['lng'] : null,
        prayerVenueId: $meta['venue_id'] ?? null,
        prayerInstitutionId: $meta['institution_id'] ?? null,
        prayerCountry: $meta['country'] ?? null,
    );

    return $starts;
}

/**
 * @return array<string, PrayerTimesDTO>
 */
function prayerCompleteMonth(string $yearMonth, string $source = 'jakim:v2/WLY01'): array
{
    $start = CarbonImmutable::parse($yearMonth.'-01', 'UTC');
    $days = [];

    for ($day = 1; $day <= $start->daysInMonth; $day++) {
        $date = $start->setDay($day)->format('Y-m-d');
        $days[$date] = prayerCacheDto($date, $source);
    }

    return $days;
}

function refreshUmmahMonthPayload(): array
{
    $day = (fn (string $date): array => [
        'date' => $date,
        'prayer_times' => [
            'imsak' => '05:30', 'fajr' => '05:40', 'sunrise' => '06:58', 'dhuhr' => '12:59',
            'asr' => '16:15', 'maghrib' => '19:01', 'isha' => '20:10',
        ],
        'prayer_datetimes' => [
            'imsak' => "{$date}T05:30:00+08:00", 'fajr' => "{$date}T05:40:00+08:00",
            'sunrise' => "{$date}T06:58:00+08:00", 'dhuhr' => "{$date}T12:59:00+08:00",
            'asr' => "{$date}T16:15:00+08:00", 'maghrib' => "{$date}T19:01:00+08:00",
            'isha' => "{$date}T20:10:00+08:00",
        ],
    ]);

    return [
        'success' => true,
        'service' => 'prayer-times-month',
        'data' => [
            'timezone' => 'Asia/Kuala_Lumpur',
            'month' => 10,
            'year' => 2026,
            'calculation_method' => 'JAKIM',
            'madhab' => 'Shafi',
            'days' => [$day('2026-10-14'), $day('2026-10-15')],
        ],
    ];
}

/**
 * @return array<string, mixed>
 */
function refreshV2Payload(): array
{
    return [
        'zone' => 'WLY01',
        'year' => 2026,
        'month' => 'OCT',
        'month_number' => 10,
        'last_updated' => null,
        'prayers' => [
            ['day' => 15, 'hijri' => '1448-05-04', 'imsak' => 1792014000, 'fajr' => 1792014600, 'syuruk' => 1792018620, 'dhuha' => 1792020120, 'dhuhr' => 1792040520, 'asr' => 1792052280, 'maghrib' => 1792062120, 'isha' => 1792066260],
        ],
    ];
}

function useFailingPrayerCacheStore(): void
{
    Cache::extend('failing-prayer-store', fn (): Repository => new Repository(new FailingPrayerCacheStore));

    // The store entry must exist: without it CacheManager throws at
    // resolution instead of exercising the failing store itself.
    config([
        'cache.stores.failing-prayer-store' => ['driver' => 'failing-prayer-store'],
        'prayer.cache.store' => 'failing-prayer-store',
    ]);
}

function submitEventPrayerFormData(array $overrides = []): array
{
    $institution = Institution::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);
    $person = Person::factory()->create([
        'status' => 'verified',
        'allow_public_event_submission' => true,
    ]);

    return array_merge([
        'title' => 'Prayer Submit Event',
        'description' => 'Prayer submit test event.',
        'event_date' => now()->addDays(5)->format('Y-m-d'),
        'prayer_time' => EventPrayerTime::SelepasMaghrib->value,
        'event_category_ids' => eventCategoryId('kuliah_ceramah'),
        'event_format' => EventFormat::Physical->value,
        'visibility' => EventVisibility::Public->value,
        'gender' => EventGenderRestriction::All->value,
        'age_group' => [EventAgeGroup::AllAges->value],
        'languages' => [languageId('ms')],
        'domain_tags' => [submitEventTerm('domain')->id],
        'discipline_tags' => [submitEventTerm('discipline')->id],
        'primary_organizer_id' => $institution->id,
        'persons' => [$person->id],
        'submitter_name' => 'Guest Submitter',
        'submitter_email' => 'guest@example.com',
        'submission_country_id' => (string) ensureTestMalaysiaCountry()->getKey(),
    ], $overrides);
}

/**
 * Resolve a Filament select's current server-side options from a Livewire test.
 *
 * Filament 5.12 renders non-native select options client-side, so rendered
 * HTML no longer carries option labels. Assert the schema contract instead.
 *
 * @return array<array-key, mixed>
 */
function submitEventFieldOptions(mixed $component, string $fieldName): array
{
    $options = [];

    $component->assertFormFieldExists($fieldName, function (Select $field) use (&$options): bool {
        $options = $field->getOptions();

        return true;
    });

    return $options;
}

/**
 * @param  list<EventPrayerTime>  $present
 * @param  list<EventPrayerTime>  $absent
 */
function assertSubmitEventPrayerOptions(mixed $component, array $present, array $absent = []): void
{
    $options = submitEventFieldOptions($component, 'prayer_time');

    foreach ($present as $prayerTime) {
        expect($options)->toHaveKey($prayerTime->value)
            ->and($options[$prayerTime->value])->toBe($prayerTime->getLabel());
    }

    foreach ($absent as $prayerTime) {
        expect($options)->not->toHaveKey($prayerTime->value);
    }
}

/**
 * @param  array<string, mixed>  $state
 */
function setSubmitEventFormState(mixed $component, array $state): mixed
{
    $nonUploadState = [];

    foreach ($state as $field => $value) {
        if (
            $value instanceof UploadedFile ||
            (is_array($value) && isset($value[0]) && $value[0] instanceof UploadedFile)
        ) {
            $component->set("data.{$field}", $value);

            continue;
        }

        $nonUploadState[$field] = $value;
    }

    if ($nonUploadState !== []) {
        if (method_exists($component, 'fillForm')) {
            $component->fillForm($nonUploadState);
        } else {
            foreach ($nonUploadState as $field => $value) {
                $component->set("data.{$field}", $value);
            }
        }
    }

    return $component;
}

function submitEventTerm(string $taxonomyCode): EventTerm
{
    $taxonomy = EventTaxonomy::query()->firstOrCreate(
        ['code' => $taxonomyCode],
        ['name' => ucfirst($taxonomyCode), 'is_active' => true],
    );

    return EventTerm::query()->create([
        'event_taxonomy_id' => $taxonomy->id,
        'code' => "test-{$taxonomyCode}-".Str::lower(Str::random(8)),
        'name' => ucfirst($taxonomyCode),
        'sort_order' => 0,
        'is_active' => true,
    ]);
}

function eventCategoryId(string $code): string
{
    $taxonomy = EventTaxonomy::query()->firstOrCreate(
        ['code' => 'event_category'],
        ['name' => 'Event Category', 'is_hierarchical' => true, 'is_active' => true],
    );

    $term = EventTerm::query()
        ->where('event_taxonomy_id', $taxonomy->getKey())
        ->where('code', $code)
        ->first();

    if (! $term instanceof EventTerm) {
        app(EventTaxonomySeeder::class)->run();
        $term = EventTerm::query()
            ->where('event_taxonomy_id', $taxonomy->getKey())
            ->where('code', $code)
            ->firstOrFail();
    }

    return (string) $term->getKey();
}

function ensureTestAddressCountry(
    string $iso2,
    string $name,
    ?string $iso3 = null,
    array $timezones = ['UTC'],
    ?string $phoneCode = null,
): AddressCountry {
    $iso2 = strtoupper($iso2);

    /** @var AddressCountry|null $country */
    $country = AddressCountry::query()->where('iso2', $iso2)->first();

    if (! $country instanceof AddressCountry) {
        $country = AddressCountry::query()->create([
            'name' => $name,
            'iso2' => $iso2,
            'iso3' => $iso3,
            'phone_code' => $phoneCode,
            'region' => 'Asia',
            'subregion' => 'South-Eastern Asia',
        ]);
    }

    foreach ($timezones as $timezoneName) {
        $timezone = Timezone::query()->firstOrCreate(['name' => $timezoneName]);

        DB::table(AddressingTableResolver::resolve('country_timezone_links'))->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'country_id' => $country->getKey(),
            'timezone_id' => $timezone->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $country;
}

function ensureTestMalaysiaCountry(): AddressCountry
{
    return ensureTestAddressCountry(
        iso2: 'MY',
        name: 'Malaysia',
        iso3: 'MYS',
        timezones: ['Asia/Kuala_Lumpur'],
        phoneCode: '60',
    );
}

function testMalaysiaCountryId(): string
{
    return (string) ensureTestMalaysiaCountry()->getKey();
}

/**
 * Initialize the admin-managed donation bank catalog for every country that
 * currently exists in the test database.
 *
 * The catalog table is the runtime source, so tests that exercise bank
 * validation need the bootstrap data installed. The seeder only initializes a
 * country without entries, so calling it again after creating another country
 * never overwrites earlier seeds.
 */
function seedDonationBankCatalogForTests(): void
{
    app(DonationBankCatalogSeeder::class)->run();
}

function createTestAddressArea(
    string $name,
    int $level,
    ?AddressArea $parent = null,
    ?AddressCountry $country = null,
    ?string $type = null,
): AddressArea {
    $country ??= ensureTestMalaysiaCountry();
    $type ??= match ($level) {
        1 => 'state',
        2 => 'district',
        3 => 'subdistrict',
        4 => 'locality',
        default => 'area',
    };

    $area = AddressArea::query()->firstOrCreate(
        [
            'country_id' => (string) $country->getKey(),
            'parent_id' => $parent?->getKey(),
            'type' => $type,
            'level' => $level,
            'name' => $name,
        ],
        [
            'country_code' => $country->iso2,
            'slug' => Str::slug($name.'-'.$type.'-'.Str::lower(Str::random(6))),
            'source' => 'tests',
            'source_id' => (string) Str::ulid(),
            'parent_source_id' => $parent?->source_id,
        ],
    );

    if ($parent instanceof AddressArea) {
        AddressAreaRelationship::query()->firstOrCreate(
            [
                'parent_address_area_id' => $parent->getKey(),
                'child_address_area_id' => $area->getKey(),
            ],
            [
                'relationship_type' => 'contains',
                'hierarchy_type' => 'administrative',
                'source' => 'tests',
            ],
        );
    }

    return $area;
}

/**
 * Canonical MY product geography fixture:
 * - package State/City tables for state_id/city_id
 * - AddressArea tree for administrative district + subdivision assignments
 * - area_tree_root is AddressArea level-1 used only as parent for district nodes (never address FK)
 *
 * @return array{
 *     country: AddressCountry,
 *     state: State,
 *     city: City|null,
 *     area_tree_root: AddressArea,
 *     district: AddressArea,
 *     subdistrict: AddressArea,
 *     address: array<string, mixed>
 * }
 */
function createTestPackageGeography(
    string $stateName = 'Selangor',
    string $districtName = 'Petaling',
    ?string $subdistrictName = null,
    ?string $cityName = null,
    ?AddressCountry $country = null,
): array {
    $country ??= ensureTestMalaysiaCountry();

    $packageState = State::query()->firstOrCreate(
        [
            'country_id' => (string) $country->getKey(),
            'name' => $stateName,
        ],
        [
            'code' => null,
        ],
    );

    $city = null;
    if ($cityName !== null && $cityName !== '') {
        $city = City::query()->firstOrCreate(
            [
                'state_id' => (string) $packageState->getKey(),
                'name' => $cityName,
            ],
            [
                'country_id' => (string) $country->getKey(),
            ],
        );
    }

    $areaTreeRoot = createTestAddressArea($stateName, 1, country: $country, type: 'state');
    $district = createTestAddressArea($districtName, 2, parent: $areaTreeRoot, country: $country, type: 'district');
    $subdistrict = $subdistrictName !== null
        ? createTestAddressArea($subdistrictName, 3, parent: $district, country: $country, type: 'subdistrict')
        : null;

    $areaStateLink = AddressAreaStateLink::query()->firstOrCreate(
        [
            'address_area_id' => $areaTreeRoot->getKey(),
            'state_id' => $packageState->getKey(),
        ],
        [
            'hierarchy_type' => 'administrative',
        ],
    );

    return [
        'country' => $country,
        'state' => $packageState,
        'city' => $city,
        'area_state_link' => $areaStateLink,
        'area_tree_root' => $areaTreeRoot,
        'district' => $district,
        'subdistrict' => $subdistrict,
        'address' => [
            'country_id' => (string) $country->getKey(),
            'state_id' => (string) $packageState->getKey(),
            'city_id' => $city instanceof City ? (string) $city->getKey() : null,
            'area_assignments' => array_filter([
                'administrative_district' => (string) $district->getKey(),
                'administrative_subdivision' => $subdistrict instanceof AddressArea ? (string) $subdistrict->getKey() : null,
            ]),
            'state' => $stateName,
            'city' => $cityName ?? $subdistrictName,
        ],
    ];
}

/**
 * Start a Google OAuth flow through the redirect endpoint and return the
 * opaque state issued for the provider callback.
 *
 * Must run before Socialite::fake() so the real driver builds the auth URL.
 *
 * @param  array<string, mixed>  $parameters
 */
function googleOAuthState(array $parameters = []): string
{
    $response = test()->get(route('socialite.redirect', ['provider' => 'google', ...$parameters]));
    $response->assertRedirect();

    // The test client does not persist cookies across requests the way a
    // browser does, so carry the encrypted verifier cookie forward
    // explicitly (resent verbatim, exactly as a browser would).
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getName() === OAuthTransactionStore::VERIFIER_COOKIE) {
            test()->withUnencryptedCookie($cookie->getName(), (string) $cookie->getValue());
        }
    }

    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);

    $state = $query['state'] ?? null;

    if (! is_string($state) || $state === '') {
        test()->fail('Google OAuth redirect did not issue a state parameter.');
    }

    return $state;
}

/**
 * Run a cross-domain Google OAuth callback and return the handoff token.
 *
 * Requires bridge-mode configuration (services.google.redirect on a different
 * host than app.url). Asserts the callback redirects to the canonical
 * complete endpoint instead of logging in on the callback host.
 *
 * @param  array<string, mixed>  $socialUserAttributes
 * @param  array<string, mixed>  $redirectParameters
 */
function googleOAuthHandoffToken(array $socialUserAttributes = [], array $redirectParameters = []): string
{
    $state = googleOAuthState($redirectParameters);

    Socialite::fake('google', SocialiteUser::fake([
        'id' => 'google-bridge-123',
        'name' => 'Bridge User',
        'email' => 'bridge@example.com',
        'avatar' => 'https://example.com/bridge.jpg',
        'email_verified' => true,
        'hd' => 'example.com',
        ...$socialUserAttributes,
    ]));

    $response = test()->get(route('socialite.callback', ['provider' => 'google', 'state' => $state]));
    $response->assertRedirect();

    $location = (string) $response->headers->get('Location');
    $expected = rtrim((string) config('app.url'), '/').'/oauth/google/complete?token=';

    test()->assertStringStartsWith($expected, $location);

    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $token = $query['token'] ?? null;

    if (! is_string($token) || $token === '') {
        test()->fail('Cross-domain callback did not issue a handoff token.');
    }

    return $token;
}

/**
 * Test-only admin event model hydration; production consumers call the
 * Events-owned scalar AdminEventWriter instead of an obsolete root Action.
 *
 * @param  array<string, mixed>  $data
 */
function saveAdminEventForTest(array $data, User $actor, ?Event $event = null): Event
{
    $id = app(AdminEventWriter::class)->save($data, (string) $actor->getKey(), $event?->getKey());

    return Event::query()->with(['accessPolicy', 'references', 'series', 'classifications', 'keyPeople', 'languages', 'media', 'institution', 'venue', 'primaryLocation.venueSpace'])->findOrFail($id);
}

/**
 * Test-only model hydration for the Events public announcement contract.
 * Production code receives IDs and has no former root Action alias.
 *
 * @param  array<string, mixed>  $changes
 */
function publishEventChangeForTest(
    Event $event,
    User $actor,
    EventChangeType|string $type,
    ?string $publicMessage,
    ?string $internalNote = null,
    ?Event $replacementEvent = null,
    array $changes = [],
    bool $notify = true,
    EventChangeSeverity|string|null $severity = null,
): EventChangeAnnouncement {
    $id = app(EventChangePublisher::class)->publish(
        eventId: (string) $event->getKey(),
        actorId: (string) $actor->getKey(),
        type: $type,
        publicMessage: $publicMessage,
        internalNote: $internalNote,
        replacementEventId: $replacementEvent instanceof Event ? (string) $replacementEvent->getKey() : null,
        changes: $changes,
        notify: $notify,
        severity: $severity instanceof EventChangeSeverity ? $severity->value : $severity,
    );

    return EventChangeAnnouncement::query()->with(['event', 'replacementEvent'])->findOrFail($id);
}

function createContributionInstitution(array $payload, User $proposer): Institution
{
    return Institution::query()->findOrFail(
        app(App\Features\Institutions\Api\InstitutionWorkflow::class)->createFromContribution($payload, (string) $proposer->getKey()),
    );
}

function createContributionPerson(array $payload, User $proposer): Person
{
    return Person::query()->findOrFail(
        app(App\Features\Persons\Api\PersonWorkflow::class)->createFromContribution($payload, (string) $proposer->getKey()),
    );
}

function createContributionReference(array $payload): App\Features\References\Models\Reference
{
    return App\Features\References\Models\Reference::query()->withoutOwnerScope()->findOrFail(
        app(App\Features\References\Api\ReferenceWorkflow::class)->createFromContribution($payload),
    );
}
