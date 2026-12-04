<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Spaces;

use App\Features\Places\Models\Space;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Remove institution↔space bridge rows without touching either side's row.
 */
final readonly class DetachInstitutionSpaceAction
{
    public function handle(string $institutionId, string $spaceId): void
    {
        $this->handleMany($spaceId, [$institutionId]);
    }

    /** @param list<string> $institutionIds */
    public function handleMany(string $spaceId, array $institutionIds): void
    {
        $institutionIds = array_values(array_unique(array_filter($institutionIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));

        if (! Str::isUuid($spaceId) || $institutionIds === []) {
            return;
        }

        DB::transaction(function () use ($institutionIds, $spaceId): void {
            Space::query()
                ->whereKey($spaceId)
                ->lockForUpdate()
                ->first();

            foreach (array_chunk($institutionIds, 100) as $batch) {
                DB::table('institution_space')
                    ->whereIn('institution_id', $batch)
                    ->where('space_id', $spaceId)
                    ->delete();
            }
        });
    }

    /**
     * Remove every institution link for a space that is being deleted.
     */
    public function forSpace(string $spaceId): void
    {
        if (! Str::isUuid($spaceId)) {
            return;
        }

        DB::table('institution_space')
            ->where('space_id', $spaceId)
            ->delete();
    }

    /**
     * Remove every space link for an institution that is being deleted.
     */
    public function forInstitution(string $institutionId): void
    {
        if (! Str::isUuid($institutionId)) {
            return;
        }

        DB::table('institution_space')
            ->where('institution_id', $institutionId)
            ->delete();
    }
}
