<?php

declare(strict_types=1);

namespace App\Features\Persons\Actions;

use App\Features\Persons\Api\PruneOrphanedPersons;
use App\Features\Contributions\Models\ContributionRequest;
use App\Features\Membership\Models\MembershipApplication;
use App\Features\Persons\Models\Person;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final readonly class PruneOrphanedPersonsAction implements PruneOrphanedPersons
{
    public function __construct(private DeletePersonAction $deletePerson) {}

    /**
     * @return array{found: int, pruned: int}
     */
    public function __invoke(int $hours, bool $dryRun = false): array
    {
        $threshold = Carbon::now()->subHours($hours);
        $query = $this->candidates($threshold);
        $found = 0;
        $pruned = 0;

        if ($dryRun) {
            return ['found' => $query->count(), 'pruned' => 0];
        }

        $query->select((new Person)->getQualifiedKeyName())
            ->eachById(function (Person $candidate) use ($threshold, &$found, &$pruned): void {
                $found++;

                $pruned += $candidate->getConnection()->transaction(function () use ($candidate, $threshold): int {
                    $record = Person::query()->whereKey($candidate->getKey())->lockForUpdate()->first();

                    if (! $record instanceof Person || ! $this->candidates($threshold)->whereKey($record->getKey())->exists()) {
                        return 0;
                    }

                    $this->deletePerson->handle($record);

                    return $record->exists ? 0 : 1;
                });
            }, 100);

        return ['found' => $found, 'pruned' => $pruned];
    }

    /** @return Builder<Person> */
    private function candidates(Carbon $threshold): Builder
    {
        $model = new Person;
        $key = $model->getQualifiedKeyName();
        $contributions = ContributionRequest::query()
            ->where('entity_type', $model->getMorphClass())
            ->whereColumn('entity_id', $key);
        $applications = MembershipApplication::query()
            ->where('subject_type', $model->getMorphClass())
            ->whereColumn('subject_id', $key);

        return Person::query()
            ->where('status', 'pending')
            ->where('created_at', '<', $threshold)
            ->whereDoesntHave('events')
            ->whereDoesntHave('eventKeyPeople')
            ->whereDoesntHave('members')
            ->whereDoesntHave('memberInvitations')
            ->whereDoesntHave('follows')
            ->whereDoesntHave('media')
            ->whereDoesntHave('institutions')
            ->whereNotExists($contributions->toBase()->selectRaw('1'))
            ->whereNotExists($applications->toBase()->selectRaw('1'));
    }
}
