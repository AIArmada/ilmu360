<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use Illuminate\Support\Facades\DB;

final readonly class DeleteInstitutionVenueLinksAction
{
    public function handle(string $institutionId): void
    {
        DB::table('institution_venue')
            ->where('institution_id', $institutionId)
            ->delete();
    }

    public function forVenue(string $venueId): void
    {
        DB::table('institution_venue')
            ->where('venue_id', $venueId)
            ->delete();
    }
}
