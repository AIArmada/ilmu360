<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;

return [

    'driver' => env('SCOUT_DRIVER', 'collection'),

    'prefix' => env('SCOUT_PREFIX', ''),

    'queue' => env('SCOUT_QUEUE', false)
        ? [
            'connection' => env('SCOUT_QUEUE_CONNECTION', env('QUEUE_CONNECTION', 'database')),
            'queue' => env('SCOUT_QUEUE_NAME'),
        ]
        : false,

    /*
    |--------------------------------------------------------------------------
    | Database Transactions
    |--------------------------------------------------------------------------
    |
    | This configuration option determines if your data will only be synced
    | with your search indexes after every open database transaction has
    | been committed, thus preventing any discarded data from syncing.
    |
    */

    'after_commit' => env('SCOUT_AFTER_COMMIT', true),

    'chunk' => [
        'searchable' => 500,
        'unsearchable' => 500,
    ],

    'soft_delete' => false,

    'identify' => env('SCOUT_IDENTIFY', false),

    'algolia' => [
        'id' => env('ALGOLIA_APP_ID', ''),
        'secret' => env('ALGOLIA_SECRET', ''),
        'index-settings' => [
            // 'users' => [
            //     'searchableAttributes' => ['id', 'name', 'email'],
            //     'attributesForFaceting'=> ['filterOnly(email)'],
            // ],
        ],
    ],

    'meilisearch' => [
        'host' => env('MEILISEARCH_HOST', 'http://localhost:7700'),
        'key' => env('MEILISEARCH_KEY'),
        'index-settings' => [
            // 'users' => [
            //     'filterableAttributes'=> ['id', 'name', 'email'],
            // ],
        ],
    ],

    'typesense' => [
        'client-settings' => [
            'api_key' => env('TYPESENSE_API_KEY', 'xyz'),
            'nodes' => [
                [
                    'host' => env('TYPESENSE_HOST', 'localhost'),
                    'port' => env('TYPESENSE_PORT', '8108'),
                    'path' => env('TYPESENSE_PATH', ''),
                    'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
                ],
            ],
            'nearest_node' => [
                'host' => env('TYPESENSE_HOST', 'localhost'),
                'port' => env('TYPESENSE_PORT', '8108'),
                'path' => env('TYPESENSE_PATH', ''),
                'protocol' => env('TYPESENSE_PROTOCOL', 'http'),
            ],
            'connection_timeout_seconds' => env('TYPESENSE_CONNECTION_TIMEOUT_SECONDS', 2),
            'healthcheck_interval_seconds' => env('TYPESENSE_HEALTHCHECK_INTERVAL_SECONDS', 30),
            'num_retries' => 0,
        ],
        // 'max_total_results' => env('TYPESENSE_MAX_TOTAL_RESULTS', 1000),
        'model-settings' => [
            Event::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'id', 'type' => 'string'],
                        ['name' => 'title', 'type' => 'string'],
                        ['name' => 'description', 'type' => 'string', 'optional' => true],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'person_names', 'type' => 'string', 'optional' => true],
                        ['name' => 'institution_id', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'institution_name', 'type' => 'string', 'optional' => true],
                        ['name' => 'venue_id', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'venue_name', 'type' => 'string', 'optional' => true],
                        ['name' => 'country_code', 'type' => 'string', 'optional' => true],
                        ['name' => 'country_id', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'state_id', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'city_id', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'administrative_division', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'administrative_district', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'administrative_subdivision', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'postal_locality', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'city', 'type' => 'string', 'optional' => true],
                        ['name' => 'state', 'type' => 'string', 'optional' => true],
                        ['name' => 'postcode', 'type' => 'string', 'optional' => true],
                        ['name' => 'language_codes', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'gender', 'type' => 'string', 'facet' => true],
                        ['name' => 'age_group', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'event_format', 'type' => 'string', 'facet' => true],
                        ['name' => 'children_allowed', 'type' => 'bool', 'facet' => true],
                        ['name' => 'is_muslim_only', 'type' => 'bool', 'facet' => true],
                        ['name' => 'has_event_url', 'type' => 'bool', 'facet' => true],
                        ['name' => 'has_live_url', 'type' => 'bool', 'facet' => true],
                        ['name' => 'has_end_time', 'type' => 'bool', 'facet' => true],
                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'visibility', 'type' => 'string', 'facet' => true],
                        ['name' => 'occurrence_status', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'timing_mode', 'type' => 'string', 'facet' => true],
                        ['name' => 'discipline_tag_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'domain_tag_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'source_tag_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'issue_tag_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'taxonomy_term_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'taxonomy_codes', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'reference_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'person_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'key_person_roles', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'key_person_person_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'person_in_charge_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'person_in_charge_names', 'type' => 'string', 'optional' => true],
                        ['name' => 'moderator_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'imam_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'khatib_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'bilal_ids', 'type' => 'string[]', 'optional' => true, 'facet' => true],
                        ['name' => 'starts_at', 'type' => 'int64'],
                        ['name' => 'ends_at', 'type' => 'int64', 'optional' => true],
                        ['name' => 'saves_count', 'type' => 'int64', 'optional' => true],
                        ['name' => 'registrations_count', 'type' => 'int64', 'optional' => true],
                        ['name' => 'location', 'type' => 'geopoint', 'optional' => true],
                        ['name' => 'document_revision', 'type' => 'string', 'optional' => true],
                    ],
                    'default_sorting_field' => 'starts_at',
                ],
                'search-parameters' => [
                    'query_by' => 'title,description,person_names,institution_name,venue_name',
                ],
            ],
            Person::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'id', 'type' => 'string'],
                        ['name' => 'name', 'type' => 'string'],
                        ['name' => 'middle_name', 'type' => 'string', 'optional' => true],
                        ['name' => 'family_name', 'type' => 'string', 'optional' => true],
                        ['name' => 'formatted_name', 'type' => 'string'],
                        ['name' => 'person_names', 'type' => 'string', 'optional' => true],
                        ['name' => 'search_text', 'type' => 'string'],
                        ['name' => 'job_title', 'type' => 'string', 'optional' => true],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'gender', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'country_code', 'type' => 'string', 'optional' => true],
                        ['name' => 'city', 'type' => 'string', 'optional' => true],
                        ['name' => 'state', 'type' => 'string', 'optional' => true],
                        ['name' => 'postcode', 'type' => 'string', 'optional' => true],
                        ['name' => 'updated_at', 'type' => 'int64'],
                        ['name' => 'document_revision', 'type' => 'string', 'optional' => true],
                    ],
                    'default_sorting_field' => 'updated_at',
                ],
                'search-parameters' => [
                    'query_by' => 'formatted_name,person_names,search_text,name,job_title',
                ],
            ],
            Institution::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'id', 'type' => 'string'],
                        ['name' => 'type', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'name', 'type' => 'string'],
                        ['name' => 'display_name', 'type' => 'string'],
                        ['name' => 'nicknames', 'type' => 'string[]', 'optional' => true],
                        ['name' => 'description', 'type' => 'string', 'optional' => true],
                        ['name' => 'search_text', 'type' => 'string'],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'published_at', 'type' => 'int64', 'optional' => true, 'facet' => true],
                        ['name' => 'country_code', 'type' => 'string', 'optional' => true],
                        ['name' => 'city', 'type' => 'string', 'optional' => true],
                        ['name' => 'state', 'type' => 'string', 'optional' => true],
                        ['name' => 'postcode', 'type' => 'string', 'optional' => true],
                        ['name' => 'updated_at', 'type' => 'int64'],
                        ['name' => 'document_revision', 'type' => 'string', 'optional' => true],
                    ],
                    'default_sorting_field' => 'updated_at',
                ],
                'search-parameters' => [
                    'query_by' => 'display_name,name,nicknames,description,search_text',
                ],
            ],
            Reference::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'id', 'type' => 'string'],
                        ['name' => 'title', 'type' => 'string'],
                        ['name' => 'authors', 'type' => 'string[]', 'optional' => true],
                        ['name' => 'parent_id', 'type' => 'string', 'optional' => true],
                        ['name' => 'record_kind', 'type' => 'string', 'facet' => true],
                        ['name' => 'edition_number', 'type' => 'int32', 'optional' => true],
                        ['name' => 'edition_label', 'type' => 'string', 'optional' => true],
                        ['name' => 'isbn', 'type' => 'string', 'optional' => true],
                        ['name' => 'language', 'type' => 'string', 'optional' => true],
                        ['name' => 'url', 'type' => 'string', 'optional' => true],
                        ['name' => 'part_type', 'type' => 'string', 'optional' => true],
                        ['name' => 'part_number', 'type' => 'string', 'optional' => true],
                        ['name' => 'part_label', 'type' => 'string', 'optional' => true],
                        ['name' => 'display_title', 'type' => 'string', 'optional' => true],
                        ['name' => 'type', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'publication_year', 'type' => 'int32', 'optional' => true],
                        ['name' => 'publisher', 'type' => 'string', 'optional' => true],
                        ['name' => 'description', 'type' => 'string', 'optional' => true],
                        ['name' => 'search_text', 'type' => 'string'],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'published_at', 'type' => 'int64', 'optional' => true],
                        ['name' => 'updated_at', 'type' => 'int64'],
                        ['name' => 'document_revision', 'type' => 'string', 'optional' => true],
                    ],
                    'default_sorting_field' => 'updated_at',
                ],
                'search-parameters' => [
                    'query_by' => 'display_title,title,authors,publisher,edition_label,isbn,language,description,search_text',
                ],
            ],
            Venue::class => [
                'collection-schema' => [
                    'fields' => [
                        ['name' => 'id', 'type' => 'string'],
                        ['name' => 'name', 'type' => 'string'],
                        ['name' => 'slug', 'type' => 'string'],
                        ['name' => 'description', 'type' => 'string', 'optional' => true],
                        ['name' => 'venue_type', 'type' => 'string', 'optional' => true, 'facet' => true],
                        ['name' => 'status', 'type' => 'string', 'facet' => true],
                        ['name' => 'visibility', 'type' => 'string', 'facet' => true],
                        ['name' => 'search_text', 'type' => 'string'],
                        ['name' => 'institution_names', 'type' => 'string[]', 'optional' => true],
                        ['name' => 'facility_names', 'type' => 'string[]', 'optional' => true],
                        ['name' => 'country_code', 'type' => 'string', 'optional' => true],
                        ['name' => 'city', 'type' => 'string', 'optional' => true],
                        ['name' => 'state', 'type' => 'string', 'optional' => true],
                        ['name' => 'postcode', 'type' => 'string', 'optional' => true],
                        ['name' => 'updated_at', 'type' => 'int64'],
                        ['name' => 'document_revision', 'type' => 'string', 'optional' => true],
                    ],
                    'default_sorting_field' => 'updated_at',
                ],
                'search-parameters' => [
                    'query_by' => 'name,search_text,institution_names,facility_names,slug',
                ],
            ],
        ],
        'import_action' => env('TYPESENSE_IMPORT_ACTION', 'upsert'),
    ],

];
