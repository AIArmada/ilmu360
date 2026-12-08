<?php

declare(strict_types=1);

namespace App\Features\Persons\Queries;

use App\Features\Persons\Api\PersonDirectoryRecord;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Persons\Api\PersonSummary;
use App\Features\Persons\Api\PublicAuthorIdsSql;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Features\Reports\Api\ReportSubject;
use App\Features\Reports\Api\ReportSubjectType;
use App\Platform\Admin\AdminResourceUrl;
use App\Platform\Models\SlugOrUuidResolver;
use App\Shared\Directory\FollowableSubject;
use App\Shared\Discovery\PublicSearchIdsSql;
use BackedEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

final readonly class EloquentPersonLookup implements PersonLookup
{
    public function __construct(private SlugOrUuidResolver $resolver) {}

    /**
     * Resolved lazily so directory/follow reads do not construct the search
     * services (and their caches) unless a search-specific method is called.
     */
    private function search(): PersonSearchService
    {
        return app(PersonSearchService::class);
    }

    public function shareIdentityBySlug(string $slug): ?array
    {
        $person = Person::query()
            ->where('slug', $slug)
            ->with('titleAssignments.title.category')
            ->first(['id', 'slug', 'name', 'middle_name', 'family_name']);

        if (! $person instanceof Person) {
            return null;
        }

        return [
            'id' => (string) $person->getKey(),
            'slug' => (string) $person->slug,
            'title' => (string) $person->formatted_name,
        ];
    }

    public function contributionResponseById(string $personId): ?array
    {
        if (! Str::isUuid($personId)) {
            return null;
        }

        $person = Person::query()->find($personId, ['id', 'slug', 'name', 'status']);

        if (! $person instanceof Person) {
            return null;
        }

        $status = $person->status;

        return [
            'id' => (string) $person->getKey(),
            'slug' => (string) $person->slug,
            'name' => (string) $person->name,
            'status' => $status instanceof BackedEnum ? (string) $status->value : (string) $status,
        ];
    }

    public function personsForMember(string $accountId): array
    {
        if (! Str::isUuid($accountId)) {
            return [];
        }

        return array_values(Person::query()
            ->whereHas('members', fn (Builder $query): Builder => $query->whereKey($accountId))
            ->with('titleAssignments.title.category')
            ->withCount('members')
            ->orderBy('name')
            ->get()
            ->map(fn (Person $person): PersonDirectoryRecord => $this->directoryRecord($person))
            ->all());
    }

    /**
     * @return array<string, string>
     */
    public function submissionNameOptions(): array
    {
        return Person::query()
            ->whereIn('status', ['verified', 'pending'])
            ->orderBy('name')
            ->with('titleAssignments.title.category')
            ->get()
            ->mapWithKeys(static fn (Person $person): array => [
                (string) $person->id => (string) $person->formatted_name,
            ])
            ->all();
    }

    public function publicAuthorIdsSql(): PublicAuthorIdsSql
    {
        $query = Person::query()->active()->select('persons.id')->toBase();

        return new PublicAuthorIdsSql($query->toSql(), $query->getBindings());
    }

    public function resolveIdentifier(string $identifier): ?string
    {
        $entity = $this->entity($identifier);

        return $entity instanceof Person ? (string) $entity->getKey() : null;
    }

    public function findFollowableSubject(string $identifier): ?FollowableSubject
    {
        $person = $this->entity($identifier);

        if (! $person instanceof Person) {
            return null;
        }

        return new FollowableSubject(
            id: (string) $person->getKey(),
            slug: (string) $person->slug,
            type: 'person',
            morphType: $person->getMorphClass(),
            isPubliclyVisible: in_array((string) $person->status, ['verified', 'pending'], true),
        );
    }

    public function findDirectoryFollowableSubject(string $identifier): ?FollowableSubject
    {
        $identifier = trim($identifier);

        if ($identifier === '') {
            return null;
        }

        $person = $this->resolver->first(
            Person::query()
                ->speakers()
                ->whereIn('persons.status', ['verified', 'pending']),
            'persons.slug',
            $identifier,
        );

        if (! $person instanceof Person) {
            return null;
        }

        return new FollowableSubject(
            id: (string) $person->getKey(),
            slug: (string) $person->slug,
            type: 'person',
            morphType: $person->getMorphClass(),
            isPubliclyVisible: true,
        );
    }

    /**
     * @return array<string, string>
     */
    public function authorOptions(string $search = '', int $limit = 50): array
    {
        $term = '%'.trim($search).'%';

        return $this->authorLabelsForModels(
            $this->authorBaseQuery()
                ->where(fn (Builder $query) => $query
                    ->whereLike('name', $term)
                    ->orWhereLike('middle_name', $term)
                    ->orWhereLike('family_name', $term))
                ->orderBy('name')
                ->limit(max(1, $limit))
                ->get(),
        );
    }

    /**
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function authorLabels(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, Str::isUuid(...))));

        $personIds = array_values(array_filter($personIds, static fn (string $id): bool => $id !== ''));

        if ($personIds === []) {
            return [];
        }

        return $this->authorLabelsForModels(
            $this->authorBaseQuery()->whereKey($personIds)->get(),
        );
    }

    /**
     * @return Builder<Person>
     */
    private function authorBaseQuery(): Builder
    {
        return Person::query()
            ->whereIn('status', ['verified', 'pending'])
            ->with('titleAssignments.title.category');
    }

    /**
     * @param  iterable<int, Person>  $persons
     * @return array<string, string>
     */
    private function authorLabelsForModels(iterable $persons): array
    {
        $rows = [];

        foreach ($persons as $person) {
            $formatted = trim((string) $person->formatted_name);
            $rows[(string) $person->getKey()] = [
                'label' => $formatted !== '' ? $formatted : trim((string) $person->name),
                'slug' => (string) $person->slug,
            ];
        }

        $counts = array_count_values(array_column($rows, 'label'));
        $labels = [];

        foreach ($rows as $id => $row) {
            $labels[$id] = ($counts[$row['label']] ?? 0) > 1
                ? $row['label'].' · '.$row['slug']
                : $row['label'];
        }

        return $labels;
    }

    public function find(string $identifier): ?PersonSummary
    {
        $entity = $this->entity($identifier);
        if (! $entity instanceof Person) {
            return null;
        }

        return $this->summary($entity);
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, PersonSummary>
     */
    public function summariesByIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));

        if (count($ids) > 500) {
            $results = [];

            foreach (array_chunk($ids, 500) as $batch) {
                $results += $this->summariesByIds($batch);
            }

            return $results;
        }

        if ($ids === []) {
            return [];
        }

        return Person::query()->whereKey($ids)->with(['titleAssignments.title.category', 'media'])->get()
            ->mapWithKeys(fn (Person $entity): array => [(string) $entity->getKey() => $this->summary($entity)])
            ->all();
    }

    private function summary(Person $entity): PersonSummary
    {
        $fallback = (string) $entity->getKey();
        $status = $entity->getAttribute('status');
        $status = $status instanceof BackedEnum ? (string) $status->value : (filled($status) ? (string) $status : null);
        $slug = $entity->getAttribute('slug');
        $image = $entity->public_main_url;

        return new PersonSummary(
            id: $fallback,
            title: filled($entity->formatted_name) ? (string) $entity->formatted_name : $fallback,
            slug: filled($slug) ? (string) $slug : null,
            status: $status,
            publicUrl: route('persons.show', $entity),
            adminUrl: AdminResourceUrl::edit('persons', (string) $entity->getRouteKey()),
            imageUrl: is_string($image) && $image !== '' ? $image : null,
        );
    }

    public function findReportSubject(string $id): ?ReportSubject
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $entity = Person::query()->find($id);

        return $entity instanceof Person ? $this->reportSubject($entity) : null;
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, ReportSubject>
     */
    public function findReportSubjects(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, Str::isUuid(...))));

        if (count($ids) > 500) {
            $results = [];

            foreach (array_chunk($ids, 500) as $batch) {
                $results += $this->findReportSubjects($batch);
            }

            return $results;
        }

        if ($ids === []) {
            return [];
        }

        return Person::query()->whereKey($ids)->with(['titleAssignments.title.category', 'media'])->get()
            ->mapWithKeys(fn (Person $entity): array => [(string) $entity->getKey() => $this->reportSubject($entity)])
            ->all();
    }

    public function resolveReportSubject(string $identifier): ?ReportSubject
    {
        $entity = $this->entity($identifier);

        return $entity instanceof Person ? $this->reportSubject($entity) : null;
    }

    private function entity(string $identifier): ?Person
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        return $this->resolver->first(Person::query(), 'persons.slug', $identifier);
    }

    private function reportSubject(Person $entity): ReportSubject
    {
        $id = (string) $entity->getKey();

        return new ReportSubject(
            type: ReportSubjectType::Person,
            id: $id,
            label: __('Speaker'),
            title: filled($entity->getAttribute('formatted_name')) ? (string) $entity->getAttribute('formatted_name') : $id,
            slug: (string) $entity->getAttribute('slug'),
            publicUrl: route('persons.show', $entity),
            adminUrl: AdminResourceUrl::edit('persons', (string) $entity->getRouteKey()),
            imageUrl: $entity->getAttribute('public_main_url'),
        );
    }

    public function publicSearchIdsSql(string $search): PublicSearchIdsSql
    {
        $query = $this->search()->applyPublicSearch(Person::query()->whereIn('status', ['verified', 'pending'])->select('persons.id'), $search)->toBase();

        return new PublicSearchIdsSql($query->toSql(), $query->getBindings());
    }

    public function exists(string $personId): bool
    {
        return Str::isUuid($personId) && Person::query()->whereKey($personId)->exists();
    }

    public function assertExists(string $personId): void
    {
        if (! $this->exists($personId)) {
            throw (new ModelNotFoundException)->setModel(Person::class, [$personId]);
        }
    }

    public function personMorphType(): string
    {
        return (new Person)->getMorphClass();
    }

    /**
     * @return array<string, string>
     */
    public function directoryOptions(string $search = '', int $limit = 50): array
    {
        $query = Person::query()
            ->whereIn('status', ['verified', 'pending']);

        $normalizedSearch = trim($search);

        if ($normalizedSearch !== '') {
            $query->whereLike('name', '%'.$normalizedSearch.'%');
        }

        return $query
            ->orderBy('name')
            ->with('titleAssignments.title.category')
            ->limit(max(1, $limit))
            ->get(['id', 'name', 'middle_name', 'family_name'])
            ->mapWithKeys(static fn (Person $person): array => [
                (string) $person->id => $person->formatted_name,
            ])
            ->all();
    }

    /**
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function directoryLabels(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, Str::isUuid(...))));

        if (count($personIds) > 500) {
            $results = [];

            foreach (array_chunk($personIds, 500) as $batch) {
                $results += $this->directoryLabels($batch);
            }

            return $results;
        }

        if ($personIds === []) {
            return [];
        }

        return Person::query()
            ->whereIn('status', ['verified', 'pending'])
            ->whereIn('id', $personIds)
            ->with('titleAssignments.title.category')
            ->get(['id', 'name', 'middle_name', 'family_name'])
            ->mapWithKeys(static fn (Person $person): array => [
                (string) $person->id => $person->formatted_name,
            ])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function nameOptions(string $search = '', int $limit = 50): array
    {
        $query = Person::query();
        $normalizedSearch = trim($search);

        if ($normalizedSearch !== '') {
            $query->where('name', 'like', '%'.$normalizedSearch.'%');
        }

        return $query
            ->orderBy('name')
            ->limit(max(1, $limit))
            ->pluck('name', 'id')
            ->mapWithKeys(static fn (mixed $name, mixed $id): array => [(string) $id => (string) $name])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public function membershipApplicationOptions(string $search = ''): array
    {
        $query = Person::query()
            ->where('status', 'verified')
            ->whereIn('status', ['verified', 'pending']);

        $normalizedSearch = trim($search);

        if ($normalizedSearch !== '') {
            $query->whereLike('name', "%{$normalizedSearch}%");
        }

        return $query
            ->orderBy('name')
            ->limit(50)
            ->get()
            ->mapWithKeys(static fn (Person $person): array => [
                (string) $person->slug => (string) $person->formatted_name,
            ])
            ->all();
    }

    public function membershipApplicationLabel(string $slug): ?string
    {
        $person = Person::query()
            ->where('status', 'verified')
            ->whereIn('status', ['verified', 'pending'])
            ->where('slug', $slug)
            ->first();

        return $person instanceof Person ? (string) $person->formatted_name : null;
    }

    /**
     * @return list<array{id: string, slug: string, title: string, subtitle: ?string}>
     */
    public function searchPublicContributionTargets(string $search = '', int $limit = 12): array
    {
        $query = Person::query()->where('status', 'verified');
        $term = trim($search);

        if ($term !== '') {
            $pattern = "%{$term}%";
            $query->where(fn (Builder $nameQuery): Builder => $nameQuery
                ->whereLike('name', $pattern)
                ->orWhereLike('middle_name', $pattern)
                ->orWhereLike('family_name', $pattern));
        }

        /** @var list<array{id: string, slug: string, title: string, subtitle: ?string}> $targets */
        $targets = $query
            ->orderBy('name')
            ->limit(max($limit, 1))
            ->with(['titleAssignments.title.category', 'institutions.names'])
            ->get()
            ->map(function (Person $person): array {
                $institution = $person->institutions->firstWhere('pivot.is_primary', true)
                    ?? $person->institutions->first();
                $institutionName = $institution?->getAttribute('display_name');
                $formattedName = (string) $person->formatted_name;

                return [
                    'id' => (string) $person->getKey(),
                    'slug' => filled($person->slug) ? (string) $person->slug : (string) $person->getKey(),
                    'title' => $formattedName !== '' ? $formattedName : (string) $person->name,
                    'subtitle' => is_string($institutionName) && $institutionName !== '' ? $institutionName : null,
                ];
            })
            ->values()
            ->all();

        return $targets;
    }

    public function followedPersons(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, Str::isUuid(...))));

        return array_values(Person::query()
            ->whereKey($personIds)
            ->with('titleAssignments.title.category')
            ->orderBy('name')
            ->get()
            ->map(fn (Person $person): PersonDirectoryRecord => $this->directoryRecord($person))
            ->all());
    }

    public function personsByIds(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, Str::isUuid(...))));

        return array_values(Person::query()
            ->whereKey($personIds)
            ->with('titleAssignments.title.category')
            ->orderBy('name')
            ->get()
            ->map(fn (Person $person): PersonDirectoryRecord => $this->directoryRecord($person))
            ->all());
    }

    private function directoryRecord(Person $person): PersonDirectoryRecord
    {
        $bio = $person->getAttribute('bio');
        $localizedBio = is_array($bio)
            ? (data_get($bio, app()->getLocale()) ?: data_get($bio, 'en') ?: '')
            : $bio;
        $status = $person->getAttribute('status');

        return new PersonDirectoryRecord(
            id: (string) $person->getKey(),
            name: (string) $person->name,
            formattedName: (string) $person->formatted_name,
            slug: is_string($person->slug) ? $person->slug : null,
            status: $status instanceof BackedEnum ? (string) $status->value : (is_string($status) ? $status : null),
            bio: is_string($localizedBio) ? $localizedBio : '',
            memberCount: (int) ($person->getAttributes()['members_count'] ?? 0),
        );
    }

    /**
     * @param  list<string>  $personIds
     * @return array<string, string>
     */
    public function namesByIds(array $personIds): array
    {
        $personIds = array_values(array_unique(array_filter($personIds, Str::isUuid(...))));

        if (count($personIds) > 500) {
            $results = [];

            foreach (array_chunk($personIds, 500) as $batch) {
                $results += $this->namesByIds($batch);
            }

            return $results;
        }

        if ($personIds === []) {
            return [];
        }

        return Person::query()
            ->whereKey($personIds)
            ->pluck('name', 'id')
            ->mapWithKeys(static fn (mixed $name, mixed $id): array => [(string) $id => (string) $name])
            ->all();
    }
}
