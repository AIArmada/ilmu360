<?php

declare(strict_types=1);

$defaults = require dirname(__DIR__).'/vendor/aiarmada/signals/config/signals.php';

$defaults['features']['privacy']['property_allowlist'] = array_values(array_unique([
    ...$defaults['features']['privacy']['property_allowlist'],
    'action',
    'batch_index',
    'category',
    'client_build',
    'client_family',
    'client_name',
    'client_origin_source',
    'client_transport',
    'client_version',
    'component',
    'entrypoint',
    'entity_id',
    'entity_type',
    'event_label',
    'has_email',
    'interaction_type',
    'method',
    'notification_id',
    'previous_screen_name',
    'request_method',
    'route_name',
    'screen_name',
    'surface',
    'telemetry_channel',
    'updated_count',
]));

$defaults['ingestion']['browser']['event_allowlist'] = array_values(array_unique([
    ...$defaults['ingestion']['browser']['event_allowlist'],
    'checkout.*',
    'product.*',
    'screen.*',
    'ui.*',
    'search.*',
    'listing.*',
    'filter.*',
    'navigation.*',
    'submission.*',
    'engagement.*',
    'share.*',
]));

return array_replace_recursive($defaults, [
    'features' => [
        'auth_tracking' => ['enabled' => false],
        'geolocation' => [
            'enabled' => false,
            'reverse_geocode' => ['enabled' => false],
        ],
        'monetary' => ['enabled' => false],
    ],
    'integrations' => [
        'browser' => [
            'enabled' => true,
            'auto_inject' => false,
            'consent' => ['enabled' => true],
            'tracked_property' => [
                'slug' => 'ilmu360',
                'name' => 'ilmu360',
            ],
            'identify' => ['enabled' => false],
            'geolocation' => ['enabled' => false],
        ],
        'cart' => ['enabled' => true],
    ],
    'ingestion' => [
        'browser' => ['max_string_bytes' => 2048],
    ],
    'http' => [
        'prefix' => 'api/v1/signals',
        'exports_enabled' => true,
    ],
]);
