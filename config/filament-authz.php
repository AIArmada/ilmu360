<?php

declare(strict_types=1);

return [
    'central_app' => true,

    'role_resource' => [
        'slug' => 'authz/roles',
        'scope_options' => null,
        'tabs' => [
            'resources' => true,
            'pages' => true,
            'widgets' => true,
            'custom_permissions' => true,
            'direct_permissions' => true,
            'panels' => true,
        ],
        'grid_columns' => 2,
        'checkbox_columns' => 3,
        'section_column_span' => 1,
    ],

    'user_resource' => [
        'enabled' => true,
        'auto_register' => false,
        'model' => null,
        'slug' => 'authz/users',
        'navigation' => [
            'group' => 'Authz',
            'sort' => 98,
            'icon' => 'heroicon-o-user-group',
        ],
        'form' => [
            'fields' => ['name', 'email', 'phone', 'timezone', 'email_verified_at', 'phone_verified_at', 'password'],
            'roles' => true,
            'role_scope_mode' => 'global_only',
            'permissions' => true,
        ],
        'relation_managers' => [
            App\Platform\Auditing\AuditsRelationManager::class,
        ],
    ],

    'impersonate' => [
        'enabled' => true,
    ],
];
