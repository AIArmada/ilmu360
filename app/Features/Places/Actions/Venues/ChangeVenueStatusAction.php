<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use App\Features\Places\Models\Venue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Apply an explicit venue lifecycle transition.
 */
final readonly class ChangeVenueStatusAction
{
    public function handle(string $venueId, string $status): void
    {
        if (! Str::isUuid($venueId)) {
            throw new RuntimeException('Invalid venue identifier.');
        }

        (new Venue)->getConnection()->transaction(function () use ($venueId, $status): void {
            $venue = Venue::query()->whereKey($venueId)->lockForUpdate()->first();

            if (! $venue instanceof Model) {
                throw new RuntimeException("Venue [{$venueId}] was not found.");
            }

            if ((string) $venue->getAttribute('status') === $status) {
                return;
            }

            $venue->setAttribute('status', $status);
            if (! $venue->save()) {
                throw new RuntimeException('Venue status update was vetoed.');
            }
        });
    }
}
