<?php

declare(strict_types=1);

namespace App\Features\Places\Persistence;

use App\Features\Places\Models\Venue;
use App\Shared\Exceptions\ModelDeletionVetoed;

final readonly class VenueWriter
{
    public function delete(Venue $venue): void
    {
        $venue->getConnection()->transaction(static function () use ($venue): void {
            if (! $venue->delete()) {
                throw new ModelDeletionVetoed('Venue deletion was vetoed.');
            }
        });
    }
}
