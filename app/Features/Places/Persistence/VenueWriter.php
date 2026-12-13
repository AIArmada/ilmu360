<?php

declare(strict_types=1);

namespace App\Features\Places\Persistence;

use App\Features\Places\Models\Venue;
use App\Shared\Exceptions\ModelDeletionVetoed;

/**
 * Owns the transactional venue row delete.
 *
 * The Venue model keeps its package and app hooks (facility cleanup, audits,
 * deleted-model copies, media); this writer keeps the row delete atomic with
 * the institution bridge cleanup that runs on the model's deleted hook.
 */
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
