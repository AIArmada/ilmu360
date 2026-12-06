<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use AIArmada\Events\Data\FacilityAvailability;
use AIArmada\Events\Features\Venues\Actions\SyncVenueFacilitiesAction as PackageSyncVenueFacilitiesAction;
use AIArmada\Events\Features\Venues\Models\Venue;
use App\Platform\Models\MorphModelResolver;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

final readonly class SyncVenueFacilitiesAction
{
    public function __construct(private PackageSyncVenueFacilitiesAction $sync) {}

    /** @param array<int, array{code: string, availability?: FacilityAvailability|string, visibility?: string}> $facilities */
    public function handle(Model $venue, array $facilities): int
    {
        MorphModelResolver::assert($venue, 'venue');

        if (! $venue instanceof Venue) {
            throw new InvalidArgumentException('A package venue model is required.');
        }

        return $this->sync->handle($venue, $facilities);
    }
}
