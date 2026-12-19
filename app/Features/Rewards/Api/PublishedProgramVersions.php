<?php

declare(strict_types=1);

namespace App\Features\Rewards\Api;

interface PublishedProgramVersions
{
    public function publishedVersion(string $programId): ?PublishedProgramVersionSnapshot;

    /** @param list<string> $programIds
     * @return array<string, PublishedProgramVersionSnapshot>
     */
    public function publishedVersions(array $programIds): array;
}
