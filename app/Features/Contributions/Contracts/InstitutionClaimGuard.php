<?php

declare(strict_types=1);

namespace App\Features\Contributions\Contracts;

interface InstitutionClaimGuard
{
    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function normalizeAddress(array $state): array;

    /**
     * @param  array<string, mixed>  $state
     */
    public function institutionDuplicateExists(array $state, ?string $excludeInstitutionId = null, bool $preNormalizedAddress = false): bool;

    /**
     * @param  array<string, mixed>  $state
     */
    public function pendingInstitutionClaimExists(array $state, ?string $excludeRequestId = null, bool $preNormalizedAddress = false): bool;
}
