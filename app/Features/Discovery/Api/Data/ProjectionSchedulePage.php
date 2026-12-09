<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api\Data;

final readonly class ProjectionSchedulePage
{
    /**
     * @param  list<ProjectionScheduleRow>  $rows
     */
    public function __construct(
        public array $rows,
        public int $total,
        public ?int $validUntil = null,
    ) {}
}
