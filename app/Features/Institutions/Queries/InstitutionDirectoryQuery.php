<?php

namespace App\Features\Institutions\Queries;

use App\Features\Events\Api\EventScheduleReads;
use App\Features\Institutions\Models\Institution;
use App\Features\Institutions\Services\InstitutionSearchService;
use App\Platform\Location\DirectoryAddressAreaPredicate;
use App\Platform\Search\DirectoryPageQuery;
use App\Platform\Search\DirectoryRotation;
use App\Platform\Search\DiscoveryPageBounds;
use App\Platform\Search\DiscoveryPerformance;
use App\Shared\Contracts\SearchEngineResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class InstitutionDirectoryQuery
{
    public function __construct(
        private InstitutionSearchService $searchService,
        private EventScheduleReads $scheduleReads,
        private SearchEngineResolver $engineResolver,
    ) {}

    /**
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    public function paginate(
        ?string $search,
        array $locationIds,
        bool $followedOnly,
        array $followingInstitutionIds,
        int $page,
        array $paginationMeta,
        int $perPage = 12,
        ?string $directorySeed = null,
        ?string $directoryCursor = null,
        ?string $actorId = null,
    ): LengthAwarePaginator {
        $started = hrtime(true);
        $page = DiscoveryPageBounds::validate($page, $perPage);
        $normalizedSearch = $this->searchService->normalizedSearch($search ?? '');
        $directorySeed = DirectoryRotation::continuationSeed($directorySeed);

        DirectoryRotation::requestedCursor($directoryCursor, $normalizedSearch === null, $page !== 1);

        if ($normalizedSearch === null) {
            $query = $this->baseInstitutionsQuery($locationIds, $followedOnly, $followingInstitutionIds);
            $paginator = DirectoryRotation::paginateWithContinuation(
                $query, 'institutions.id', $directorySeed, $page,
                $perPage, $paginationMeta, 'institusi', $directoryCursor, $actorId,
            )['paginator'];
        } else {
            $directMatches = $this->paginateDirectSearch(
                $normalizedSearch,
                $locationIds,
                $followedOnly,
                $followingInstitutionIds,
                $page,
                $paginationMeta,
                $perPage,
                $directorySeed,
            );

            $paginator = $directMatches->total() > 0 || mb_strlen($normalizedSearch) < 3
                ? $directMatches
                : $this->fuzzySearch(
                    $normalizedSearch,
                    $locationIds,
                    $followedOnly,
                    $followingInstitutionIds,
                    $page,
                    $paginationMeta,
                    $perPage,
                );
        }

        $this->attachNextPublicEvents($paginator->items());

        return DirectoryPageQuery::recordResult($paginator, 'institusi', $started);
    }

    /**
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    private function paginateDirectSearch(
        string $search,
        array $locationIds,
        bool $followedOnly,
        array $followingInstitutionIds,
        int $page,
        array $paginationMeta,
        int $perPage,
        string $directorySeed,
    ): LengthAwarePaginator {
        if (! $followedOnly && ! $this->hasLocationFilter($locationIds) && $this->engineResolver->isRemoteEngineAvailable()) {
            $orderedIds = $this->filterSearchIdsToCurrentScope(
                $this->searchService->publicSearchIds($search),
                $locationIds,
                false,
                $followingInstitutionIds,
                useDirectoryOrder: true,
                directorySeed: $directorySeed,
            );

            if ($orderedIds === []) {
                return $this->emptyPaginator($page, $paginationMeta, $perPage);
            }

            return $this->orderedIdPaginator(
                $orderedIds,
                $locationIds,
                false,
                $followingInstitutionIds,
                $page,
                $paginationMeta,
                $perPage,
            );
        }

        $query = $this->baseInstitutionsQuery($locationIds, $followedOnly, $followingInstitutionIds);
        $query = $this->searchService->applyPublicSearch($query, $search);

        return DirectoryRotation::paginate($query, 'institutions.id', $directorySeed, $page, $perPage, $paginationMeta, 'institusi');
    }

    /**
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     */
    private function hasLocationFilter(array $locationIds): bool
    {
        return ($locationIds['country_id'] ?? null) !== null
            || ($locationIds['state_id'] ?? null) !== null
            || ($locationIds['city_id'] ?? null) !== null
            || ($locationIds['locality_id'] ?? null) !== null
            || array_filter($locationIds['area_ids'] ?? []) !== [];
    }

    /**
     * @param  Builder<Institution>  $query
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    private function paginateQuery(Builder $query, int $page, array $paginationMeta, int $perPage): LengthAwarePaginator
    {
        return DirectoryPageQuery::paginate($query, $page, $perPage, $paginationMeta, 'institusi');
    }

    /**
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    private function fuzzySearch(
        string $search,
        array $locationIds,
        bool $followedOnly,
        array $followingInstitutionIds,
        int $page,
        array $paginationMeta,
        int $perPage,
    ): LengthAwarePaginator {
        if ($followedOnly || $this->hasLocationFilter($locationIds) || ! $this->engineResolver->isRemoteEngineAvailable()) {
            $query = $this->searchService->applyPublicFuzzySearch(
                $this->baseInstitutionsQuery($locationIds, $followedOnly, $followingInstitutionIds),
                $search,
            );

            return $this->paginateQuery($query, $page, $paginationMeta, $perPage);
        }

        $candidateIds = $this->searchService->publicFuzzySearchIds($search);

        $orderedIds = $this->filterSearchIdsToCurrentScope(
            $candidateIds,
            $locationIds,
            $followedOnly,
            $followingInstitutionIds,
        );

        if ($orderedIds === []) {
            return $this->emptyPaginator($page, $paginationMeta, $perPage);
        }

        return $this->orderedIdPaginator(
            $orderedIds,
            $locationIds,
            $followedOnly,
            $followingInstitutionIds,
            $page,
            $paginationMeta,
            $perPage,
        );
    }

    /**
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @return Builder<Institution>
     */
    private function baseInstitutionsQuery(array $locationIds, bool $followedOnly, array $followingInstitutionIds): Builder
    {
        $query = $this->scopedInstitutionsQuery($locationIds, $followedOnly, $followingInstitutionIds);

        return $query
            ->select(['institutions.id', 'institutions.name', 'institutions.slug', 'institutions.type', 'institutions.status', 'institutions.verified_by', 'institutions.verified_at', 'institutions.allow_public_event_submission', 'institutions.public_submission_locked_at', 'institutions.public_submission_locked_by'])
            ->with([
                'addresses.state',
                'addresses.city',
                'addresses.areaAssignments.area',
                'media' => static function (MorphMany $relation): void {
                    $relation->whereIn('collection_name', ['cover', 'logo']);
                },
            ]);
    }

    /**
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @return Builder<Institution>
     */
    private function scopedInstitutionsQuery(array $locationIds, bool $followedOnly, array $followingInstitutionIds): Builder
    {
        return $this->applyFollowedOnlyFilter(
            $this->applyLocationScope(
                Institution::query()->whereIn('status', ['verified', 'pending']),
                $locationIds,
            ),
            $followedOnly,
            $followingInstitutionIds,
        );
    }

    /**
     * @param  Builder<Institution>  $query
     * @param  list<string>  $followingInstitutionIds
     * @return Builder<Institution>
     */
    private function applyFollowedOnlyFilter(Builder $query, bool $followedOnly, array $followingInstitutionIds): Builder
    {
        if (! $followedOnly) {
            return $query;
        }

        return $query->whereIn('institutions.id', $followingInstitutionIds);
    }

    /**
     * @param  Builder<Institution>  $query
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @return Builder<Institution>
     */
    private function applyLocationScope(Builder $query, array $locationIds): Builder
    {
        $countryId = $locationIds['country_id'] ?? null;
        $stateId = $locationIds['state_id'] ?? null;
        $cityId = $locationIds['city_id'] ?? null;
        $localityId = $locationIds['locality_id'] ?? null;
        $areaIds = $locationIds['area_ids'] ?? [];

        if ($countryId === null && $stateId === null && $cityId === null && $localityId === null && ! array_filter($areaIds)) {
            return $query;
        }

        return $query->whereHas('addresses', function (Builder $addressQuery) use ($countryId, $stateId, $cityId, $localityId, $areaIds): void {
            if ($countryId !== null) {
                $addressQuery->where('country_id', $countryId);
            }

            if ($stateId !== null) {
                $addressQuery->where('state_id', $stateId);
            }

            if ($cityId !== null) {
                $addressQuery->where('city_id', $cityId);
            }

            $pairs = $localityId === null ? [] : [['role' => 'postal_locality', 'id' => $localityId]];

            foreach ($areaIds as $role => $areaId) {
                if ($areaId !== null) {
                    $pairs[] = ['role' => $role, 'id' => $areaId];
                }
            }

            DirectoryAddressAreaPredicate::apply($addressQuery, $pairs);
        });
    }

    /**
     * Hydrate the next-event card fields and upcoming occurrence count for one
     * page of institutions through the Events owner's batched read.
     *
     * @param  array<int, Institution>  $institutions
     */
    private function attachNextPublicEvents(array $institutions): void
    {
        if ($institutions === []) {
            return;
        }

        $started = hrtime(true);
        $institutionIds = collect($institutions)
            ->map(static fn (Institution $institution): string => (string) $institution->getKey())
            ->values()
            ->all();

        $facts = $this->scheduleReads->institutionDirectoryFacts(array_values($institutionIds));

        foreach ($institutions as $institution) {
            $fact = $facts[(string) $institution->getKey()] ?? ['events_count' => 0, 'next_event' => null];
            $nextEvent = $fact['next_event'];

            $institution->setAttribute('events_count', (int) $fact['events_count']);
            $institution->setAttribute('next_event_slug', $nextEvent['slug'] ?? null);
            $institution->setAttribute('next_event_title', $nextEvent['title'] ?? null);
            $institution->setAttribute('next_event_starts_at', $nextEvent['starts_at'] ?? null);
        }

        DiscoveryPerformance::directoryCardFacts('institusi', (hrtime(true) - $started) / 1_000_000, count($institutions));
    }

    /**
     * @param  list<string>  $orderedIds
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @return list<string>
     */
    private function filterSearchIdsToCurrentScope(
        array $orderedIds,
        array $locationIds,
        bool $followedOnly,
        array $followingInstitutionIds,
        bool $useDirectoryOrder = false,
        ?string $directorySeed = null,
    ): array {
        if ($orderedIds === []) {
            return [];
        }

        $scopedQuery = $this->scopedInstitutionsQuery($locationIds, $followedOnly, $followingInstitutionIds)
            ->whereIn('institutions.id', $orderedIds);

        if ($useDirectoryOrder) {
            $scopedQuery->publicDirectoryOrder($directorySeed);
        }

        $scopedIds = $scopedQuery
            ->pluck('institutions.id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all();

        if ($useDirectoryOrder) {
            return array_values($scopedIds);
        }

        $positions = array_flip($orderedIds);

        return array_values(collect($scopedIds)
            ->sortBy(static fn (string $id): int => $positions[$id] ?? PHP_INT_MAX)
            ->all());
    }

    /**
     * @param  list<string>  $orderedIds
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    private function orderedIdPaginator(
        array $orderedIds,
        array $locationIds,
        bool $followedOnly,
        array $followingInstitutionIds,
        int $page,
        array $paginationMeta,
        int $perPage,
    ): LengthAwarePaginator {
        $paginatedIds = array_slice($orderedIds, ($page - 1) * $perPage, $perPage);

        if ($paginatedIds === []) {
            return new LengthAwarePaginator(collect(), count($orderedIds), $perPage, $page, $paginationMeta);
        }

        return $this->hydrateOrderedIds(
            $paginatedIds,
            count($orderedIds),
            $page,
            $paginationMeta,
            $locationIds,
            $followedOnly,
            $followingInstitutionIds,
            $perPage,
        );
    }

    /**
     * @param  list<string>  $orderedIds
     * @param  array{country_id?: ?string, state_id?: ?string, city_id?: ?string, locality_id?: ?string, area_ids?: array<string, ?string>}  $locationIds
     * @param  list<string>  $followingInstitutionIds
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    private function hydrateOrderedIds(
        array $orderedIds,
        int $total,
        int $currentPage,
        array $paginationMeta,
        array $locationIds,
        bool $followedOnly,
        array $followingInstitutionIds,
        int $perPage,
    ): LengthAwarePaginator {
        $positions = array_flip($orderedIds);

        $institutions = $this->baseInstitutionsQuery($locationIds, $followedOnly, $followingInstitutionIds)
            ->whereIn('institutions.id', $orderedIds)
            ->get()
            ->sortBy(static fn (Institution $institution): int => $positions[(string) $institution->id] ?? PHP_INT_MAX)
            ->values();

        return new LengthAwarePaginator($institutions, $total, $perPage, $currentPage, $paginationMeta);
    }

    /**
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Institution>
     */
    private function emptyPaginator(int $page, array $paginationMeta, int $perPage): LengthAwarePaginator
    {
        return new LengthAwarePaginator(collect(), 0, $perPage, max(1, $page), $paginationMeta);
    }
}
