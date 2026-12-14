<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Institutions\Api\InstitutionVenueLinks;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Api\InstitutionSpaceLinks;
use App\Shared\Exceptions\ModelDeletionVetoed;
use Illuminate\Support\Facades\DB;

/**
 * Delete an institution and its Directory bridges atomically.
 *
 * The model's ordinary Eloquent delete still fires its lifecycle events; the
 * model connection transaction keeps row deletion and both bridge cleanups
 * atomic.
 */
final readonly class DeleteInstitutionAction
{
    public function __construct(
        private InstitutionVenueLinks $institutionVenueLinks,
        private InstitutionSpaceLinks $institutionSpaceLinks,
        private DiscoveryProjectionSync $projections,
    ) {}

    public function handle(Institution $institution): void
    {
        $institution->getConnection()->transaction(function () use ($institution): void {
            foreach (DB::table((string) config('events.database.tables.events', 'events'))->where('institution_id', (string) $institution->getKey())->pluck('id') as $linkedEventId) {
                $this->projections->enqueueEvent((string) $linkedEventId);
            }

            if (! $institution->delete()) {
                throw new ModelDeletionVetoed('Institution deletion was vetoed.');
            }

            $institutionId = (string) $institution->getKey();

            $this->institutionVenueLinks->deleteForInstitution($institutionId);
            $this->institutionSpaceLinks->deleteForInstitution($institutionId);
        });
    }
}
