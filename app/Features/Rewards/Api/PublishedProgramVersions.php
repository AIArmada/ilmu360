<?php

declare(strict_types=1);

namespace App\Features\Rewards\Api;

/**
 * Published reward program version data needed by external composition.
 *
 * Callers receive the version identifier and eligibility value without a
 * mutable package model.
 */
interface PublishedProgramVersions
{
    public function publishedVersion(string $programId): ?PublishedProgramVersionSnapshot;

    /** @param list<string> $programIds
     * @return array<string, PublishedProgramVersionSnapshot>
     */
    public function publishedVersions(array $programIds): array;
}
