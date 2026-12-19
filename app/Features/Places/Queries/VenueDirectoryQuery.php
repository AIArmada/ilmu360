<?php

declare(strict_types=1);

namespace App\Features\Places\Queries;

use App\Features\Events\Api\EventScheduleReads;
use App\Features\Places\Models\Venue;
use App\Features\Places\Services\VenueSearchService;
use App\Platform\Location\DirectoryAddressAreaPredicate;
use App\Platform\Location\SpatialAddressQuery;
use App\Platform\Search\DirectoryPageQuery;
use App\Platform\Search\DiscoveryPageBounds;
use App\Platform\Search\DiscoveryPerformance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Pagination\LengthAwarePaginator;

final readonly class VenueDirectoryQuery
{
    public function __construct(
        private VenueSearchService $searchService,
        private EventScheduleReads $scheduleReads,
        private SpatialAddressQuery $spatialAddressQuery,
    ) {}

    /**
     * @param  array<string, string>  $areas
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array<string, mixed>|string|null  $bounds
     * @return LengthAwarePaginator<int, Venue>
     */
    public function paginate(
        ?string $search,
        ?string $countryId,
        ?string $stateId,
        array $areas = [],
        ?string $venueType = null,
        int $page = 1,
        array $paginationMeta = ['path' => '/', 'query' => []],
        int $perPage = 12,
        ?float $latitude = null,
        ?float $longitude = null,
        ?int $radiusKm = null,
        array|string|null $bounds = null,
        ?string $polygon = null,
    ): LengthAwarePaginator {
        $started = hrtime(true);
        $page = DiscoveryPageBounds::validate($page, $perPage);
        $normalizedSearch = $this->searchService->normalizedSearch($search ?? '');
        $parsedBounds = $this->spatialAddressQuery->parseBoundingBox($bounds);
        $normalizedPolygon = $this->spatialAddressQuery->normalizePolygonWkt($polygon);

        if ($normalizedSearch === null) {
            $query = $this->baseVenuesQuery($countryId, $stateId, $areas, $venueType, $latitude, $longitude, $radiusKm, $parsedBounds, $normalizedPolygon)
                ->orderBy('venues.name')->orderBy('venues.id');

            $paginator = $this->paginateQuery($query, $page, $paginationMeta, $perPage);
            $this->attachEventCounts($paginator->items());

            return DirectoryPageQuery::recordResult($paginator, 'tempat', $started);
        }

        $directMatches = $this->paginateDirectSearch(
            $normalizedSearch,
            $countryId,
            $stateId,
            $areas,
            $venueType,
            $page,
            $paginationMeta,
            $perPage,
            $latitude,
            $longitude,
            $radiusKm,
            $parsedBounds,
            $normalizedPolygon,
        );

        if ($directMatches->total() > 0 || mb_strlen($normalizedSearch) < 3) {
            $this->attachEventCounts($directMatches->items());

            return DirectoryPageQuery::recordResult($directMatches, 'tempat', $started);
        }

        $fuzzyMatches = $this->fuzzySearch(
            $normalizedSearch,
            $countryId,
            $stateId,
            $areas,
            $venueType,
            $page,
            $paginationMeta,
            $perPage,
            $latitude,
            $longitude,
            $radiusKm,
            $parsedBounds,
            $normalizedPolygon,
        );

        $this->attachEventCounts($fuzzyMatches->items());

        return DirectoryPageQuery::recordResult($fuzzyMatches, 'tempat', $started);
    }

    /**
     * @param  array<string, string>  $areas
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array{west: float, south: float, east: float, north: float}|null  $bounds
     * @return LengthAwarePaginator<int, Venue>
     */
    private function paginateDirectSearch(
        string $search,
        ?string $countryId,
        ?string $stateId,
        array $areas,
        ?string $venueType,
        int $page,
        array $paginationMeta,
        int $perPage,
        ?float $latitude = null,
        ?float $longitude = null,
        ?int $radiusKm = null,
        ?array $bounds = null,
        ?string $polygon = null,
    ): LengthAwarePaginator {
        $base = $this->baseVenuesQuery($countryId, $stateId, $areas, $venueType, $latitude, $longitude, $radiusKm, $bounds, $polygon);

        if ($this->isTextOnly($countryId, $stateId, $areas, $venueType, $latitude, $longitude, $radiusKm, $bounds, $polygon)) {
            $remoteIds = $this->searchService->remotePublicSearchIds($search)['ids'];

            if ($remoteIds !== null) {
                return $this->orderedRemotePaginator($remoteIds, $base, $page, $perPage, $paginationMeta);
            }
        }

        $query = $this->searchService->applyPublicSearch(clone $base, $search)
            ->orderBy('venues.name')->orderBy('venues.id');

        return DirectoryPageQuery::paginateSearch($query, $base, $page, $perPage, $paginationMeta, 'tempat', $search, $latitude === null && $longitude === null && $bounds === null && $polygon === null)
            ->appends($paginationMeta['query']);
    }

    /**
     * @param  array<string, string>  $areas
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @param  array{west: float, south: float, east: float, north: float}|null  $bounds
     * @return LengthAwarePaginator<int, Venue>
     */
    private function fuzzySearch(
        string $search,
        ?string $countryId,
        ?string $stateId,
        array $areas,
        ?string $venueType,
        int $page,
        array $paginationMeta,
        int $perPage,
        ?float $latitude = null,
        ?float $longitude = null,
        ?int $radiusKm = null,
        ?array $bounds = null,
        ?string $polygon = null,
    ): LengthAwarePaginator {
        $base = $this->baseVenuesQuery($countryId, $stateId, $areas, $venueType, $latitude, $longitude, $radiusKm, $bounds, $polygon);

        if ($this->isTextOnly($countryId, $stateId, $areas, $venueType, $latitude, $longitude, $radiusKm, $bounds, $polygon)) {
            $remoteIds = $this->searchService->remotePublicSearchIds($search, fuzzy: true)['ids'];

            if ($remoteIds !== null) {
                return $this->orderedRemotePaginator($remoteIds, $base, $page, $perPage, $paginationMeta, preserveRemoteOrder: true);
            }
        }

        $query = $this->searchService->applyPublicFuzzySearch(clone $base, $search);

        return DirectoryPageQuery::paginateSearch($query, $base, $page, $perPage, $paginationMeta, 'tempat', $search, $latitude === null && $longitude === null && $bounds === null && $polygon === null)
            ->appends($paginationMeta['query']);
    }

    /**
     * @param  array<string, string>  $areas
     * @param  array{west: float, south: float, east: float, north: float}|null  $bounds
     * @return Builder<Venue>
     */
    private function baseVenuesQuery(
        ?string $countryId,
        ?string $stateId,
        array $areas,
        ?string $venueType,
        ?float $latitude = null,
        ?float $longitude = null,
        ?int $radiusKm = null,
        ?array $bounds = null,
        ?string $polygon = null,
    ): Builder {
        return $this->scopedVenuesQuery(
            $countryId,
            $stateId,
            $areas,
            $venueType,
            $latitude,
            $longitude,
            $radiusKm,
            $bounds,
            $polygon,
            withDistanceProjection: true,
        )
            ->with([
                'addresses.areaAssignments.area',
                'media' => static function (MorphMany $relation): void {
                    $relation->whereIn('collection_name', ['main', 'cover']);
                },
            ]);
    }

    /**
     * @param  array<string, string>  $areas
     * @param  array{west: float, south: float, east: float, north: float}|null  $bounds
     * @return Builder<Venue>
     */
    private function scopedVenuesQuery(
        ?string $countryId,
        ?string $stateId,
        array $areas,
        ?string $venueType,
        ?float $latitude = null,
        ?float $longitude = null,
        ?int $radiusKm = null,
        ?array $bounds = null,
        ?string $polygon = null,
        bool $withDistanceProjection = false,
    ): Builder {
        $query = Venue::query()
            ->publiclyVisible()
            ->where('venues.status', 'verified');

        if ($venueType !== null && $venueType !== '') {
            $query->where('venue_type', $venueType);
        }

        $query = $this->applyLocationScope($query, $countryId, $stateId, $areas);

        return $this->applySpatialScope($query, $latitude, $longitude, $radiusKm, $bounds, $polygon, $withDistanceProjection);
    }

    /**
     * @param  Builder<Venue>  $query
     * @param  array{west: float, south: float, east: float, north: float}|null  $bounds
     * @return Builder<Venue>
     */
    private function applySpatialScope(
        Builder $query,
        ?float $latitude,
        ?float $longitude,
        ?int $radiusKm,
        ?array $bounds,
        ?string $polygon,
        bool $withDistanceProjection,
    ): Builder {
        $morphType = (new Venue)->getMorphClass();

        $columns = $withDistanceProjection ? ['venues.id', 'venues.parent_venue_id', 'venues.name', 'venues.slug', 'venues.venue_type', 'venues.status', 'venues.visibility', 'venues.verified_at', 'venues.verified_by'] : ['venues.id'];

        if ($withDistanceProjection) {
            $query->select($columns);
        }

        if ($bounds !== null) {
            $this->spatialAddressQuery->applyPrimaryAddressWithinBounds(
                $query,
                'venues',
                'id',
                $morphType,
                $bounds['west'],
                $bounds['south'],
                $bounds['east'],
                $bounds['north'],
            );
        }

        if ($polygon !== null) {
            $this->spatialAddressQuery->applyPrimaryAddressWithinPolygon(
                $query,
                'venues',
                'id',
                $morphType,
                $polygon,
            );
        }

        if ($latitude !== null && $longitude !== null) {
            if ($radiusKm !== null) {
                $this->spatialAddressQuery->applyPrimaryAddressNearby(
                    $query,
                    'venues',
                    'id',
                    $morphType,
                    $latitude,
                    $longitude,
                    $radiusKm,
                    'venue_spatial',
                    $columns,
                );

                if (! $withDistanceProjection) {
                    $query->reorder();
                }
            } elseif ($withDistanceProjection) {
                $this->spatialAddressQuery->selectPrimaryAddressDistance(
                    $query,
                    'venues',
                    'id',
                    $morphType,
                    $latitude,
                    $longitude,
                    'venue_distance',
                    $columns,
                );
            }
        }

        return $query;
    }

    /**
     * @param  Builder<Venue>  $query
     * @param  array<string, string>  $areas
     * @return Builder<Venue>
     */
    private function applyLocationScope(
        Builder $query,
        ?string $countryId,
        ?string $stateId,
        array $areas,
    ): Builder {
        if ($countryId === null && $stateId === null && $areas === []) {
            return $query;
        }

        return $query->whereHas('addresses', static function (Builder $addressQuery) use ($countryId, $stateId, $areas): void {
            if ($countryId !== null) {
                $addressQuery->where('country_id', $countryId);
            }

            if ($stateId !== null) {
                $addressQuery->where('state_id', $stateId);
            }

            $pairs = [];

            foreach ($areas as $role => $areaId) {
                $pairs[] = ['role' => $role, 'id' => $areaId];
            }

            DirectoryAddressAreaPredicate::apply($addressQuery, $pairs);
        });
    }

    /**
     * @param  Builder<Venue>  $query
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Venue>
     */
    private function paginateQuery(
        Builder $query,
        int $page,
        array $paginationMeta,
        int $perPage,
    ): LengthAwarePaginator {
        return DirectoryPageQuery::paginate($query, $page, $perPage, $paginationMeta, 'tempat')
            ->appends($paginationMeta['query']);
    }

    /**
     * @param  array<string, string>  $areas
     * @param  array{west: float, south: float, east: float, north: float}|null  $bounds
     */
    private function isTextOnly(
        ?string $countryId,
        ?string $stateId,
        array $areas,
        ?string $venueType,
        ?float $latitude,
        ?float $longitude,
        ?int $radiusKm,
        ?array $bounds,
        ?string $polygon,
    ): bool {
        return $countryId === null && $stateId === null && $areas === []
            && ($venueType === null || $venueType === '')
            && $latitude === null && $longitude === null && $radiusKm === null
            && $bounds === null && ($polygon === null || $polygon === '');
    }

    /**
     * @param  list<string>  $ids
     * @param  Builder<Venue>  $base
     * @param  array{path: string, query: array<string, mixed>}  $paginationMeta
     * @return LengthAwarePaginator<int, Venue>
     */
    private function orderedRemotePaginator(
        array $ids,
        Builder $base,
        int $page,
        int $perPage,
        array $paginationMeta,
        bool $preserveRemoteOrder = false,
    ): LengthAwarePaginator {
        $eligibleQuery = (clone $base)->withoutEagerLoads()->select('venues.id')->whereIn('venues.id', $ids);

        $orderedIds = $preserveRemoteOrder
            ? array_values(array_intersect($ids, $eligibleQuery->pluck('venues.id')->map(static fn (mixed $id): string => (string) $id)->all()))
            : $eligibleQuery->orderBy('venues.name')->orderBy('venues.id')->pluck('venues.id')
                ->map(static fn (mixed $id): string => (string) $id)->values()->all();

        $total = count($orderedIds);
        $pageIds = array_slice($orderedIds, ($page - 1) * $perPage, $perPage);
        $positions = array_flip($pageIds);

        $items = $pageIds === []
            ? new \Illuminate\Database\Eloquent\Collection
            : (clone $base)->whereIn('venues.id', $pageIds)->get()
                ->sortBy(static fn (Venue $venue): int => $positions[(string) $venue->getKey()] ?? PHP_INT_MAX)->values();

        return new LengthAwarePaginator($items, $total, $perPage, $page, $paginationMeta)
            ->appends($paginationMeta['query']);
    }

    /**
     * @param  array<int, Venue>  $venues
     */
    private function attachEventCounts(array $venues): void
    {
        if ($venues === []) {
            return;
        }

        $started = hrtime(true);
        $venueIds = array_values(array_map(
            static fn (Venue $venue): string => (string) $venue->getKey(),
            $venues,
        ));

        $counts = $this->scheduleReads->venueEventCounts($venueIds);

        foreach ($venues as $venue) {
            $venue->setAttribute('events_count', $counts[(string) $venue->getKey()] ?? 0);
        }

        DiscoveryPerformance::directoryCardFacts('tempat', (hrtime(true) - $started) / 1_000_000, count($venues));
    }
}
