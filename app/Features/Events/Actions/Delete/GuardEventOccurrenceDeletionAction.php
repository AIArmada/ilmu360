<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Delete;

use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use App\Features\Events\Api\EventDeletionScope;
use App\Features\Registration\Api\EventRegistrationDeletion;

final readonly class GuardEventOccurrenceDeletionAction
{
    public function __construct(
        private EventDeletionScope $deletionScope,
        private EventRegistrationDeletion $registrationDeletion,
    ) {}

    public function handle(EventOccurrence $occurrence): void
    {
        $eventId = (string) $occurrence->event_id;

        if ($this->deletionScope->isDeleting($eventId)) {
            return;
        }

        $this->registrationDeletion->assertEventRegistrationsCanBeDeleted($eventId);
    }
}
