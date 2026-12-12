<?php

declare(strict_types=1);

namespace App\Features\Discovery\Services;

use App\Features\Discovery\Actions\SyncDiscoveryProjectionsAction;
use App\Features\Discovery\Api\DiscoveryProjectionSync;

final readonly class DiscoveryProjectionSyncService implements DiscoveryProjectionSync
{
    public function __construct(
        private SyncDiscoveryProjectionsAction $sync,
    ) {}

    public function syncEvent(string $eventId): void
    {
        $this->sync->handle($eventId);
    }

    public function enqueueEvent(string $eventId): void
    {
        $this->sync->enqueue($eventId);
    }
}
