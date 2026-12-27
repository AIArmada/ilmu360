<?php

declare(strict_types=1);

$defaults = require __DIR__.'/../vendor/aiarmada/signals/config/signals.php';

$defaults['features']['privacy']['properties']['allowlist'] = array_values(array_unique([
    ...$defaults['features']['privacy']['properties']['allowlist'],
    'category',
    'client_name',
    'currently_going',
    'currently_going_only',
    'currently_saved',
    'currently_saved_only',
    'direct_free_registration',
    'entrypoint',
    'event_label',
    'has_email',
    'interaction_type',
    'is_paid',
    'method',
    'mode',
    'open',
    'previous_screen_name',
    'registration_mode',
    'request_method',
    'route_name',
    'scope_type',
    'screen_name',
    'subject_type',
    'ticket_type_id',
    'updated_count',
]));

$defaults['ingestion']['browser']['event_allowlist'] = array_values(array_unique([
    ...$defaults['ingestion']['browser']['event_allowlist'],
    'checkout.*',
    'commerce.*',
    'contribution.*',
    'engagement.*',
    'event.*',
    'filter.*',
    'listing.*',
    'membership.*',
    'navigation.*',
    'product.*',
    'saved_search.*',
    'screen.*',
    'search.*',
    'share.*',
    'submission.*',
    'ui.*',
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
    'reporting' => [
        'custom_dimensions' => ['surface', 'filter_keys'],
    ],
    'http' => [
        'prefix' => 'api/v1/signals',
        'exports_enabled' => true,
    ],
]);
