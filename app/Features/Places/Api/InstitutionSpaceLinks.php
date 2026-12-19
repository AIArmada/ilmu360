<?php

declare(strict_types=1);

namespace App\Features\Places\Api;

interface InstitutionSpaceLinks
{
    public function attach(string $institutionId, string $spaceId, ?int $capacity = null): void;

    /** @param array<string, int|null> $links */
    public function attachMany(string $spaceId, array $links): void;

    public function detach(string $institutionId, string $spaceId): void;

    /** @param list<string> $institutionIds */
    public function detachMany(string $spaceId, array $institutionIds): void;

    public function deleteForSpace(string $spaceId): void;

    public function deleteForInstitution(string $institutionId): void;
}
