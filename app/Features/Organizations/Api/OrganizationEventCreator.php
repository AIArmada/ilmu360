<?php

declare(strict_types=1);

namespace App\Features\Organizations\Api;

interface OrganizationEventCreator
{
    /** @param array<string, mixed> $form */
    public function create(string $actorId, string $organizationId, array $form): string;
}
