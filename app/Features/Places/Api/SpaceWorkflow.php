<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

interface SpaceWorkflow
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function saveFromAdmin(array $payload, string $actorId, ?string $spaceId = null): string;

    /**
     * @param  list<string>  $spaceIds
     */
    public function delete(array $spaceIds, string $actorId): int;
}
