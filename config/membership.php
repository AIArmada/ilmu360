<?php

declare(strict_types=1);

return [
    'models' => [
        'application' => App\Features\Membership\Models\MembershipApplication::class,
        'invitation' => App\Features\Membership\Models\MemberInvitation::class,
    ],
    'role_mapping' => [
        'owner' => env('MEMBERSHIP_ROLE_OWNER_NAME', 'owner'),
        'admin' => env('MEMBERSHIP_ROLE_ADMIN_NAME', 'admin'),
        'editor' => env('MEMBERSHIP_ROLE_EDITOR_NAME', 'editor'),
        'viewer' => env('MEMBERSHIP_ROLE_VIEWER_NAME', 'viewer'),
    ],
];
