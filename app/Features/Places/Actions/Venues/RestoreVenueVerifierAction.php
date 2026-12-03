<?php

declare(strict_types=1);

namespace App\Features\Places\Actions\Venues;

use App\Features\Places\Models\Venue;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsAction;

final readonly class RestoreVenueVerifierAction
{
    use AsAction;

    /** @param list<string> $venueIds */
    public function handle(string $accountId, array $venueIds): void
    {
        if (! Str::isUuid($accountId)) {
            return;
        }

        $venueIds = array_values(array_unique(array_filter($venueIds, static fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        sort($venueIds);

        foreach (array_chunk($venueIds, 500) as $batch) {
            Venue::query()
                ->whereKey($batch)
                ->whereNull('verified_by')
                ->update(['verified_by' => $accountId]);
        }
    }
}
