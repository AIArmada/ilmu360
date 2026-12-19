<?php

declare(strict_types=1);

namespace App\Features\Registration\Api\Data;

final readonly class EventCheckInFacts
{
    public function __construct(
        public string $id,
        public string $eventId,
        public string $userId,
    ) {}
}
