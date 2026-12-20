<?php

declare(strict_types=1);

use AIArmada\Ticketing\Features\TicketTypes\Models\TicketType;

return [
    'models' => [
        'product' => null,
        'variant' => TicketType::class,
    ],
];
