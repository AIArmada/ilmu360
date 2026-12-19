<?php

declare(strict_types=1);

namespace App\Features\Institutions\Api;

interface InstitutionAuthoringCandidates
{
    /**
     * @return array<string, string>
     */
    public function options(?string $accountId, ?string $countryId = null): array;

    /**
     * @param  list<string>  $institutionIds
     * @return array<string, string>
     */
    public function labels(?string $accountId, array $institutionIds): array;

    public function canUse(?string $accountId, string $institutionId, ?string $countryId = null): bool;

    /**
     * @return array<string, string>
     */
    public function memberOptions(string $accountId): array;

    public function canMemberUse(string $accountId, string $institutionId): bool;

    public function belongsToCountry(string $institutionId, string $countryId): bool;
}
