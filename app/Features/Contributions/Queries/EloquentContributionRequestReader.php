<?php

declare(strict_types=1);

namespace App\Features\Contributions\Queries;

use App\Features\Contributions\Api\ContributionRequestReader;
use App\Features\Contributions\Support\ContributionModel;
use Illuminate\Support\Str;

final readonly class EloquentContributionRequestReader implements ContributionRequestReader
{
    public function requestIdsForProposer(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(ContributionModel::modelClass()::query()
            ->where('proposer_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function requestIdsForReviewer(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(ContributionModel::modelClass()::query()
            ->where('reviewer_id', $accountId)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    public function pendingRequestIdForProposerAndEntity(string $proposerId, string $entityType, string $entityId): ?string
    {
        if (! Str::isUuid($proposerId) || ! Str::isUuid($entityId)) {
            return null;
        }

        $id = ContributionModel::modelClass()::query()
            ->where('proposer_id', $proposerId)
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('status', \App\Features\Contributions\Enums\ContributionRequestStatus::Pending)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('id');

        return $id !== null ? (string) $id : null;
    }

    public function pendingRequestIdForEntity(string $entityType, string $entityId): ?string
    {
        if (! Str::isUuid($entityId)) {
            return null;
        }

        $id = ContributionModel::modelClass()::query()
            ->where('entity_type', $entityType)
            ->where('entity_id', $entityId)
            ->where('status', \App\Features\Contributions\Enums\ContributionRequestStatus::Pending)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->value('id');

        return $id !== null ? (string) $id : null;
    }

    public function findRequestIdForProposer(string $accountId, string $requestId): ?string
    {
        if (! Str::isUuid($accountId) || ! Str::isUuid($requestId)) {
            return null;
        }

        $id = ContributionModel::modelClass()::query()
            ->where('proposer_id', $accountId)
            ->whereKey($requestId)
            ->value('id');

        return $id !== null ? (string) $id : null;
    }
}
