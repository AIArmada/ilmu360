<?php

declare(strict_types=1);
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;

return [
    'staff_roles' => ['super_admin', 'admin'],
    'protected_subject_types' => [AffiliateLink::class],

    'navigation' => [
        'group' => 'Links',
    ],

    'features' => [
        'links' => true,
    ],

    'resources' => [
        'navigation_sort' => [
            'links' => 10,
        ],
    ],
];
