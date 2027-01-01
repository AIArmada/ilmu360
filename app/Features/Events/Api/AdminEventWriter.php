<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use App\Features\Events\Api\Data\EventChangeConfirmation;

interface AdminEventWriter
{
    /** @param array<string, mixed> $data */
    public function save(
        array $data,
        string $actorId,
        ?string $eventId = null,
        ?EventChangeConfirmation $changeConfirmation = null,
    ): string;
}
