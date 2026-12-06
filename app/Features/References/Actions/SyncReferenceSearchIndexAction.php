<?php

declare(strict_types=1);

namespace App\Features\References\Actions;

use App\Features\References\Models\Reference;
use App\Features\References\Support\ReferenceFamily;
use Illuminate\Database\Eloquent\Model;

/**
 * Own reference search-index refreshes.
 *
 * Contributor changes on a work affect every inherited descendant, so the
 * family is reindexed together. Visibility follows the public contract
 * (published_at present and status verified/pending).
 */
final readonly class SyncReferenceSearchIndexAction
{
    public function syncRecord(Model $reference): void
    {
        if (! $reference instanceof Reference) {
            return;
        }

        if ($reference->isPubliclyVisible()) {
            $reference->searchable();

            return;
        }

        $reference->unsearchable();
    }

    public function reindexFamily(string $referenceId): void
    {
        $reference = Reference::query()->withoutOwnerScope()->find($referenceId);

        if (! $reference instanceof Model) {
            return;
        }

        $rootId = ReferenceFamily::rootId($reference) ?? (string) $reference->getKey();
        $ids = ReferenceFamily::expandAllIds([$rootId]);

        if ($ids === []) {
            return;
        }

        foreach (array_chunk($ids, 100) as $batch) {
            $members = Reference::query()->withoutOwnerScope()
                ->whereKey($batch)
                ->with([
                    'authors.titleAssignments.title.category',
                    'parentReference.authors.titleAssignments.title.category',
                    'parentReference.parentReference.authors.titleAssignments.title.category',
                ])
                ->get();

            foreach ($members as $member) {
                $this->syncRecord($member);
            }
        }
    }

    public function reindexAll(int $chunkSize = 100): int
    {
        $processed = 0;

        Reference::query()->withoutOwnerScope()
            ->chunkById(max(1, $chunkSize), function ($references) use (&$processed): void {
                foreach ($references as $reference) {
                    if (! $reference instanceof Model) {
                        continue;
                    }

                    $this->syncRecord($reference);
                    $processed++;
                }
            });

        return $processed;
    }
}
