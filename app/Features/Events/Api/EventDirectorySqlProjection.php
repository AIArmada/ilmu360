<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

final readonly class EventDirectorySqlProjection
{
    public function __construct(
        public EventDirectorySqlColumn $upcomingCount,
        public EventDirectorySqlColumn $nextEventId,
    ) {}
}
