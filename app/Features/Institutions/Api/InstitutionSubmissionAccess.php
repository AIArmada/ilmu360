<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

interface InstitutionSubmissionAccess
{
    public function eligibility(string $institutionId): InstitutionSubmissionEligibility;

    public function lock(string $institutionId, string $actorId): void;

    public function unlock(string $institutionId, string $actorId): void;

    public function reopenIfIneligible(string $institutionId): bool;

    /**
     * @return int Number of institutions reopened.
     */
    public function syncForAccount(string $accountId): int;

    /**
     * @return int Number of institutions reopened.
     */
    public function sweep(): int;
}
