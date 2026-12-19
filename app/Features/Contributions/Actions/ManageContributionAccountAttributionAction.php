<?php

declare(strict_types=1);

namespace App\Features\Contributions\Actions;

use App\Features\Contributions\Support\ContributionModel;
use Illuminate\Support\Str;

/**
 * Owns contribution proposer and reviewer attribution during account lifecycle.
 */
final readonly class ManageContributionAccountAttributionAction
{
    public function detach(string $accountId): void
    {
        ContributionModel::query('contribution_request')
            ->where('proposer_id', $accountId)
            ->update(['proposer_id' => null]);
        ContributionModel::query('contribution_request')
            ->where('reviewer_id', $accountId)
            ->update(['reviewer_id' => null]);
    }

    /** @param array<string, mixed> $snapshot */
    public function restore(string $accountId, array $snapshot): void
    {
        $this->restoreLinks($accountId, 'proposer_id', $this->stringIds($snapshot['proposer_ids'] ?? []));
        $this->restoreLinks($accountId, 'reviewer_id', $this->stringIds($snapshot['reviewer_ids'] ?? []));
    }

    /**
     * @param  list<string>  $ids
     */
    private function restoreLinks(string $accountId, string $column, array $ids): void
    {
        foreach (array_chunk(array_unique($ids), 500) as $batch) {
            ContributionModel::query('contribution_request')
                ->whereKey($batch)
                ->whereNull($column)
                ->update([$column => $accountId]);
        }
    }

    /**
     * @return list<string>
     */
    private function stringIds(mixed $ids): array
    {
        if (! is_array($ids)) {
            return [];
        }

        return array_values(array_filter($ids, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id)));
    }
}
