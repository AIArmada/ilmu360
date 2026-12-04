<?php

declare(strict_types=1);

namespace App\Features\SavedSearches\Api;

use Carbon\CarbonImmutable;

interface SavedSearchReader
{
    /** @return list<SavedSearchSnapshot> */
    public function forOwner(string $ownerType, string $ownerId, ?int $limit = null): array;

    /** @return iterable<SavedSearchSnapshot> Candidates ordered by owner ID, then search ID. */
    public function notificationCandidates(): iterable;

    public function find(string $id): ?SavedSearchSnapshot;

    public function findForOwner(string $ownerType, string $ownerId, string $searchId): ?SavedSearchSnapshot;

    public function exists(string $id): bool;

    public function hasEarlierForOwner(string $ownerType, string $ownerId, string $excludingId, CarbonImmutable $before): bool;

    /** @return list<array<string, mixed>> */
    public function restorationSnapshotForOwner(string $ownerType, string $ownerId): array;
}
