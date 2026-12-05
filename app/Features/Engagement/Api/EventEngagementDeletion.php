<?php

declare(strict_types=1);

namespace App\Features\Engagement\Api;

use Illuminate\Database\Eloquent\Model;

/**
 * Event-scoped cleanup boundary for Engagement records.
 */
interface EventEngagementDeletion
{
    public function deleteForEvent(Model $event): void;
}
