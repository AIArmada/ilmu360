<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Spaces;

use App\Features\Places\Models\Space;
use Illuminate\Support\Facades\DB;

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
        if ($institutionIds === []) {
            return;
        }

        DB::transaction(function () use ($institutionIds, $spaceId): void {
            Space::query()
                ->whereKey($spaceId)
                ->lockForUpdate()
                ->first();

            foreach (array_chunk(array_values(array_unique($institutionIds)), 100) as $batch) {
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
        DB::table('institution_space')
            ->where('space_id', $spaceId)
            ->delete();
    }

    /**
     * Remove every space link for an institution that is being deleted.
     */
    public function forInstitution(string $institutionId): void
    {
        DB::table('institution_space')
            ->where('institution_id', $institutionId)
            ->delete();
    }
}
