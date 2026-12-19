<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface EventTicketing
{
    public function registrationIsAvailable(string $eventId): bool;

    public function eventRequiresTicketSelection(string $eventId): bool;
}
