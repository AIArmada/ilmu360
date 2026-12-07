<?php

declare(strict_types=1);

namespace App\Features\Discovery\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Discovery\Api\Data\EventDiscoveryCriteria;
use App\Features\Discovery\Api\Data\EventListData;
use App\Features\Discovery\Api\Data\EventSearchHitIds;
use App\Features\Discovery\Api\Data\EventSearchPage;
use App\Features\Discovery\Api\Data\EventSearchSelection;
use App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder;
use App\Features\Discovery\Api\EventSearchReader;
use App\Features\Events\Api\Data\EventDiscoveryHit;
use App\Features\Events\Api\Data\EventDiscoveryPage;
use App\Features\Events\Api\EventCards;
use App\Features\Events\Api\EventDiscoveryReader;
use App\Features\Events\Api\EventDiscoveryReaders;
use App\Features\Events\Api\EventSearchCache;
use App\Shared\Contracts\SearchEngineResolver;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

class EventSearchService implements EventSearchReader
{
    public function __construct(
        private readonly SearchEngineResolver $engineResolver,
        private readonly EventSearchCache $eventSearchCache,
        private readonly EventDiscoveryReaders $readers,
        private readonly EventCards $eventCards,
        private readonly EventDiscoveryCriteriaBuilder $criteriaFactory,
    ) {}

    /**
     * Search events using Typesense if available, otherwise fallback to database.
     *
     * @param  array<string, mixed>  $filters
     */
    public function search(
        ?string $query = null,
        array $filters = [],
        int $perPage = 20,
        string $sort = 'time'
    ): EventSearchPage {
        return $this->toPage($this->selectPage($query, $filters, $perPage, $sort));
    }

    /** @param array<string, mixed> $filters */
    public function selectPage(
        ?string $query = null,
        array $filters = [],
        int $perPage = 20,
        string $sort = 'time',
        ?float $lat = null,
        ?float $lng = null,
        ?int $radiusKm = null,
        ?int $page = null,
    ): EventSearchSelection {
        $criteria = $this->criteriaFactory->fromSearch($query, $filters, $perPage, $sort, $lat, $lng, $radiusKm, $page);

        if ($this->usesDefaultSearchCache($criteria)) {
            return $this->cachedDefaultSearch($criteria);
        }

        if ($lat !== null && $lng !== null) {
            $page = $this->normalizeSearchQuery($criteria->text) === null
                ? $this->dispatchDiscoveryReader(
                    $criteria,
                    static fn (EventDiscoveryReader $reader): EventDiscoveryPage => $reader->nearby($criteria),
                    'Typesense geo search failed',
                )
                : $this->dispatchDiscoveryReader(
                    $criteria,
                    static fn (EventDiscoveryReader $reader): EventDiscoveryPage => $reader->nearbyWithQuery($criteria),
                    'Typesense geo query search failed',
                );

            return $this->selection($page);
        }

        return $this->selection($this->performSearch($criteria));
    }

    /**
     * Search event IDs without hydrating event cards.
     *
     * @param  array<string, mixed>  $filters
     */
    public function searchIds(
        ?string $query = null,
        array $filters = [],
        int $perPage = 20,
        string $sort = 'time',
        ?int $page = null,
    ): EventSearchHitIds {
        $criteria = $this->criteriaFactory->fromSearch($query, $filters, $perPage, $sort, page: $page);

        return $this->dispatchDiscoveryReader(
            $criteria,
            static fn (EventDiscoveryReader $reader): EventSearchHitIds => $reader->searchIds($criteria),
            'Typesense ID search failed, falling back to database',
        );
    }

    protected function performSearch(EventDiscoveryCriteria $criteria): EventDiscoveryPage
    {
        return $this->dispatchDiscoveryReader(
            $criteria,
            static fn (EventDiscoveryReader $reader): EventDiscoveryPage => $reader->search($criteria),
            'Typesense search failed, falling back to database',
        );
    }

    private function usesDefaultSearchCache(EventDiscoveryCriteria $criteria): bool
    {
        if (
            OwnerContext::resolve() instanceof \Illuminate\Database\Eloquent\Model
            || $criteria->text !== null
            || $criteria->latitude !== null
            || $criteria->longitude !== null
            || $criteria->perPage < 1
            || $criteria->sort !== 'time'
            || $criteria->page !== 1
        ) {
            return false;
        }

        $filters = $criteria->filters;
        $timeScope = $filters['time_scope'] ?? null;

        if ($timeScope !== null && $timeScope !== 'upcoming') {
            return false;
        }

        unset($filters['country_id'], $filters['time_scope']);

        return $filters === [];
    }

    private function cachedDefaultSearch(EventDiscoveryCriteria $criteria): EventSearchSelection
    {
        $scopeKey = sprintf(
            'country:%s:per:%d',
            $criteria->countryId ?? 'global',
            $criteria->perPage,
        );

        try {
            $payload = $this->eventSearchCache->rememberDefaultSearch($scopeKey, function () use ($criteria): array {
                $paginator = $this->performSearch($criteria);

                return [
                    'ids' => array_map(static fn (EventDiscoveryHit $hit): string => $hit->id, $paginator->items),
                    'total' => $paginator->total,
                ];
            });
        } catch (Throwable $exception) {
            Log::warning('Default event search cache failed, using uncached results', [
                'exception_type' => $exception::class,
            ]);

            return $this->selection($this->performSearch($criteria));
        }

        return $this->cachedPage($payload->ids, $payload->total, $criteria->perPage);
    }

