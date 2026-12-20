<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

final readonly class EventScheduleTimeFact
{
    public function __construct(
        public string $timeMode,
        public string $displayLabel,
        public string $anchorCode,
        public string $relation,
    ) {}
}
