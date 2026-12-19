<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use App\Features\Places\Models\Venue;
use App\Features\Places\Persistence\VenueWriter;
use App\Platform\Models\MorphModelResolver;

final readonly class DeleteVenueAction
{
    public function __construct(
        private VenueWriter $venueWriter,
    ) {}

    public function handle(Venue $venue): void
    {
        MorphModelResolver::assert($venue, 'venue');

        $this->venueWriter->delete($venue);
    }
}
