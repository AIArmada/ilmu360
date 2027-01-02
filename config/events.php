<?php

declare(strict_types=1);

use AIArmada\Events\Features\Registrations\Models\EventRegistrationQuestion;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\EventCardRelationshipProvider;
use App\Features\Places\Models\Space;
use App\Features\Places\Models\Venue;
use App\Features\Registration\Models\EventCheckin;
use App\Features\Registration\Models\Registration;

$appName = env('APP_NAME', 'Laravel');

return [
    'models' => [
        'event' => Event::class,
        'venue' => Venue::class,
        'venue_space' => Space::class,
        'registration' => Registration::class,
        'attendance' => EventCheckin::class,
        'registration_question' => EventRegistrationQuestion::class,
    ],

    'moderation' => [
        'adapter' => App\Features\Events\Services\EventModerationAdapter::class,
    ],

    'changes' => [
        'replacement_shift_minutes' => (int) env('EVENTS_CHANGE_REPLACEMENT_SHIFT_MINUTES', 60),
        'urgent_window_hours' => (int) env('EVENTS_CHANGE_URGENT_WINDOW_HOURS', 24),
    ],

    'time_expressions' => [
        'resolver' => App\Features\Prayer\Services\PrayerTimeExpressionResolver::class,
    ],

    'media_extraction' => [
        'max_file_size_kb' => (int) env('AI_EVENT_MEDIA_EXTRACTION_MAX_FILE_SIZE_KB', 10240),
        'accepted_mime_types' => [
            'application/pdf',
            'image/jpeg',
            'image/png',
            'image/webp',
        ],
    ],

    'owner' => [
        'enabled' => env('EVENTS_OWNER_ENABLED'),
        'include_global' => env('EVENTS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('EVENTS_OWNER_AUTO_ASSIGN'),
    ],

    'change_notices' => [
        'queue' => env('EVENTS_CHANGE_NOTICE_QUEUE', 'default'),
        'max_attempts' => (int) env('EVENTS_CHANGE_NOTICE_MAX_ATTEMPTS', 5),
        'stale_minutes' => (int) env('EVENTS_CHANGE_NOTICE_STALE_MINUTES', 10),
    ],

    'features' => [
        'auto_issue_passes' => env('EVENTS_AUTO_ISSUE_PASSES', true),
        'auto_allocate_seats' => env('EVENTS_AUTO_ALLOCATE_SEATS', true),
        'auto_revoke_passes_on_cancel' => env('EVENTS_AUTO_REVOKE_PASSES_ON_CANCEL', true),
        /**
         * Historical key name from the package. These options apply to all pricing modes
         * (free, paid, mixed) — not a free-only product constraint (ADR-009 / ADR-013).
         */
        'free_only' => [
            'default_registration_mode' => env('EVENTS_DEFAULT_REGISTRATION_MODE', 'required'),
            'auto_issue_passes_for_free' => env('EVENTS_AUTO_ISSUE_PASSES_FOR_FREE', true),
            'auto_derive_pricing_from_ticket_types' => env('EVENTS_AUTO_DERIVE_PRICING', true),
            'open_door_mode' => env('EVENTS_OPEN_DOOR_MODE', 'block'),
        ],
        'commerce' => [
            'public_paid_checkout_enabled' => (bool) env('EVENTS_PUBLIC_PAID_CHECKOUT_ENABLED', false),
            'refunds_enabled_by_default' => (bool) env('EVENTS_REFUNDS_ENABLED_BY_DEFAULT', false),
            'refund_self_service_hours' => (int) env('EVENTS_REFUND_SELF_SERVICE_HOURS', 48),
            'ticket_seating_enabled' => (bool) env('EVENTS_TICKET_SEATING_ENABLED', false),
            'supported_currencies' => array_values(array_filter(array_map(
                static fn (string $currency): string => mb_strtoupper(mb_trim($currency)),
                explode(',', (string) env('EVENTS_SUPPORTED_CURRENCIES', 'MYR')),
            ))),
            'accept_paid_pricing_modes' => (bool) env('EVENTS_ACCEPT_PAID_PRICING_MODES', true),
            'default_pricing_mode' => env('EVENTS_DEFAULT_PRICING_MODE', 'free'),
            'checkout' => [
                'enabled' => (bool) env('EVENTS_CHECKOUT_ENABLED', true),
                'require_verified_account' => true,
                'max_participants' => (int) env('EVENTS_CHECKOUT_MAX_PARTICIPANTS', 10),
                'allow_mixed_event_cart' => false,
                'cart_instance' => env('EVENTS_CHECKOUT_CART_INSTANCE', 'event-checkout'),
            ],
        ],
        'enforce_scope_capacity_on_paid_registrations' => (bool) env('EVENTS_ENFORCE_SCOPE_CAPACITY_PAID', false),
    ],

    'notifications' => [
        'welcome' => [
            'enabled' => (bool) env('EVENTS_WELCOME_NOTIFICATION_ENABLED', true),
            'from_address' => env('EVENTS_WELCOME_FROM_ADDRESS', env('MAIL_FROM_ADDRESS', 'hello@example.com')),
            'from_name' => env('EVENTS_WELCOME_FROM_NAME', env('MAIL_FROM_NAME', $appName)),
            'event_name' => env('EVENTS_WELCOME_EVENT_NAME', $appName),
            'brand_name' => env('EVENTS_WELCOME_BRAND_NAME', $appName),
        ],
    ],

    'search' => [
        'relation_provider' => EventCardRelationshipProvider::class,
        'payload_resolver' => null,
        'engine' => null,
        'indexer' => null,
        'queue_indexing' => env('EVENTS_SEARCH_QUEUE_INDEXING', false),
        'queue_connection' => env('EVENTS_SEARCH_QUEUE_CONNECTION'),
        'queue_name' => env('EVENTS_SEARCH_QUEUE_NAME'),
    ],
];
