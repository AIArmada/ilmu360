<?php

declare(strict_types=1);

namespace App\Features\Contributions\Contracts;

interface ContributionRequestGuard
{
    public function ensureNoPending(string $entityType, string $entityId): void;
}
