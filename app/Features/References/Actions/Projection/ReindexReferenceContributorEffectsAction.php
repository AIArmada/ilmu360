<?php

declare(strict_types=1);

namespace App\Features\References\Actions\Projection;

use AIArmada\References\Models\ReferenceContributor;
use App\Features\References\Actions\SyncReferenceSearchIndexAction;
use Illuminate\Database\Connection;

final readonly class ReindexReferenceContributorEffectsAction
{
    public function __construct(
        private SyncReferenceSearchIndexAction $index,
        private InvalidateReferenceDiscoveryAction $effects,
    ) {}

    public function saved(ReferenceContributor $contributor): void
    {
        if (! $contributor->wasRecentlyCreated && ! $contributor->wasChanged()) {
            return;
        }

        $previous = $contributor->getPrevious()['reference_id'] ?? null;
        $ids = [(string) $contributor->reference_id];

        if (is_string($previous) && $previous !== '') {
            $ids[] = $previous;
        }

        $this->handle($contributor->getConnection(), ...$ids);
    }

    public function deleted(ReferenceContributor $contributor): void
    {
        $this->handle($contributor->getConnection(), (string) $contributor->reference_id);
    }

    public function handle(Connection $connection, string ...$referenceIds): void
    {
        $this->effects->handle();

        $connection->afterCommit(function () use ($referenceIds): void {
            foreach (array_unique($referenceIds) as $referenceId) {
                $this->index->reindexFamily($referenceId);
            }
        });
    }
}
