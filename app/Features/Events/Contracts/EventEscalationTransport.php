<?php

declare(strict_types=1);

namespace App\Features\Events\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Collection;

interface EventEscalationTransport
{
    /** @return Collection<int, Authenticatable> */
    public function forRole(string $role): Collection;

    /** @param Collection<int, Authenticatable> $recipients */
    public function notify(string $eventId, string $notificationType, Collection $recipients): void;
}
