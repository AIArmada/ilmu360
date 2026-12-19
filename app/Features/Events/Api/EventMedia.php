<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface EventMedia
{
    /**
     * @param  list<string>  $stagedMediaIds
     */
    public function applyStagedMedia(string $eventId, string $requestMorphType, string $requestId, array $stagedMediaIds): void;
}
