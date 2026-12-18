<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;

return [
    'performance_logging' => (bool) env('DISCOVERY_PERFORMANCE_LOGGING', false),

    'cache' => [
        'store' => env('DISCOVERY_CACHE_STORE'),
        'generation_store' => env('DISCOVERY_GENERATION_STORE', 'database'),
        'enabled' => (bool) env('DISCOVERY_CACHE_ENABLED', true),
        'ttls' => [
            'catalog' => 3600,
            'search_public' => 300,
            'default_schedule' => 60,
            'homepage_featured' => 120,
            'homepage_stats' => 300,
            'submission_options' => 900,
            'health_check' => 45,
            'sitemap' => 3600,
            'http_catalog_max_age' => 300,
            'http_catalog_stale_while_revalidate' => 600,
        ],
        'versions' => [
            'catalogs_geography' => 'discovery:v:catalogs:geography',
            'catalogs_categories' => 'discovery:v:catalogs:categories',
            'catalogs_taxonomy_terms' => 'discovery:v:catalogs:taxonomy_terms',
            'catalogs_languages' => 'discovery:v:catalogs:languages',
            'catalogs_banks' => 'discovery:v:catalogs:banks',
            'catalogs_references' => 'discovery:v:catalogs:references',
            'catalogs_titles' => 'discovery:v:catalogs:titles',
            'events_schedule' => 'discovery:v:events:schedule',
            'homepage_stats' => 'discovery:v:homepage:stats',
            'institutions_search' => 'discovery:v:institutions:search',
            'institutions_listing' => 'discovery:v:institutions:listing',
            'persons_search' => 'discovery:v:persons:search',
            'persons_listing' => 'discovery:v:persons:listing',
            'persons_featured' => 'discovery:v:persons:featured',
            'references_search' => 'discovery:v:references:search',
            'references_listing' => 'discovery:v:references:listing',
            'venues_search' => 'discovery:v:venues:search',
            'submission_events' => 'discovery:v:submission:events',
            'submission_institutions' => 'discovery:v:submission:institutions',
            'submission_persons' => 'discovery:v:submission:persons',
            'inspirations' => 'discovery:v:inspirations',
            'sitemap' => 'discovery:v:sitemap',
        ],
    ],

    'pagination' => [
        'max_offset' => 10000,
    ],

    'search' => [
        'driver' => env('DISCOVERY_SEARCH_DRIVER'),
        'result_limit' => 250,
        'fuzzy_candidate_limit' => 1500,
        'pg_trgm_threshold' => 0.25,
        'circuit_failure_threshold' => (int) env('DISCOVERY_SEARCH_CIRCUIT_FAILURE_THRESHOLD', 3),
        'circuit_cooldown_seconds' => (int) env('DISCOVERY_SEARCH_CIRCUIT_COOLDOWN_SECONDS', 120),
        'circuit_window_seconds' => (int) env('DISCOVERY_SEARCH_CIRCUIT_WINDOW_SECONDS', 300),
    ],

    'typesense' => [
        'enabled' => (bool) env('DISCOVERY_TYPESENSE_ENABLED', false),
        'outbox_enabled' => (bool) env('DISCOVERY_TYPESENSE_OUTBOX_ENABLED', false),
        'aliases' => [
            'events' => env('DISCOVERY_TYPESENSE_EVENTS_ALIAS', 'events_v1'),
            'institutions' => env('DISCOVERY_TYPESENSE_INSTITUTIONS_ALIAS', 'institutions_v1'),
            'persons' => env('DISCOVERY_TYPESENSE_PERSONS_ALIAS', 'persons_v1'),
            'references' => env('DISCOVERY_TYPESENSE_REFERENCES_ALIAS', 'references_v1'),
            'venues' => env('DISCOVERY_TYPESENSE_VENUES_ALIAS', 'venues_v1'),
        ],
        'lag_threshold_seconds' => (int) env('DISCOVERY_TYPESENSE_LAG_THRESHOLD_SECONDS', 300),
        'readiness_ttl_seconds' => (int) env('DISCOVERY_TYPESENSE_READINESS_TTL_SECONDS', 90),
        'lease_seconds' => (int) env('DISCOVERY_TYPESENSE_LEASE_SECONDS', 120),
        'max_attempts' => (int) env('DISCOVERY_TYPESENSE_MAX_ATTEMPTS', 5),
        'backoff_base_seconds' => (int) env('DISCOVERY_TYPESENSE_BACKOFF_BASE_SECONDS', 30),
        'backoff_cap_seconds' => (int) env('DISCOVERY_TYPESENSE_BACKOFF_CAP_SECONDS', 1800),
        'completed_retention_days' => (int) env('DISCOVERY_TYPESENSE_RETENTION_DAYS', 30),
        'request_deadline_seconds' => (float) env('DISCOVERY_TYPESENSE_REQUEST_DEADLINE_SECONDS', 2),
        'connect_timeout_seconds' => (float) env('DISCOVERY_TYPESENSE_CONNECT_TIMEOUT_SECONDS', 1),
        'search_key' => env('TYPESENSE_SEARCH_API_KEY'),
        'indexing_key' => env('TYPESENSE_INDEXING_API_KEY'),
        'surface_models' => [
            'events' => Event::class,
            'institutions' => Institution::class,
            'persons' => Person::class,
            'references' => Reference::class,
            'venues' => Venue::class,
        ],
        'max_stale_ratio' => (float) env('DISCOVERY_TYPESENSE_MAX_STALE_RATIO', 0.2),
        'max_refill_fetches' => (int) env('DISCOVERY_TYPESENSE_MAX_REFILL_FETCHES', 2),
    ],
];
