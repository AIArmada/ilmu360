<?php

declare(strict_types=1);

use App\Features\Prayer\Services\AladhanPrayerProvider;
use App\Features\Prayer\Services\JakimMirrorProvider;
use App\Features\Prayer\Services\JakimZoneResolver;
use App\Features\Prayer\Services\NullPrayerTimesProvider;
use App\Features\Prayer\Services\NullZoneResolver;
use App\Features\Prayer\Services\UmmahPrayerProvider;

return [

    'enabled' => (bool) env('PRAYER_PROVIDERS_ENABLED', false),

    'monitored_queues' => null,

    'provider_map' => [
        'jakim' => JakimMirrorProvider::class,
        'ummah' => UmmahPrayerProvider::class,
        'aladhan' => AladhanPrayerProvider::class,
        'null' => NullPrayerTimesProvider::class,
    ],

    'providers' => [
        'MY' => ['jakim', 'ummah', 'aladhan'],
    ],

    'providers_default' => ['ummah', 'aladhan'],

    'zone_resolvers' => [
        'MY' => JakimZoneResolver::class,
    ],

    'zone_resolver_default' => NullZoneResolver::class,

    'country_timezones' => [
        'MY' => 'Asia/Kuala_Lumpur',
    ],

    'country_timezone_default' => 'UTC',

    /*
    |--------------------------------------------------------------------------
    | Calculation methods per country (coordinate providers)
    |--------------------------------------------------------------------------
    |
    | Ummah method keys from the live /api/prayer-times/methods payload;
    | Aladhan consumes the matching numeric method. Defaults apply when a
    | country has no row.
    |
    */

    'methods' => [
        'default' => ['ummah' => 'MuslimWorldLeague', 'madhab' => 'Shafi', 'aladhan' => 3],
        'MY' => ['ummah' => 'malaysia', 'madhab' => 'Shafi', 'aladhan' => 17],
        'SG' => ['ummah' => 'Singapore', 'madhab' => 'Shafi', 'aladhan' => 11],
    ],

    'ramadan' => [
        // Official declarations keyed by ISO2 country (or authority) code.
        // ONLY actual declarations belong here: announced windows are
        // exact and suppress the ±1-day estimate tolerance, so forecast
        // years must stay out until their declaration process concludes
        // (a declared boundary may legitimately differ from any forecast).
        // Countries — and future seasons — without a row use the tabular
        // estimate. Windows store Tarawih evenings (one day before the
        // corresponding fasting dates). MY rows verified against JAKIM
        // e-Solat tarikhtakwim (hisab-based; re-confirm after the formal
        // rukyah announcement): 2026 fasting Feb 19–Mar 20, 2027 fasting
        // Feb 8–Mar 9. No 2028 row: the endpoint returns incoherent
        // 1449 dates (day-zero rows), so 2028 stays on the estimate.
        'announced' => [
            'MY' => [
                2026 => ['start' => '02-18', 'end' => '03-19'],
                2027 => ['start' => '02-07', 'end' => '03-08'],
            ],
        ],
    ],

    'http_timeout' => (int) env('PRAYER_HTTP_TIMEOUT', 3),

    'breaker' => [
        'threshold' => (int) env('PRAYER_BREAKER_THRESHOLD', 5),
        'cooldown' => (int) env('PRAYER_BREAKER_COOLDOWN', 300),
    ],

    'jakim' => [
        'base_url' => env('PRAYER_JAKIM_BASE_URL', 'https://api.waktusolat.app'),
    ],

    'ummah' => [
        'base_url' => env('PRAYER_UMMAH_BASE_URL', 'https://ummahapi.com/api'),
    ],

    'aladhan' => [
        'base_url' => env('PRAYER_ALADHAN_BASE_URL', 'https://api.aladhan.com/v1'),
    ],

    'cache' => [
        'store' => env('PRAYER_CACHE_STORE'),
        'prefix' => env('PRAYER_CACHE_PREFIX', 'prayer:v3'),
        'daily_ttl' => (int) env('PRAYER_CACHE_DAILY_TTL', 86400),
        'negative_ttl' => (int) env('PRAYER_CACHE_NEGATIVE_TTL', 300),
    ],

];
