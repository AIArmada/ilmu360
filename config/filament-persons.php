<?php

declare(strict_types=1);

return [
    'navigation' => [
        'group' => 'Directory',
        'sort' => 30,
    ],
    'resources' => [
        'person_relation_managers' => [],
        'institution' => [
            'label_column' => 'name',
            'search_columns' => null,
        ],
        'enabled' => [
            'person' => false,
            'title' => true,
            'title_issuer' => true,
            'credential_definition' => true,
        ],
        'navigation_sort' => [
            'person' => 1,
            'title' => 10,
            'title_issuer' => 11,
            'credential_definition' => 12,
        ],
    ],
];
