<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

final readonly class AdminEventSaveResult
{
    public function __construct(
        public string $eventId,
        public string $requestedStatus,
        public bool $created,
    ) {}
}
