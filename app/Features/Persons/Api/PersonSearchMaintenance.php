<?php

declare(strict_types=1);

namespace App\Features\Persons\Api;

interface PersonSearchMaintenance
{
    public function reindexAll(int $chunkSize = 100): int;
}
