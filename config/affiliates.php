<?php

declare(strict_types=1);

return [
                            'public_pages' => [
        'enabled' => env('AFFILIATES_PUBLIC_PAGES_ENABLED', true),
        'view_data_key' => env('AFFILIATES_PUBLIC_PAGES_VIEW_DATA_KEY', 'affiliateReferral'),
        'auto_register_middleware' => env('AFFILIATES_PUBLIC_PAGES_AUTO_MIDDLEWARE', true),
        'route' => [
            'enabled' => env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_ENABLED', true),
            'path' => env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_PATH', 'r/{affiliateCode}'),
            'name' => env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_NAME', 'affiliate.referral.entry'),
            'middleware' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('AFFILIATES_PUBLIC_REFERRAL_ROUTE_MIDDLEWARE', 'web'))))),
            'destination_parameter' => env('AFFILIATES_PUBLIC_REFERRAL_DESTINATION_PARAMETER', 'to'),
            'destinations' => [
                'home' => env('AFFILIATES_PUBLIC_REFERRAL_HOME_PATH', '/'),
                'checkout' => env('AFFILIATES_PUBLIC_REFERRAL_CHECKOUT_PATH', '/checkout'),
            ],
        ],
    ],

    'payouts' => [
        'currency' => 'MYR',
        'reference_prefix' => env('AFFILIATES_PAYOUT_REF_PREFIX', 'PO-'),
        'minimum_amount' => 5000,
        'minimum_amounts_by_currency' => [],
        'maturity_days' => 30,
        'reward_award_settlement' => [
            'enabled' => false,
        ],
        'multi_level' => [
            'enabled' => false,
            'levels' => array_filter(array_map(floatval(...), explode(',', (string) env('AFFILIATES_MULTI_LEVEL_LEVELS', '0.1,0.05')))),
        ],
        'paypal' => [
            'client_id' => env('AFFILIATES_PAYPAL_CLIENT_ID', ''),
            'client_secret' => env('AFFILIATES_PAYPAL_CLIENT_SECRET', ''),
            'sandbox' => env('AFFILIATES_PAYPAL_SANDBOX', true),
        ],
        'stripe' => [
            'secret_key' => env('AFFILIATES_STRIPE_SECRET_KEY', ''),
        ],
    ],

        'merchant' => [
        'network_url' => env('AFFILIATE_NETWORK_URL'),
        'prefix' => env('AFFILIATE_NETWORK_PREFIX', 'api/affiliate-network'),
        'site' => env('AFFILIATE_NETWORK_SITE'),
        'token' => env('AFFILIATE_NETWORK_TOKEN'),
        'referral_param' => env('AFFILIATE_NETWORK_REFERRAL_PARAM', 'anl'),
        'session_key' => env('AFFILIATE_NETWORK_SESSION_KEY', 'affiliate_network.link_code'),
        'connect_timeout_seconds' => env('AFFILIATE_NETWORK_CONNECT_TIMEOUT', 3),
        'timeout_seconds' => env('AFFILIATE_NETWORK_TIMEOUT', 8),
        'auto_register_middleware' => env('AFFILIATE_NETWORK_AUTO_REGISTER_MIDDLEWARE', false),
        'middleware_group' => env('AFFILIATE_NETWORK_MIDDLEWARE_GROUP', 'web'),
    ],

    'bonuses' => [
        'top_performer' => [
            'enabled' => false,
            'positions' => [
                1 => env('AFFILIATES_BONUS_TOP_PERFORMER_1_MINOR', 50000),
                2 => env('AFFILIATES_BONUS_TOP_PERFORMER_2_MINOR', 25000),
                3 => env('AFFILIATES_BONUS_TOP_PERFORMER_3_MINOR', 10000),
            ],
            'min_revenue' => env('AFFILIATES_BONUS_TOP_PERFORMER_MIN_REVENUE_MINOR', 100000),
            'min_revenue_currency' => env('AFFILIATES_BONUS_TOP_PERFORMER_MIN_REVENUE_CURRENCY', env('AFFILIATES_DEFAULT_CURRENCY', 'MYR')),
        ],
        'recruitment' => [
            'enabled' => false,
            'bonus_per_recruit' => env('AFFILIATES_BONUS_RECRUITMENT_PER_RECRUIT_MINOR', 2500),
            'min_recruits' => env('AFFILIATES_BONUS_RECRUITMENT_MIN_RECRUITS', 3),
            'max_bonus' => env('AFFILIATES_BONUS_RECRUITMENT_MAX_MINOR', 25000),
        ],
        'consistency' => [
            'enabled' => false,
            'bonus_amount' => env('AFFILIATES_BONUS_CONSISTENCY_AMOUNT_MINOR', 5000),
            'min_weeks' => env('AFFILIATES_BONUS_CONSISTENCY_MIN_WEEKS', 4),
            'min_conversions_per_week' => env('AFFILIATES_BONUS_CONSISTENCY_MIN_CONVERSIONS_PER_WEEK', 1),
        ],
        'growth' => [
            'enabled' => false,
            'bonus_amount' => env('AFFILIATES_BONUS_GROWTH_AMOUNT_MINOR', 10000),
            'min_growth_percent' => env('AFFILIATES_BONUS_GROWTH_MIN_PERCENT', 25),
            'min_previous_revenue' => env('AFFILIATES_BONUS_GROWTH_MIN_PREVIOUS_REVENUE_MINOR', 50000),
            'min_previous_revenue_currency' => env('AFFILIATES_BONUS_GROWTH_MIN_PREVIOUS_REVENUE_CURRENCY', env('AFFILIATES_DEFAULT_CURRENCY', 'MYR')),
        ],
    ],

    'upline' => [
        'enabled' => false,
        'max_depth' => env('AFFILIATES_UPLINE_MAX_DEPTH', 10),
    ],

        ];
