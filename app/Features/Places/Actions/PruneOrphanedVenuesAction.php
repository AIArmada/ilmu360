<?php

declare(strict_types=1);

namespace App\Features\Places\Actions;

use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Places\Actions\Venues\DeleteVenueAction;
use App\Features\Places\Api\PruneOrphanedVenues;
use App\Features\Places\Models\Venue;
use App\Shared\Exceptions\ModelDeletionVetoed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final readonly class PruneOrphanedVenuesAction implements PruneOrphanedVenues
{
    public function __construct(private DeleteVenueAction $deleteVenue) {}

    /**
     * @return array{found: int, pruned: int}
     */
    public function __invoke(int $hours, bool $dryRun = false): array
    {
        if ($hours <= 0) {
            throw new InvalidArgumentException('Pruning age must be a positive number of hours.');
        }

        $threshold = Carbon::now()->subHours($hours);
        $query = $this->candidates($threshold);
        $found = 0;
        $pruned = 0;

        if ($dryRun) {
            return ['found' => $query->count(), 'pruned' => 0];
        }

        $query->select((new Venue)->getQualifiedKeyName())
            ->eachById(function (Venue $candidate) use ($threshold, &$found, &$pruned): void {
                $found++;

                try {
                    $pruned += $candidate->getConnection()->transaction(function () use ($candidate, $threshold): int {
                        $record = Venue::query()->whereKey($candidate->getKey())->lockForUpdate()->first();

                        if (! $record instanceof Venue || ! $this->candidates($threshold)->whereKey($record->getKey())->exists()) {
                            return 0;
                        }

                        $this->deleteVenue->handle($record);

                        return $record->exists ? 0 : 1;
                    });
                } catch (ModelDeletionVetoed $exception) {
                    report($exception);
                }
            }, 100);

        return ['found' => $found, 'pruned' => $pruned];
    }

    /** @return Builder<Venue> */
    private function candidates(Carbon $threshold): Builder
    {
        $model = new Venue;
        $key = $model->getQualifiedKeyName();
        $locations = EventLocation::query()->whereColumn('venue_id', $key);

        return Venue::query()
            ->where('status', 'pending')
            ->where('created_at', '<', $threshold)
            ->whereDoesntHave('events')
            ->whereDoesntHave('spaces')
            ->whereDoesntHave('childVenues')
            ->whereDoesntHave('institutions')
            ->whereDoesntHave('media')
            ->whereDoesntHave('contributionRequests')
            ->whereNotExists($locations->toBase()->selectRaw('1'));
    }
}
