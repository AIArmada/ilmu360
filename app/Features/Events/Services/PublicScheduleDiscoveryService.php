<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use AIArmada\Events\Features\Venues\Models\EventLocation;
use App\Features\Discovery\Api\Data\EventDiscoveryCriteria;
use App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder;
use App\Features\Engagement\Api\EngagementSubjectType;
use App\Features\Engagement\Api\SubjectFollows;
use App\Features\Events\Api\EventScheduleFact;
use App\Features\Events\Api\EventScheduleReads;
use App\Features\Events\Api\EventSearchCache;
use App\Features\Events\Models\Event;
use App\Features\Events\Policies\PublicSchedulePolicy;
use App\Features\Events\Queries\PostgresEventDiscovery;
use App\Features\Events\Support\PublicScheduleLeaf as PublicScheduleLeafValue;
use App\Features\Events\Support\VenueAddressResolver;
use App\Platform\Search\DiscoveryPerformance;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class PublicScheduleDiscoveryService
{
    public function __construct(
        private PostgresEventDiscovery $scheduleEvents,
        private EventScheduleReads $scheduleFacts,
        private SubjectFollows $subjectFollows,
        private VenueAddressResolver $venueAddresses,
        private EventDiscoveryCriteriaBuilder $criteriaFactory,
        private EventSearchCache $eventSearchCache,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, PublicScheduleLeafValue>
     */
    public function search(
        ?string $query = null,
        array $filters = [],
        int $perPage = 12,
        string $sort = 'time',
        ?float $latitude = null,
        ?float $longitude = null,
        ?float $radiusKm = null,
    ): LengthAwarePaginator {
        $criteria = $this->criteriaFactory->fromSearch($query, $filters, $perPage, $sort, $latitude, $longitude, $radiusKm);

        $currentPage = $criteria->page;
        $cacheScopeKey = $this->scheduleCacheScopeKey($criteria, $currentPage, $criteria->perPage, $criteria->sort);
        $generationBefore = $cacheScopeKey !== null ? $this->eventSearchCache->generation(initialize: true) : null;

        if ($generationBefore === null) {
            $cacheScopeKey = null;
        }

        $selectionStarted = hrtime(true);
        $pageResult = $this->paginateSchedulePageWithOptionalCache($criteria, $currentPage, $criteria->perPage, $criteria->sort, $cacheScopeKey);
        $hydrationStarted = hrtime(true);
        $items = $this->hydrateSelectedOccurrences($pageResult['rows']);

        if ($cacheScopeKey !== null && $this->eventSearchCache->generation() !== $generationBefore) {
            $pageResult = $this->livePaginateSchedulePage($criteria, $currentPage, $criteria->perPage, $criteria->sort);
            $items = $this->hydrateSelectedOccurrences($pageResult['rows']);
        }

        DiscoveryPerformance::schedule(
            ($hydrationStarted - $selectionStarted) / 1_000_000,
            (hrtime(true) - $hydrationStarted) / 1_000_000,
            count($pageResult['rows']),
            $items->count(),
            $pageResult['total'] === 0,
        );

        return new Paginator(
            items: $items,
            total: $pageResult['total'],
            perPage: $criteria->perPage,
            currentPage: $currentPage,
            options: [
                'path' => Paginator::resolveCurrentPath(),
                'pageName' => 'page',
                'query' => request()->query(),
            ],
        );
    }

    /**
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
     */
    private function paginateSchedulePageWithOptionalCache(
        EventDiscoveryCriteria $criteria,
        int $currentPage,
        int $perPage,
        string $sort,
        ?string $cacheScopeKey,
    ): array {
        if ($cacheScopeKey === null) {
            return $this->livePaginateSchedulePage($criteria, $currentPage, $perPage, $sort);
        }

        $resolved = null;
        $resolutionFailure = null;

        try {
            $cached = $this->eventSearchCache->rememberDefaultSchedulePage(
                $cacheScopeKey,
                function () use ($criteria, $currentPage, $perPage, $sort, &$resolved, &$resolutionFailure): array {
                    try {
                        return $resolved = $this->livePaginateSchedulePage($criteria, $currentPage, $perPage, $sort);
                    } catch (Throwable $exception) {
                        $resolutionFailure = $exception;

                        throw $exception;
                    }
                },
            );

            return [
                'rows' => $cached['rows'],
                'total' => $cached['total'],
                'valid_until' => $cached['valid_until'],
            ];
        } catch (Throwable $exception) {
            if ($resolutionFailure instanceof Throwable) {
                throw $resolutionFailure;
            }

            Log::warning('Default schedule page cache failed, using uncached results', [
                'exception_type' => $exception::class,
            ]);

            return $resolved ?? $this->livePaginateSchedulePage($criteria, $currentPage, $perPage, $sort);
        }
    }

    /**
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
     */
    private function livePaginateSchedulePage(
        EventDiscoveryCriteria $criteria,
        int $currentPage,
        int $perPage,
        string $sort,
    ): array {
        return $this->scheduleFacts->paginatePublicScheduleOccurrences(
            $criteria->text,
            $criteria->filters,
            $currentPage,
            $perPage,
            $sort,
            $criteria->latitude,
            $criteria->longitude,
            $criteria->radiusKm,
        );
    }

    private function scheduleCacheScopeKey(
        EventDiscoveryCriteria $criteria,
        int $currentPage,
        int $perPage,
        string $sort,
    ): ?string {
        if (! (bool) config('discovery.cache.enabled', true) || (int) config('discovery.cache.ttls.default_schedule', 60) <= 0 || OwnerContext::resolve() instanceof Model || DB::connection()->transactionLevel() > 0) {
            return null;
        }

        if ($this->isDefaultSchedulePageQuery($criteria, $currentPage, $sort)) {
            return sprintf(
                'country:%s:per:%d',
                $criteria->countryId ?? 'global',
                $perPage,
            );
        }

        if (! in_array($sort, ['time', 'relevance', 'distance'], true)) {
            return null;
        }

        if ($criteria->text !== null && mb_strlen($criteria->text) > 200) {
            return null;
        }

        if (($criteria->latitude === null) !== ($criteria->longitude === null)) {
            return null;
        }

        $timeScopeValue = $criteria->filters['time_scope'] ?? null;
        $timeScope = is_string($timeScopeValue) && in_array($timeScopeValue, ['upcoming', 'past', 'all'], true) ? $timeScopeValue : 'upcoming';

        if ($timeScope !== 'upcoming') {
            return null;
        }

        $allowedFilters = [
            'country_id', 'state_id', 'city_id', 'area_assignments', 'venue_id', 'institution_id',
            'event_format',
            'time_scope', 'search_include_institutions', 'search_include_persons', 'search_include_references',
        ];

        foreach (array_keys($criteria->filters) as $filterKey) {
            if (! in_array($filterKey, $allowedFilters, true)) {
                return null;
            }
        }

        return 'criteria:'.hash('sha256', serialize([
            'text' => $criteria->text,
            'sort' => $sort,
            'page' => $currentPage,
            'perPage' => $perPage,
            'latitude' => $criteria->latitude,
            'longitude' => $criteria->longitude,
            'radiusKm' => $criteria->latitude !== null ? ($criteria->radiusKm ?? 15) : $criteria->radiusKm,
            'timezone' => UserDateTimeFormatter::resolveTimezone(),
            'filters' => $this->canonicalScheduleFilters($criteria->filters),
        ]));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function canonicalScheduleFilters(array $filters): array
    {
        ksort($filters);

        foreach ($filters as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            if (array_is_list($value) && array_all($value, static fn (mixed $item): bool => is_scalar($item))) {
                sort($value, SORT_STRING);
            } elseif (array_is_list($value)) {
                $filters[$key] = $value;

                continue;
            } else {
                ksort($value);
            }

            $filters[$key] = $value;
        }

        return $filters;
    }

    private function isDefaultSchedulePageQuery(
        EventDiscoveryCriteria $criteria,
        int $currentPage,
        string $sort,
    ): bool {
        if (
            $criteria->text !== null
            || $criteria->latitude !== null
            || $criteria->longitude !== null
            || $sort !== 'time'
            || $currentPage !== 1
        ) {
            return false;
        }

        $filters = $criteria->filters;
        $timeScope = $filters['time_scope'] ?? null;

        if ($timeScope !== null && $timeScope !== 'upcoming') {
            return false;
        }

        unset(
            $filters['country_id'],
            $filters['time_scope'],
            $filters['search_include_institutions'],
            $filters['search_include_persons'],
            $filters['search_include_references'],
        );

        return $filters === [];
    }

    /** @return Collection<int, PublicScheduleLeafValue> */
    public function homepageSelection(?string $accountId): Collection
    {
        try {
            $featuredRows = $this->eventSearchCache->rememberHomepageFeatured(
                fn (): array => $this->scheduleFacts->homepageFeaturedOccurrences(9),
            );
        } catch (Throwable $exception) {
            Log::warning('Homepage featured occurrences cache failed, using uncached results', [
                'exception_type' => $exception::class,
            ]);

            $featuredRows = $this->scheduleFacts->homepageFeaturedOccurrences(9)['rows'];
        }

        $selectedRows = $featuredRows;

        if ($accountId !== null && count($featuredRows) < 9) {
            $followsByType = $this->subjectFollows->followedSubjectIdsByTypes($accountId, [
                EngagementSubjectType::Person,
                EngagementSubjectType::Institution,
                EngagementSubjectType::Reference,
            ]);

            $personIds = $followsByType[EngagementSubjectType::Person->value] ?? [];
            $institutionIds = $followsByType[EngagementSubjectType::Institution->value] ?? [];
            $referenceIds = $followsByType[EngagementSubjectType::Reference->value] ?? [];

            if ($personIds !== [] || $institutionIds !== [] || $referenceIds !== []) {
                $startsBeforeUtc = UserDateTimeFormatter::parseUserDateToUtc(
                    UserDateTimeFormatter::userNow()->addDays(14)->toDateString(),
                    true,
                );

                if ($startsBeforeUtc instanceof CarbonInterface) {
                    $followedRows = $this->scheduleFacts->homepageFollowedOccurrences(
                        $personIds,
                        $institutionIds,
                        $referenceIds,
                        $startsBeforeUtc,
                        excludeOccurrenceIds: array_column($featuredRows, 'occurrence_id'),
                    );

                    if ($followedRows !== []) {
                        shuffle($followedRows);
                        $followedRows = array_slice($followedRows, 0, 9 - count($featuredRows));
                        $selectedRows = array_merge($featuredRows, $followedRows);
                    }
                }
            }
        }

        return $this->hydrateSelectedOccurrences($selectedRows);
    }

    /** @param iterable<int, EventSession> $sessions */
    public function leafFor(Event $event, EventOccurrence $occurrence, iterable $sessions = [], ?float $distanceKm = null): PublicScheduleLeafValue
    {
        $sessionModels = [];

        foreach ($sessions as $session) {
            $sessionModels[] = $session;
        }

        return new PublicScheduleLeafValue($event, $occurrence, new Collection($sessionModels), $distanceKm);
    }

    /**
     * @param  list<string>  $eventIds
     * @return Collection<int, PublicScheduleLeafValue>
     */
    public function leavesForEventIds(array $eventIds): Collection
    {
        $eventIds = array_values(array_unique($eventIds));
        $factSet = $this->scheduleFacts->scheduleFactsForEventIds($eventIds);
        $rows = collect($factSet->leaves)
            ->sort(fn (EventScheduleFact $left, EventScheduleFact $right): int => $this->compareByTime($left, $right))
            ->map(static fn (EventScheduleFact $fact): array => [
                'event_id' => $fact->eventId,
                'occurrence_id' => $fact->occurrenceId,
            ])
            ->values()
            ->all();

        return $this->hydrateSelectedOccurrences(array_values($rows), withOccurrenceReferences: true);
    }

    /** Prime scoped venue address projections; do not mutate Eloquent relations. */
    public function primeOccurrencePageVenueAddresses(Event $event): void
    {
        $this->primeVenueAddresses(new EloquentCollection([$event]));
    }

    /** @param EloquentCollection<int, Event> $events */
    private function primeVenueAddresses(EloquentCollection $events): void
    {
        /** @var Collection<int, EventLocation> $locations */
        $locations = collect();

        foreach ($events as $event) {
            if ($event->relationLoaded('primaryLocation')) {
                $primaryLocation = $event->getRelation('primaryLocation');

                if ($primaryLocation instanceof EventLocation) {
                    $locations->push($primaryLocation);
                }
            }

            if (! $event->relationLoaded('occurrences')) {
                continue;
            }

            foreach ($event->occurrences as $occurrence) {
                if ($occurrence->relationLoaded('locations')) {
                    foreach ($occurrence->locations as $location) {
                        if ($location instanceof EventLocation) {
                            $locations->push($location);
                        }
                    }
                }

                if (! $occurrence->relationLoaded('sessions')) {
                    continue;
                }

                foreach ($occurrence->sessions as $session) {
                    if (! $session->relationLoaded('locations')) {
                        continue;
                    }

                    foreach ($session->locations as $location) {
                        if ($location instanceof EventLocation) {
                            $locations->push($location);
                        }
                    }
                }
            }
        }

        $venueIds = $locations
            ->map(fn (EventLocation $location): mixed => $location->getAttribute('venue_id'))
            ->filter(fn (mixed $venueId): bool => is_string($venueId) && $venueId !== '');

        foreach ($events as $event) {
            $defaultVenueId = $event->getAttribute('default_venue_id');

            if (is_string($defaultVenueId) && $defaultVenueId !== '' && ! $event->relationLoaded('venue')) {
                $venueIds = $venueIds->push($defaultVenueId);
            }
        }

        $venueIds = $venueIds->unique()->values();

        if ($venueIds->isEmpty()) {
            return;
        }

        $this->venueAddresses->prime(array_values($venueIds->all()));
    }

    private function compareByTime(EventScheduleFact $left, EventScheduleFact $right): int
    {
        $startResult = $left->startsAt->getTimestamp()
            <=> $right->startsAt->getTimestamp();

        if ($startResult !== 0) {
            return $startResult;
        }

        $titleResult = $left->title() <=> $right->title();

        return $titleResult !== 0 ? $titleResult : $left->occurrenceId <=> $right->occurrenceId;
    }

    /**
     * Hydrate exactly the selected occurrence rows, constraining both the
     * parent ids and the occurrence ids loaded per event.
     *
     * @param  list<array{event_id: string, occurrence_id: string, distance_km?: float}>  $rows
     * @return Collection<int, PublicScheduleLeafValue>
     */
    private function hydrateSelectedOccurrences(array $rows, bool $withOccurrenceReferences = false): Collection
    {
        if ($rows === []) {
            return collect();
        }

        $eventIds = array_values(array_unique(array_map(static fn (array $row): string => $row['event_id'], $rows)));
        $occurrenceIds = array_values(array_unique(array_map(static fn (array $row): string => $row['occurrence_id'], $rows)));

        $events = $this->scheduleEvents->hydrateScheduleEvents(
            $eventIds,
            withOccurrenceReferences: $withOccurrenceReferences,
            occurrenceIds: $occurrenceIds,
        );
        $this->primeVenueAddresses($events);
        $eventsById = $events->keyBy(static fn (Event $event): string => (string) $event->getKey());
        $leaves = collect();

        foreach ($rows as $row) {
            $event = $eventsById->get($row['event_id']);

            if (! $event instanceof Event || ! $event->relationLoaded('occurrences')) {
                continue;
            }

            $occurrence = $event->occurrences->first(
                static fn (EventOccurrence $candidate): bool => (string) $candidate->getKey() === $row['occurrence_id'],
            );

            if (! $occurrence instanceof EventOccurrence || ! $occurrence->relationLoaded('sessions')) {
                continue;
            }

            $sessions = $occurrence->sessions
                ->filter(static fn (EventSession $session): bool => PublicSchedulePolicy::isMeaningfulSession($session))
                ->values();

            $leaves->push($this->leafFor($event, $occurrence, $sessions, $row['distance_km'] ?? null));
        }

        return $leaves->values();
    }
}
