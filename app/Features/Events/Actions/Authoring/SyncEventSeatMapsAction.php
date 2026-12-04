<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Authoring;

use AIArmada\Events\Features\Catalog\Models\Event as PackageEvent;
use AIArmada\Seating\Features\Maps\Models\SeatMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Synchronizes the seat maps selected for an event.
 */
final readonly class SyncEventSeatMapsAction
{
    /**
     * @param  list<string>  $seatMapIds
     */
    public function handle(PackageEvent $event, array $seatMapIds): void
    {
        foreach ($seatMapIds as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw ValidationException::withMessages(['seat_map_ids' => 'Select valid seat maps.']);
            }
        }

        $seatMapIds = array_values(array_unique($seatMapIds));

        DB::transaction(function () use ($event, $seatMapIds): void {
            $event = $event->newQuery()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();

            $lockedIds = SeatMap::query()->whereIn('id', $seatMapIds)->orderBy('id')->lockForUpdate()->pluck('id')->all();

            if (count($lockedIds) !== count($seatMapIds)) {
                throw ValidationException::withMessages(['seat_map_ids' => 'One or more selected seat maps are unavailable.']);
            }

            $event->seatMaps()->whereNotIn('id', $seatMapIds)->delete();

            SeatMap::query()->whereIn('id', $seatMapIds)->update([
                'seatable_type' => $event->getMorphClass(),
                'seatable_id' => $event->getKey(),
            ]);
        });
    }
}
