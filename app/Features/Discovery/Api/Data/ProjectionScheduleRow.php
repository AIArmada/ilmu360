<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api\Data;

final readonly class ProjectionScheduleRow
{
    public function __construct(
        public string $eventId,
        public string $occurrenceId,
        public ?float $distanceKm = null,
    ) {}
}
