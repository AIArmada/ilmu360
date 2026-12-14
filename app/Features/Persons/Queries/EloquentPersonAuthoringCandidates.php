<?php

declare(strict_types=1);

namespace App\Features\Persons\Queries;

use App\Features\Persons\Api\PersonAuthoringCandidates;
use App\Features\Persons\Models\Person;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use Illuminate\Database\Eloquent\Builder;

final readonly class EloquentPersonAuthoringCandidates implements PersonAuthoringCandidates
{
    /**
     * @var list<string>
     */
    private const array ALLOWED_STATUSES = ['verified', 'pending'];

    public function options(?AccountActor $submitter): array
    {
        return $this->submitterQuery($submitter)
            ->orderBy('name')
            ->with('titleAssignments.title.category')
            ->get(['id', 'name', 'middle_name', 'family_name'])
            ->mapWithKeys(static fn (Person $person): array => [
                (string) $person->id => (string) $person->formatted_name,
            ])
            ->all();
    }

    public function labels(?AccountActor $submitter, array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        return $this->submitterQuery($submitter)
            ->whereKey($personIds)
            ->orderBy('name')
            ->with('titleAssignments.title.category')
            ->get(['id', 'name', 'middle_name', 'family_name'])
            ->mapWithKeys(static fn (Person $person): array => [
                (string) $person->id => (string) $person->formatted_name,
            ])
            ->all();
    }

    public function canUse(?AccountActor $submitter, string $personId): bool
    {
        return $this->submitterQuery($submitter)
            ->whereKey($personId)
            ->exists();
    }

    /**
     * @param  list<mixed>  $personIds
     * @return list<string>
     */
    public function unusableIds(?AccountActor $submitter, array $personIds): array
    {
        $ids = array_values(array_unique(array_filter(
            $personIds,
            static fn (mixed $id): bool => is_string($id) && $id !== '',
        )));

        if ($ids === []) {
            return [];
        }

        $usable = $this->submitterQuery($submitter)
            ->whereKey($ids)
            ->pluck('persons.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return array_values(array_diff($ids, $usable));
    }

    /**
     * @return Builder<Person>
     */
    private function submitterQuery(?AccountActor $submitter): Builder
    {
        return Person::query()
            ->whereIn('persons.status', self::ALLOWED_STATUSES)
            ->where(function (Builder $visibilityQuery) use ($submitter): void {
                $visibilityQuery->where('allow_public_event_submission', true);

                if ($submitter instanceof User) {
                    $visibilityQuery->orWhereHas(
                        'members',
                        fn (Builder $memberQuery): Builder => $memberQuery->whereKey($submitter->getKey()),
                    );
                }
            });
    }
}
