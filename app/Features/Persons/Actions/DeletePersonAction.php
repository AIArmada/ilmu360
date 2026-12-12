<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Discovery\Api\DiscoveryProjectionSync;
use App\Features\Persons\Models\Person;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Delete a person through the owning feature.
 *
 * The model keeps its cascade/cleanup hooks, so this action is the single
 * entry point callers (including Filament and pruning) must use for deletes.
 */
final readonly class DeletePersonAction
{
    public function __construct(
        private DiscoveryProjectionSync $projections,
    ) {}

    public function handle(Person $person): void
    {
        foreach (DB::table((string) config('events.database.tables.event_involvements', 'event_involvements'))
            ->where('involveable_type', 'person')
            ->where('involveable_id', (string) $person->getKey())
            ->pluck('event_id')
            ->unique() as $linkedEventId) {
            $this->projections->enqueueEvent((string) $linkedEventId);
        }

        if (! $person->delete()) {
            throw new RuntimeException('Person deletion was vetoed.');
        }
    }
}
