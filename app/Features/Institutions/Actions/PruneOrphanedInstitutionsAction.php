<?php

declare(strict_types=1);

namespace App\Features\Institutions\Actions;

use AIArmada\Events\Features\Catalog\Models\EventInvolvement;
use App\Features\Institutions\Models\Institution;
use App\Shared\Exceptions\ModelDeletionVetoed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

final readonly class PruneOrphanedInstitutionsAction
{
    public function __construct(private DeleteInstitutionAction $deleteInstitution) {}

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

        $query->select((new Institution)->getQualifiedKeyName())
            ->eachById(function (Institution $candidate) use ($threshold, &$found, &$pruned): void {
                $found++;

                try {
                    $pruned += $candidate->getConnection()->transaction(function () use ($candidate, $threshold): int {
                        $record = Institution::query()->whereKey($candidate->getKey())->lockForUpdate()->first();

                        if (! $record instanceof Institution || ! $this->candidates($threshold)->whereKey($record->getKey())->exists()) {
                            return 0;
                        }

                        $this->deleteInstitution->handle($record);

                        return $record->exists ? 0 : 1;
                    });
                } catch (ModelDeletionVetoed $exception) {
                    report($exception);
                }
            }, 100);

        return ['found' => $found, 'pruned' => $pruned];
    }

    /** @return Builder<Institution> */
    private function candidates(Carbon $threshold): Builder
    {
        $model = new Institution;
        $key = $model->getQualifiedKeyName();
        $involvements = EventInvolvement::query()
            ->where('involveable_type', $model->getMorphClass())
            ->whereColumn('involveable_id', $key);

        return Institution::query()
            ->where('status', 'pending')
            ->where('created_at', '<', $threshold)
            ->whereDoesntHave('events')
            ->whereDoesntHave('members')
            ->whereDoesntHave('memberInvitations')
            ->whereDoesntHave('follows')
            ->whereDoesntHave('media')
            ->whereDoesntHave('venues')
            ->whereDoesntHave('spaces')
            ->whereDoesntHave('persons')
            ->whereDoesntHave('contributionRequests')
            ->whereDoesntHave('membershipApplications')
            ->whereNotExists($involvements->toBase()->selectRaw('1'));
    }
}
