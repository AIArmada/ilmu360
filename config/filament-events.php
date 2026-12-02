<?php

declare(strict_types=1);

use AIArmada\FilamentEvents\Extensions\DefaultEventMediaExtension;
use AIArmada\FilamentSeating\RelationManagers\SeatMapsRelationManager;
use AIArmada\FilamentTicketing\RelationManagers\TicketTypesRelationManager;
use App\Features\Events\EntryPoints\Filament\Resources\EventOccurrences\EventOccurrenceFeaturedFormExtension;
use App\Features\Events\EntryPoints\Filament\Resources\Events\EventAdminContextFormExtension;

return [
    'navigation' => [
        'group' => 'Events',
    ],
    'resources' => [
        'enabled' => [
            'event' => false,
            'occurrence' => true,
            'session' => true,
            'venue' => false,
            'venue_space' => false,
            'registration' => true,
            'registration_participant' => true,
            'attendance' => true,
            'change_log' => true,
            'event_template' => true,
            'event_taxonomy' => true,
            'event_term' => true,
        ],
        'navigation_sort' => [
            'event' => 1,
            'occurrence' => 2,
            'session' => 3,
            'venue' => 4,
            'venue_space' => 5,
            'registration' => 10,
            'registration_participant' => 11,
            'attendance' => 12,
            'event_taxonomy' => 20,
            'event_term' => 21,
            'change_log' => 99,
            'event_template' => 98,
        ],
        'navigation_group' => [
            'venue' => 'Directory',
            'venue_space' => 'Directory',
        ],
        'event_form_extensions' => [
            EventAdminContextFormExtension::class,
            DefaultEventMediaExtension::class,
        ],
        'occurrence_form_extensions' => [
            EventOccurrenceFeaturedFormExtension::class,
        ],
        'term_form_extensions' => [],
        'event_relation_managers' => [
            TicketTypesRelationManager::class,
            SeatMapsRelationManager::class,
        ],
        'occurrence_relation_managers' => [
            TicketTypesRelationManager::class,
            SeatMapsRelationManager::class,
        ],
        'session_relation_managers' => [
            TicketTypesRelationManager::class,
            SeatMapsRelationManager::class,
        ],
        'venue_space_relation_managers' => [],
        'venue_relation_managers' => [
            App\Features\Places\EntryPoints\Filament\Resources\Venues\RelationManagers\SpacesRelationManager::class,
        ],
    ],
];
