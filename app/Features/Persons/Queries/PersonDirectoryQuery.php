<?php

declare(strict_types=1);

namespace App\Features\Persons\Queries;

use AIArmada\Persons\Enums\AssignmentStatus;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Persons\Models\Person;
use App\Features\Persons\Services\PersonSearchService;
use App\Platform\Search\DirectoryPageQuery;
use App\Platform\Search\DirectoryRotation;
use App\Platform\Search\DiscoveryPageBounds;
use App\Platform\Search\DiscoveryPerformance;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final readonly class PersonDirectoryQuery
{
    private const int MIN_SEARCH_LENGTH = 3;

    public function __construct(
        private PersonSearchService $searchService,
        private EventScheduleReads $scheduleReads,
    ) {}

    /**
     * @param  list<string>  $followingPersonIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array<string, mixed>  $requestQuery
     * @return LengthAwarePaginator<int, Person>
     */
    public function paginate(
        ?string $search,
        ?string $sort,
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
        int $page,
        array $paginationMeta,
        array $requestQuery = [],
        string $requestUrl = '',
        int $perPage = 12,
        ?string $directorySeed = null,
        ?string $directoryCursor = null,
        ?string $actorId = null,
    ): LengthAwarePaginator {
        $started = hrtime(true);
        $page = DiscoveryPageBounds::validate($page, $perPage);
        $trimmedSearch = is_string($search) ? trim($search) : '';
        $normalizedSearch = $trimmedSearch === '' ? null : $trimmedSearch;

        DirectoryRotation::requestedCursor($directoryCursor, $normalizedSearch === null && $sort !== 'name', $page !== 1);

        if ($normalizedSearch === null) {
            if ($sort !== 'name') {
                $query = $this->basePersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds);

                return DirectoryPageQuery::recordResult(
                    $this->attachUpcomingEventCountsToPaginator(
                        DirectoryRotation::paginateWithContinuation(
                            $query, 'persons.id', DirectoryRotation::continuationSeed($directorySeed), $page,
                            $perPage, $paginationMeta, 'penceramah', $directoryCursor, $actorId,
                            liveUpcomingClock: $upcomingOnly,
                        )['paginator']->appends($paginationMeta['query']),
                    ),
                    'penceramah',
                    $started,
                );
            }

            return DirectoryPageQuery::recordResult(
                $this->attachUpcomingEventCountsToPaginator(
                    $this->paginateQuery(
                        $this->applySort(
                            $this->basePersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds),
                            $sort,
                        ),
                        $page,
                        $paginationMeta,
                        $perPage,
                    ),
                ),
                'penceramah',
                $started,
            );
        }

        if (mb_strlen($normalizedSearch) < self::MIN_SEARCH_LENGTH) {
            return DirectoryPageQuery::recordResult($this->emptyPaginator($page, $paginationMeta, $perPage), 'penceramah', $started);
        }

        $directMatches = $this->directSearch(
            $normalizedSearch,
            $sort,
            $titleId,
            $languageId,
            $stateId,
            $upcomingOnly,
            $followedOnly,
            $followingPersonIds,
            $page,
            $paginationMeta,
            $requestQuery,
            $requestUrl,
            $perPage,
        );

        if ($directMatches->total() > 0) {
            return DirectoryPageQuery::recordResult($directMatches, 'penceramah', $started);
        }

        return DirectoryPageQuery::recordResult(
            $this->fuzzySearch(
                $normalizedSearch,
                $sort,
                $titleId,
                $languageId,
                $stateId,
                $upcomingOnly,
                $followedOnly,
                $followingPersonIds,
                $page,
                $paginationMeta,
                $requestQuery,
                $requestUrl,
                $perPage,
            ),
            'penceramah',
            $started,
        );
    }

    /**
     * @param  list<string>  $followingPersonIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array<string, mixed>  $requestQuery
     * @return LengthAwarePaginator<int, Person>
     */
    private function directSearch(
        string $search,
        ?string $sort,
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
        int $page,
        array $paginationMeta,
        array $requestQuery,
        string $requestUrl,
        int $perPage,
    ): LengthAwarePaginator {
        $requiresLocalSearch = $this->requiresScopedSearch($sort, $titleId, $languageId, $stateId, $upcomingOnly, $followedOnly);

        $normalized = $this->searchService->normalizedSearch($search);
        $matchingIds = $requiresLocalSearch || $normalized === null
            ? null
            : $this->searchService->remotePublicSearchIds($normalized)['ids'];

        if ($matchingIds === null) {
            $query = $this->searchService->applyPublicSearch(
                $this->basePersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds),
                $search,
            );

            if ($sort === 'name') {
                return $this->attachUpcomingEventCountsToPaginator(
                    $this->paginateQuery(
                        $this->applySort($query, $sort),
                        $page,
                        ['path' => $requestUrl !== '' ? $requestUrl : $paginationMeta['path'], 'query' => $requestQuery],
                        $perPage,
                        appendQuery: false,
                    ),
                );
            }

            return $this->attachUpcomingEventCountsToPaginator(
                $this->paginateQuery(
                    $query->orderBy('persons.family_name')->orderBy('persons.name')->orderBy('persons.id'),
                    $page,
                    $paginationMeta,
                    $perPage,
                ),
            );
        }

        if ($matchingIds === []) {
            return $this->emptyPaginator($page, $paginationMeta, $perPage);
        }

        return $this->orderedIdPaginator(
            $matchingIds,
            $sort,
            $titleId,
            $languageId,
            $stateId,
            $upcomingOnly,
            $followedOnly,
            $followingPersonIds,
            $page,
            $paginationMeta,
            $requestQuery,
            $requestUrl,
            $perPage,
        );
    }

    /**
     * @param  list<string>  $followingPersonIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array<string, mixed>  $requestQuery
     * @return LengthAwarePaginator<int, Person>
     */
    private function fuzzySearch(
        string $search,
        ?string $sort,
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
        int $page,
        array $paginationMeta,
        array $requestQuery,
        string $requestUrl,
        int $perPage,
    ): LengthAwarePaginator {
        $normalizedSearch = $this->searchService->normalizedSearch($search);

        if ($normalizedSearch === null) {
            return $this->emptyPaginator($page, $paginationMeta, $perPage);
        }

        $candidateIds = $this->requiresScopedSearch($sort, $titleId, $languageId, $stateId, $upcomingOnly, $followedOnly)
            ? null
            : $this->searchService->remotePublicSearchIds($normalizedSearch, fuzzy: true)['ids'];

        if ($candidateIds === null) {
            $query = $this->searchService->applyPublicFuzzySearch(
                $this->basePersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds),
                $normalizedSearch,
            );

            if ($sort === 'name') {
                return $this->attachUpcomingEventCountsToPaginator(
                    $this->paginateQuery(
                        $this->applySort($query->reorder(), $sort),
                        $page,
                        ['path' => $requestUrl !== '' ? $requestUrl : $paginationMeta['path'], 'query' => $requestQuery],
                        $perPage,
                        appendQuery: false,
                    ),
                );
            }

            return $this->attachUpcomingEventCountsToPaginator($this->paginateQuery($query, $page, $paginationMeta, $perPage));
        }

        return $this->orderedIdPaginator(
            $candidateIds,
            $sort,
            $titleId,
            $languageId,
            $stateId,
            $upcomingOnly,
            $followedOnly,
            $followingPersonIds,
            $page,
            $paginationMeta,
            $requestQuery,
            $requestUrl,
            $perPage,
        );
    }

    /**
     * @param  list<string>  $orderedIds
     * @param  list<string>  $followingPersonIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array<string, mixed>  $requestQuery
     * @return LengthAwarePaginator<int, Person>
     */
    private function orderedIdPaginator(
        array $orderedIds,
        ?string $sort,
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
        int $page,
        array $paginationMeta,
        array $requestQuery,
        string $requestUrl,
        int $perPage,
    ): LengthAwarePaginator {
        $orderedIds = $this->scopeOrderedIds(
            $orderedIds,
            $titleId,
            $languageId,
            $stateId,
            $upcomingOnly,
            $followedOnly,
            $followingPersonIds,
        );

        if ($orderedIds === []) {
            return $this->emptyPaginator($page, $paginationMeta, $perPage);
        }

        if ($sort === 'name') {
            return $this->attachUpcomingEventCountsToPaginator(
                $this->paginateQuery(
                    $this->applySort(
                        $this->basePersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds)
                            ->whereIn('persons.id', $orderedIds),
                        $sort,
                    ),
                    $page,
                    ['path' => $requestUrl !== '' ? $requestUrl : $paginationMeta['path'], 'query' => $requestQuery],
                    $perPage,
                    appendQuery: false,
                ),
            );
        }

        $paginatedIds = array_slice($orderedIds, ($page - 1) * $perPage, $perPage);

        if ($paginatedIds === []) {
            return new LengthAwarePaginator(collect(), count($orderedIds), $perPage, $page, $paginationMeta);
        }

        $positions = array_flip($paginatedIds);

        $persons = $this->basePersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds)
            ->whereIn('persons.id', $paginatedIds)
            ->get()
            ->sortBy(static fn (Person $person): int => $positions[(string) $person->id] ?? PHP_INT_MAX)
            ->values();

        $this->attachUpcomingEventCountsToPersons($persons);

        return new LengthAwarePaginator($persons, count($orderedIds), $perPage, $page, $paginationMeta);
    }

    /**
     * @param  list<string>  $orderedIds
     * @param  list<string>  $followingPersonIds
     * @return list<string>
     */
    private function scopeOrderedIds(
        array $orderedIds,
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
    ): array {
        if ($orderedIds === []) {
            return [];
        }

        $positions = array_flip($orderedIds);

        $scopedIds = $this->scopedPersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds)
            ->whereIn('persons.id', $orderedIds)
            ->pluck('persons.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        return array_values(collect($scopedIds)
            ->sortBy(static fn (string $id): int => $positions[$id] ?? PHP_INT_MAX)
            ->all());
    }

    /**
     * @param  Builder<Person>  $query
     * @return Builder<Person>
     */
    private function applySort(Builder $query, ?string $sort): Builder
    {
        return match ($sort) {
            'name' => $query->orderBy('persons.name')->orderBy('persons.id'),
            default => $query->publicDirectoryOrder(),
        };
    }

    /**
     * @param  list<string>  $followingPersonIds
     * @return Builder<Person>
     */
    private function basePersonsQuery(
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
    ): Builder {
        return $this->scopedPersonsQuery($titleId, $languageId, $stateId, $upcomingOnly, $followedOnly, $followingPersonIds)->select(['persons.id', 'persons.name', 'persons.middle_name', 'persons.family_name', 'persons.gender', 'persons.slug', 'persons.status', 'persons.speaker_status', 'persons.is_featured', 'persons.order_column', 'persons.nationality_country_id', 'persons.published_at', 'persons.verified_at', 'persons.verified_by', 'persons.allow_public_event_submission', 'persons.public_submission_locked_at', 'persons.public_submission_locked_by'])->with([
            'media' => static function (MorphMany $relation): void {
                $relation->where('collection_name', 'profile');
            },
            'addresses.state',
            // Matches the lazy path in formatted_name (active assignments
            // with title.category) so cards never query per person.
            'titleAssignments' => static function (MorphMany $relation): void {
                $relation
                    ->where('status', AssignmentStatus::Active)
                    ->with('title.category');
            },
        ]);
    }

    private function requiresScopedSearch(?string $sort, ?string $titleId, ?string $languageId, ?string $stateId, bool $upcomingOnly, bool $followedOnly): bool
    {
        return $sort === 'name' || $titleId !== null || $languageId !== null || $stateId !== null || $upcomingOnly || $followedOnly;
    }

    /**
     * @param  list<string>  $followingPersonIds
     * @return Builder<Person>
     */
    private function scopedPersonsQuery(
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
    ): Builder {
        return $this->applyDirectoryFilters(
            Person::query()
                ->speakers()
                ->whereIn('status', ['verified', 'pending']),
            $titleId,
            $languageId,
            $stateId,
            $upcomingOnly,
            $followedOnly,
            $followingPersonIds,
        );
    }

    /**
     * @param  Builder<Person>  $query
     * @param  list<string>  $followingPersonIds
     * @return Builder<Person>
     */
    private function applyDirectoryFilters(
        Builder $query,
        ?string $titleId,
        ?string $languageId,
        ?string $stateId,
        bool $upcomingOnly,
        bool $followedOnly,
        array $followingPersonIds,
    ): Builder {
        return $query
            ->when($followedOnly, static function (Builder $query) use ($followingPersonIds): void {
                $query->whereIn('persons.id', $followingPersonIds);
            })
            ->when($titleId !== null, static function (Builder $query) use ($titleId): void {
                $query->whereHas('titleAssignments', static function (Builder $titleQuery) use ($titleId): void {
                    $titleQuery
                        ->where('title_id', $titleId)
                        ->where('status', AssignmentStatus::Active);
                });
            })
            ->when($languageId !== null, static function (Builder $query) use ($languageId): void {
                $query->whereHas('languages', static function (Builder $languageQuery) use ($languageId): void {
                    $languageQuery->where('languages.id', $languageId);
                });
            })
            ->when($stateId !== null, static function (Builder $query) use ($stateId): void {
                $query->whereHas('addresses', static function (Builder $addressQuery) use ($stateId): void {
                    $addressQuery->where('state_id', $stateId);
                });
            })
            ->when($upcomingOnly, function (Builder $query): void {
                $predicate = $this->scheduleReads->upcomingSpeakerPredicate();
                $query->whereRaw(new UpcomingSpeakerPredicate($predicate), $predicate->bindings);
            });
    }

    /**
     * @param  Builder<Person>  $query
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Person>
     */
    private function paginateQuery(
        Builder $query,
        int $page,
        array $paginationMeta,
        int $perPage,
        bool $appendQuery = true,
    ): LengthAwarePaginator {
        $paginator = DirectoryPageQuery::paginate($query, $page, $perPage, $paginationMeta, 'penceramah');

        return $appendQuery ? $paginator->appends($paginationMeta['query']) : $paginator;
    }

    /**
     * @param  LengthAwarePaginator<int, Person>  $paginator
     * @return LengthAwarePaginator<int, Person>
     */
    private function attachUpcomingEventCountsToPaginator(LengthAwarePaginator $paginator): LengthAwarePaginator
    {
        $this->attachUpcomingEventCountsToPersons($paginator->getCollection());

        return $paginator;
    }

    /**
     * @param  Collection<int, Person>  $persons
     */
    private function attachUpcomingEventCountsToPersons(Collection $persons): void
    {
        $started = hrtime(true);
        $personIds = $persons
            ->map(static fn (Person $person): string => (string) $person->getKey())
            ->filter(static fn (string $id): bool => $id !== '')
            ->values()
            ->all();

        if ($personIds === []) {
            return;
        }

        $facts = $this->scheduleReads->personDirectoryFacts(array_values($personIds));

        foreach ($persons as $person) {
            $fact = $facts[(string) $person->getKey()] ?? [
                'events_count' => 0,
                'next_event_slug' => null,
                'next_event_title' => null,
                'next_event_starts_at' => null,
            ];

            $person->setAttribute('events_count', (int) $fact['events_count']);
            $person->setAttribute('next_event_slug', $fact['next_event_slug']);
            $person->setAttribute('next_event_title', $fact['next_event_title']);
            $person->setAttribute(
                'next_event_starts_at',
                is_string($fact['next_event_starts_at']) && $fact['next_event_starts_at'] !== ''
                    ? CarbonImmutable::parse($fact['next_event_starts_at'], 'UTC')
                    : null,
            );
        }

        DiscoveryPerformance::directoryCardFacts('penceramah', (hrtime(true) - $started) / 1_000_000, count($persons));
    }

    /**
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Person>
     */
    private function emptyPaginator(int $page, array $paginationMeta, int $perPage): LengthAwarePaginator
    {
        return new LengthAwarePaginator(collect(), 0, $perPage, max(1, $page), $paginationMeta);
    }
}
