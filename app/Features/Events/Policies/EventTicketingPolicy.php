<?php

declare(strict_types=1);

namespace App\Features\Events\Policies;

use App\Features\Events\Api\EventTicketing;
use App\Features\Events\Models\Event;
use Illuminate\Support\Str;

final readonly class EventTicketingPolicy implements EventTicketing
{
    public function registrationIsAvailable(string $eventId): bool
    {
        if (! Str::isUuid($eventId)) {
            return false;
        }

        return Event::query()->find($eventId)?->isRegistrationAvailable() === true;
    }

    public function eventRequiresTicketSelection(string $eventId): bool
    {
        return $this->requiresTicketSelection(Event::query()->findOrFail($eventId));
    }

    public function requiresTicketSelection(Event $event): bool
    {
        if ($event->accessPolicy?->ticket_required === true) {
            return true;
        }

        if ($event->ticketTypes()
            ->where('status', 'active')
            ->where('visibility', 'public')
            ->exists()) {
            return true;
        }

        if ($event->occurrences()->whereHas('ticketTypes', function ($query): void {
            $query
                ->where('status', 'active')
                ->where('visibility', 'public');
        })->exists()) {
            return true;
        }

        return $event->sessions()->whereHas('ticketTypes', function ($query): void {
            $query
                ->where('status', 'active')
                ->where('visibility', 'public');
        })->exists();
    }
}
