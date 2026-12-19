<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface ShareCardWarmScheduler
{
    public function prewarmForEvent(mixed $eventId): void;
}
