<?php

declare(strict_types=1);

namespace App\Features\Engagement\Api;

interface EventEngagementDeletion
{
    public function deleteForEvent(string $eventId, string $eventMorphType): void;
}
