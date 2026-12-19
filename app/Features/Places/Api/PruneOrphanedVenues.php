<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

interface PruneOrphanedVenues
{
    /**
     * @return array{found: int, pruned: int}
     */
    public function __invoke(int $hours, bool $dryRun = false): array;
}
