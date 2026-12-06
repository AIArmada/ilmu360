<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Catalog\Actions\SyncEventInvolvementsAction;

final readonly class SyncEventOrganizerAction
{
    public function __construct(private SyncEventInvolvementsAction $writer) {}

    public function handle(string $eventId, ?string $organizerType, ?string $organizerId): void
    {
        $this->writer->syncPrimaryOrganizer($eventId, $organizerType, $organizerId);
    }
}
