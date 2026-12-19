<?php

declare(strict_types=1);

namespace App\Features\Events\Contracts;

interface EventShareCardPrewarm
{
    public function prewarmEvent(string $eventId): void;
}
