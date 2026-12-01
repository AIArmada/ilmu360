<?php

declare(strict_types=1);

return [
    'database' => [
        'json_column_type' => env('REFERRALS_JSON_COLUMN_TYPE', 'jsonb'),
        'tables' => [
            'programs' => 'referral_programs',
            'invites' => 'referral_invites',
            'rewards' => 'referral_rewards',
        ],
    ],

    'defaults' => [
        'currency' => 'MYR',
        'invite_expiry_days' => 30,
        'token_length' => 32,
    ],

    'qualifier_outcomes' => [
        'first_accepted_registration_or_staff_verified_checkin',
    ],

    'owner' => [
        'enabled' => env('REFERRALS_OWNER_ENABLED'),
        'include_global' => env('REFERRALS_OWNER_INCLUDE_GLOBAL'),
        'auto_assign_on_create' => env('REFERRALS_OWNER_AUTO_ASSIGN_ON_CREATE'),
    ],

    'fulfillment' => [
        'default_driver' => 'manual',
        'drivers' => [
            'manual' => [
                'enabled' => true,
                'reference_metadata_key' => 'external_reference',
            ],
            'voucher' => [
                'enabled' => true,
            ],
            'affiliate_cash' => [
                'enabled' => false,
            ],
            'reward_points' => [
                'enabled' => true,
            ],
        ],
    ],
];