    /**
     * @param  list<string>  $eventIds
     */
    private function cachedPage(array $eventIds, int $total, int $perPage): EventSearchSelection
    {
        $lastPage = max(1, (int) ceil($total / max($perPage, 1)));

        return new EventSearchSelection(
            eventIds: $eventIds,
            distances: [],
            total: $total,
            perPage: $perPage,
            currentPage: 1,
            lastPage: $lastPage,
            from: $eventIds !== [] ? 1 : null,
            to: $eventIds !== [] ? count($eventIds) : null,
            hasMorePages: $lastPage > 1,
        );
    }

    private function selection(EventDiscoveryPage $page): EventSearchSelection
    {
        $distances = [];

        foreach ($page->items as $hit) {
            if ($hit->distanceKm !== null) {
                $distances[$hit->id] = round($hit->distanceKm, 3);
            }
        }

        return new EventSearchSelection(
            eventIds: array_map(static fn (EventDiscoveryHit $hit): string => $hit->id, $page->items),
            distances: $distances,
            total: $page->total,
            perPage: $page->perPage,
            currentPage: $page->currentPage,
            lastPage: $page->lastPage,
            from: $page->from,
            to: $page->to,
            hasMorePages: $page->hasMorePages,
        );
    }

    private function toPage(EventSearchSelection $page): EventSearchPage
    {
        $items = array_values(array_map(
            EventListData::fromArray(...),
            $this->eventCards->forIds($page->eventIds),
        ));
        $ids = array_map(static fn (EventListData $item): string => $item->id, $items);
        $from = $items !== [] ? $page->from : null;

        return new EventSearchPage(
            items: $items,
            distances: array_intersect_key($page->distances, array_flip($ids)),
            total: $page->total,
            perPage: $page->perPage,
            currentPage: $page->currentPage,
            lastPage: $page->lastPage,
            from: $from,
            to: $from !== null ? $from + count($items) - 1 : null,
            hasMorePages: $page->hasMorePages,
        );
    }

    /**
     * Geo search for "near me" functionality.
     *
     * @param  array<string, mixed>  $filters
     */
    public function searchNearby(
        float $lat,
        float $lng,
        int $radiusKm = 50,
        array $filters = [],
        int $perPage = 20
    ): EventSearchPage {
        return $this->toPage($this->selectPage(null, $filters, $perPage, 'distance', $lat, $lng, $radiusKm));
    }

    /**
     * Geo search returning IDs and distances without hydrating event cards.
     *
     * @param  array<string, mixed>  $filters
     */
    public function searchNearbyIds(
        float $lat,
        float $lng,
        int $radiusKm = 50,
        array $filters = [],
        int $perPage = 20,
        ?string $query = null,
        ?int $page = null,
    ): EventSearchHitIds {
        $criteria = $this->criteriaFactory->fromSearch($query, $filters, $perPage, 'distance', $lat, $lng, $radiusKm, $page);
        $normalizedQuery = $this->normalizeSearchQuery($criteria->text);

        if ($normalizedQuery === null) {
            return $this->dispatchDiscoveryReader(
                $criteria,
                static fn (EventDiscoveryReader $reader): EventSearchHitIds => $reader->nearbyIds($criteria),
                'Typesense geo ID search failed',
            );
        }

        return $this->dispatchDiscoveryReader(
            $criteria,
            static fn (EventDiscoveryReader $reader): EventSearchHitIds => $reader->nearbyWithQueryIds($criteria),
            'Typesense geo query ID search failed',
        );
    }

    /**
     * Geo search constrained by a text query.
     *
     * @param  array<string, mixed>  $filters
     */
    public function searchNearbyWithQuery(
        ?string $query,
        float $lat,
        float $lng,
        int $radiusKm = 50,
        array $filters = [],
        int $perPage = 20
    ): EventSearchPage {
        return $this->toPage($this->selectPage($query, $filters, $perPage, 'distance', $lat, $lng, $radiusKm));
    }

    /**
     * @template TResult
     *
     * @param  Closure(EventDiscoveryReader): TResult  $callback
     * @return TResult
     */
    private function dispatchDiscoveryReader(EventDiscoveryCriteria $criteria, Closure $callback, string $failureMessage): mixed
    {
        if ($criteria->requiresDatabaseFiltering || OwnerContext::resolve() instanceof \Illuminate\Database\Eloquent\Model) {
            return $callback($this->readers->database());
        }

        if ($this->engineResolver->usesTypesense() && $this->engineResolver->isRemoteEngineAvailable()) {
            try {
                return $callback($this->readers->typesense());
            } catch (\Exception $e) {
                Log::warning($failureMessage, ['exception_type' => $e::class]);
            }
        }

        return $callback($this->readers->database());
    }

    private function normalizeSearchQuery(?string $query): ?string
    {
        if (! is_string($query)) {
            return null;
        }

        $normalizedQuery = trim($query);

        return $normalizedQuery === '' ? null : $normalizedQuery;
    }
}
