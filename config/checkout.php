<?php

declare(strict_types=1);
use AIArmada\Checkout\Transformers\NullSessionDataTransformer;
use AIArmada\Customers\Models\Customer;
use AIArmada\Orders\Models\Order;

/*
 * Application policy for the package-owned checkout pipeline.
 *
 * The package remains responsible for cart, pricing, promotion, voucher,
 * inventory, tax and payment orchestration. This file only fixes the
 * application defaults so a future gateway can be selected through config
 * without changing event code.
 */

return [
    'database' => [
        'table_prefix' => env('CHECKOUT_TABLE_PREFIX', env('COMMERCE_TABLE_PREFIX', '')),
        'json_column_type' => env('CHECKOUT_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'checkout_sessions' => 'checkout_sessions',
        ],
    ],

    'defaults' => [
        'currency' => env('CHECKOUT_CURRENCY', 'MYR'),
        'session_ttl' => (int) env('CHECKOUT_SESSION_TTL', 900),
        'session_query_param' => 'session',
        'shipping_rate' => (int) env('CHECKOUT_DEFAULT_SHIPPING_RATE', 0),
    ],

    'models' => [
        'customer' => Customer::class,
        'order' => Order::class,
    ],

    'transformers' => [
        'billing' => NullSessionDataTransformer::class,
        'shipping' => NullSessionDataTransformer::class,
    ],

    'steps' => [
        'enabled' => [
            'validate_cart' => true,
            'resolve_customer' => true,
            'calculate_pricing' => true,
            'apply_discounts' => true,
            'calculate_shipping' => true,
            'calculate_tax' => true,
            'reserve_inventory' => true,
            'reserve_scoped_capacity' => true,
            'commit_scoped_capacity' => true,
            'process_payment' => true,
            'persist_customer' => true,
            'create_order' => true,
            'create_event_registrations' => true,
            'record_checkout_share_provenance' => true,
            'issue_event_passes' => true,
            'dispatch_documents' => true,
        ],
        'order' => [
            'validate_cart',
            'resolve_customer',
            'calculate_pricing',
            'apply_discounts',
            'calculate_shipping',
            'calculate_tax',
            'reserve_inventory',
            'reserve_scoped_capacity',
            'process_payment',
            'persist_customer',
            'create_order',
            'create_event_registrations',
            'record_checkout_share_provenance',
            'issue_event_passes',
            'dispatch_documents',
            'commit_scoped_capacity',
        ],
    ],

    'checkout_actor' => [
        'allowed_types' => [],
    ],

    'integrations' => [
        'scoped_capacity' => ['reservation_ttl' => 900],
        'inventory' => [
            'enabled' => true,
            'validate_stock' => true,
            'reserve_before_payment' => true,
            'release_on_failure' => true,
            'reservation_ttl' => (int) env('CHECKOUT_INVENTORY_RESERVATION_TTL', 900),
        ],
        // Events do not ship anything in v1. The package step stays installed
        // so another product can enable shipping independently later.
        'shipping' => [
            'enabled' => false,
            'require_selection' => false,
            'jnt' => [
                'enabled' => false,
                'auto_detect' => false,
            ],
        ],
        // Tax is deliberately dormant in v1, but the package step and its
        // configuration seam remain available for a future activation.
        'tax' => [
            'enabled' => false,
        ],
        'promotions' => [
            'enabled' => true,
            'auto_apply' => true,
        ],
        'vouchers' => [
            'enabled' => true,
            'allow_multiple' => false,
        ],
        'chip' => [
            'enabled' => true,
        ],
    ],

    'payment' => [
        // This is a platform setting, never a buyer choice. It can be changed
        // to another registered processor without changing event checkout.
        'default_gateway' => env('CHECKOUT_DEFAULT_GATEWAY', 'cashier-chip'),
        'gateway_priority' => ['cashier-chip', 'chip', 'cashier'],
        'prefer_actor' => true,
        'retry_limit' => 3,
        'callback_token_ttl' => 60 * 60 * 24,
        'callback_rate_limit' => [
            'max_attempts' => 10,
            'decay_seconds' => 60,
        ],
        // Optional provider packages register their processors through the
        // checkout.payment_processors container tag.
        'gateways' => [
            'cashier' => ['enabled' => true],
            'cashier-chip' => ['enabled' => true],
            'chip' => ['enabled' => true],
        ],
    ],

    'create_order' => [
        'confirm_payment' => true,
    ],

    'owner' => [
        'enabled' => env('CHECKOUT_OWNER_ENABLED'),
        'include_global' => env('CHECKOUT_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('CHECKOUT_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'routes' => [
        'enabled' => env('CHECKOUT_ROUTES_ENABLED', true),
        'prefix' => env('CHECKOUT_ROUTE_PREFIX', 'checkout'),
        'middleware' => ['web'],
        'callbacks' => [
            'success' => [
                'chip' => 'payment/chip/success',
                'cashier-chip' => 'payment/cashier-chip/success',
                'cashier' => 'payment/cashier/success',
            ],
            'failure' => [
                'chip' => 'payment/chip/failure',
                'cashier-chip' => 'payment/cashier-chip/failure',
                'cashier' => 'payment/cashier/failure',
            ],
            'cancel' => [
                'chip' => 'payment/chip/cancel',
                'cashier-chip' => 'payment/cashier-chip/cancel',
                'cashier' => 'payment/cashier/cancel',
            ],
        ],
        'webhook_prefix' => env('CHECKOUT_WEBHOOK_PREFIX', 'webhooks'),
        'webhook_middleware' => ['api'],
        'webhooks' => [
            'chip' => [
                'path' => 'chip',
                'config' => 'checkout.webhook.chip',
                'gateways' => ['chip', 'cashier-chip'],
            ],
            'stripe' => [
                'path' => 'stripe',
                'config' => 'checkout.webhook.stripe',
                'gateways' => ['cashier'],
            ],
        ],
    ],

    'redirects' => [
        'success' => '/checkout/result/{session_id}',
        'failure' => '/checkout/result/{session_id}?status=failure',
        'cancel' => '/checkout/result/{session_id}?status=cancelled',
    ],

    'response_mode' => 'redirect',

    'views' => [
        'enabled' => true,
        'layout' => 'layouts.app',
        'routes' => [
            'success' => 'checkout::success',
            'failure' => 'checkout::failure',
            'cancel' => 'checkout::cancel',
        ],
    ],

    'webhooks' => [
        'verify_signature' => env('CHECKOUT_WEBHOOK_VERIFY_SIGNATURE', true),
        'log_channel' => env('CHECKOUT_WEBHOOK_LOG_CHANNEL'),
        'stripe' => [
            'secret' => env('CHECKOUT_STRIPE_WEBHOOK_SECRET'),
        ],
    ],

    'documents' => [
        'queue' => 'default',
        'generate_invoice' => false,
        'generate_receipt' => false,
    ],
];
