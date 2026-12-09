<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

interface DiscoveryProjectionSync
{
    public function syncEvent(string $eventId): void;

    public function enqueueEvent(string $eventId): void;
}
