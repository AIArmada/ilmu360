<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Institutions\Models\Institution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Remove one institution↔venue link without touching either side's row.
 */
final readonly class RemoveInstitutionVenueLinkAction
{
    public function handle(string $institutionId, string $venueId): void
    {
        if (! Str::isUuid($institutionId) || ! Str::isUuid($venueId)) {
            return;
        }

        DB::transaction(function () use ($institutionId, $venueId): void {
            Institution::query()
                ->whereKey($institutionId)
                ->lockForUpdate()
                ->first();

            DB::table('institution_venue')
                ->where('institution_id', $institutionId)
                ->where('venue_id', $venueId)
                ->delete();
        });
    }
}
