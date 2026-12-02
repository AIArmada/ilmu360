<?php

declare(strict_types=1);

namespace App\Features\Contributions\Api;

use Illuminate\Database\Query\Builder;

interface ContributionRequestReader
{
    /** @return list<string> */
    public function requestIdsForProposer(string $accountId): array;

    /** @return list<string> */
    public function requestIdsForReviewer(string $accountId): array;

    public function findRequestIdForProposer(string $accountId, string $requestId): ?string;

    public function entityReferences(string $entityType, string $qualifiedEntityKey): Builder;

    public function pendingRequestIdForEntity(string $entityType, string $entityId): ?string;

    public function pendingRequestIdForProposerAndEntity(string $proposerId, string $entityType, string $entityId): ?string;
}
