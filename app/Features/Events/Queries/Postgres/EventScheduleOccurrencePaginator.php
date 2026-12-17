<?php

declare(strict_types=1);

namespace App\Features\Events\Queries\Postgres;

use AIArmada\CommerceSupport\Support\StringSimilarity;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Events\Data\EventVisibility;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventTimeExpression;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventScheduleFact;
use App\Features\Events\Api\EventScheduleFactSet;
use App\Features\Events\Api\EventScheduleTimeFact;
use App\Features\Events\Models\Builders\EventBuilder;
use App\Features\Events\Models\Event;
use App\Features\Events\Policies\PublicSchedulePolicy;
use App\Features\Events\Queries\PrimaryOccurrenceSql;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Platform\Search\DiscoveryPageBounds;
use BackedEnum;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

final readonly class EventScheduleOccurrencePaginator
{
    public function __construct(
        private EventFilterQueryBuilder $filterQueryBuilder,
        private EventScheduleHydrator $scheduleHydrator,
    ) {}

    /**
     * @param  list<string>  $eventIds
     */
    public function scheduleFactsForEventIds(array $eventIds): EventScheduleFactSet
    {
        $eventIds = array_values(array_unique($eventIds));

        if ($eventIds === []) {
            return new EventScheduleFactSet([], []);
        }

        /** @var EloquentCollection<string, Event> $eventsById */
        $eventsById = $this->scheduleHydrator->constrainCurrentPublicEventState(
            Event::query()
                ->with($this->scheduleHydrator->scheduleFactRelations())
                ->whereKey($eventIds),
        )
            ->get()
            ->keyBy(static fn (Event $event): string => (string) $event->getKey());

        $events = collect($eventIds)
            ->map(static fn (string $eventId): ?Event => $eventsById->get($eventId))
            ->filter(static fn (mixed $event): bool => $event instanceof Event)
            ->values();

        /** @var EloquentCollection<int, Event> $orderedEvents */
        $orderedEvents = new EloquentCollection($events->all());

        return $this->scheduleFactSet($orderedEvents);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
     */
    public function paginatePublicScheduleOccurrences(
        ?string $query,
        array $filters,
        int $page,
        int $perPage,
        string $sort = 'time',
        ?float $latitude = null,
        ?float $longitude = null,
        ?float $radiusKm = null,
    ): array {
        $parentFilters = $filters;

        foreach ([
            'starts_after',
            'starts_before',
            'starts_on_local_date',
            'time_scope',
            'prayer_time',
            'timing_mode',
            'starts_time_from',
            'starts_time_until',
            'has_end_time',
            'country_id',
            'state_id',
            'city_id',
            'area_assignments',
            'venue_id',
            'bbox',
            'polygon',
            'event_format',
        ] as $occurrenceTimeKey) {
            unset($parentFilters[$occurrenceTimeKey]);
        }

        $parentFilters['time_scope'] = 'all';

        $normalizedQuery = $this->filterQueryBuilder->normalizeSearchQuery($query);
        $parentEventQuery = $this->filterQueryBuilder->buildPublicEventQuery($normalizedQuery, $parentFilters, requireOccurrence: false);
        $result = $this->paginateMatchingOccurrences($parentEventQuery, $filters, $page, $perPage, $sort, $normalizedQuery, $latitude, $longitude, $radiusKm);

        if ($result['total'] > 0 || $normalizedQuery === null || mb_strlen($normalizedQuery) < 3) {
            return $result;
        }

        return $this->filterQueryBuilder->readIndexedFuzzy(
            $this->filterQueryBuilder->buildFuzzyPublicEventQuery($normalizedQuery, $parentFilters, requireOccurrence: false),
            $normalizedQuery,
            fn (EventBuilder $ranked): array => $this->paginateMatchingOccurrences(
                $ranked,
                $filters,
                $page,
                $perPage,
                $sort,
                $normalizedQuery,
                $latitude,
                $longitude,
                $radiusKm,
                fuzzy: true,
            ),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
     */
    private function paginateMatchingOccurrences(
        EventBuilder $parentEventQuery,
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        ?string $normalizedQuery,
        ?float $latitude,
        ?float $longitude,
        ?float $radiusKm,
        bool $fuzzy = false,
    ): array {
        $occurrencesTable = (new EventOccurrence)->getTable();
        $timeScope = $this->filterQueryBuilder->normalizeTimeScope($filters['time_scope'] ?? null);

        $parentEventQuery->select('events.id', 'events.title', 'events.default_venue_id', 'events.institution_id', 'events.delivery_mode');

        if ($sort === 'popular') {
            $parentEventQuery->withCount('savedBy');
        }

        $parents = $parentEventQuery->toBase();

        if (! empty($parents->joins)) {
            $parents->distinct();
        }

        $occurrenceQuery = DB::table("{$occurrencesTable} as occ")
            ->joinSub($parents, 'ev', 'ev.id', '=', 'occ.event_id')
            ->whereIn('occ.status', $this->stringValues(Event::PUBLIC_SCHEDULE_STATUSES))
            ->whereIn('occ.visibility', $this->stringValues(Event::PUBLIC_SCHEDULE_VISIBILITIES))
            ->whereNotNull('occ.starts_at')
            ->select('occ.event_id', 'occ.id as occurrence_id');

        $this->filterQueryBuilder->applyOccurrenceLocationFilters($occurrenceQuery, $filters, $latitude, $longitude, (int) ($radiusKm ?? 15));

        if ($latitude !== null && $longitude !== null && $sort === 'distance') {
            $occurrenceQuery->orderBy('distance_km');
        }

        if ($sort === 'popular') {
            $occurrenceQuery->orderByDesc('ev.saved_by_count');
        }

        $this->applyOccurrenceWindowFilters($occurrenceQuery, $filters, 'occ');
        $this->applyOccurrenceTimeExpressionFilters($occurrenceQuery, $filters);

        $titleExpression = "trim(coalesce(nullif(trim(coalesce(occ.title, '')), ''), ev.title))";
        $direction = $timeScope === 'past' ? 'desc' : 'asc';

        if ($sort === 'relevance' && $normalizedQuery !== null) {
            if ($fuzzy) {
                $occurrenceQuery->orderByRaw('strict_word_similarity(?, lower(ev.title)) desc', [StringSimilarity::normalize($normalizedQuery)]);
            } else {
                $occurrenceQuery->orderByRaw(
                    "CASE WHEN {$titleExpression} ILIKE ? THEN 0 WHEN ev.title ILIKE ? THEN 1 ELSE 2 END",
                    ["%{$normalizedQuery}%", "%{$normalizedQuery}%"],
                );
            }
        }

        $occurrenceQuery
            ->orderBy('occ.starts_at', $direction)
            ->orderByRaw("{$titleExpression} {$direction}")
            ->orderBy('occ.id', $direction);

        $perPage = max(1, $perPage);
        $page = DiscoveryPageBounds::validate($page, $perPage);

        $trackBoundary = $timeScope === 'upcoming';
        $endEpoch = 'floor(extract(epoch from coalesce(occ.ends_at, occ.starts_at)))::bigint';

        if ($trackBoundary && in_array($sort, ['time', 'distance'], true)) {
            return $this->paginateUpcomingChronological(
                $occurrenceQuery,
                $page,
                $perPage,
                $latitude !== null && $longitude !== null,
                $latitude !== null && $longitude !== null && $sort === 'distance',
            );
        }

        $pageQuery = (clone $occurrenceQuery)->forPage($page, $perPage);

        $pageQuery->selectRaw('count(*) over () as matching_total');

        if ($trackBoundary) {
            $pageQuery->selectRaw("min({$endEpoch}) over () as valid_until");
        }

        $rows = $pageQuery->get();
        $validUntil = null;

        if ($rows->isNotEmpty()) {
            $first = $rows->first();
            $total = (int) $first->matching_total;
            $validUntil = $trackBoundary && isset($first->valid_until) ? (int) $first->valid_until : null;
        } elseif ($page > 1) {
            $aggregateQuery = (clone $occurrenceQuery)->reorder()->select([]);
            $aggregateQuery->setBindings([], 'select');
            $aggregateQuery->setBindings([], 'order');
            $aggregateQuery->selectRaw('count(*) as matching_total'.($trackBoundary ? ", min({$endEpoch}) as valid_until" : ''));
            $aggregate = $aggregateQuery->first();
            $total = (int) ($aggregate->matching_total ?? 0);
            $validUntil = $trackBoundary && isset($aggregate->valid_until) ? (int) $aggregate->valid_until : null;
        } else {
            $total = 0;
        }

        return [
            'rows' => array_values($rows
                ->map(static fn (object $row): array => [
                    'event_id' => (string) $row->event_id,
                    'occurrence_id' => (string) $row->occurrence_id,
                    ...(is_numeric($row->distance_km ?? null) ? ['distance_km' => (float) $row->distance_km] : []),
                ])
                ->all()),
            'total' => $total,
            'valid_until' => $validUntil,
        ];
    }

    /**
     * @return array{rows: list<array{event_id: string, occurrence_id: string, distance_km?: float}>, total: int, valid_until: ?int}
     */
    private function paginateUpcomingChronological(
        QueryBuilder $query,
        int $page,
        int $perPage,
        bool $hasNearby,
        bool $distanceOrder,
    ): array {
        $matching = (clone $query)->reorder()
            ->addSelect('occ.starts_at as sort_start')
            ->selectRaw("trim(coalesce(nullif(trim(coalesce(occ.title, '')), ''), ev.title)) as sort_title")
            ->selectRaw('coalesce(occ.ends_at, occ.starts_at) as end_at');

        $order = ($distanceOrder ? 'distance_km asc, ' : '').'sort_start asc, sort_title asc, occurrence_id asc';
        $distance = $hasNearby ? ', selected_page.distance_km' : '';
        $sql = 'with matching as materialized ('.$matching->toSql().')'
            .', selected_page as (select * from matching order by '.$order.' limit ? offset ?)'
            .', totals as (select count(*) as matching_total, min(floor(extract(epoch from end_at))::bigint) as valid_until from matching)'
            .' select selected_page.event_id, selected_page.occurrence_id'.$distance.', totals.matching_total, totals.valid_until'
            .' from totals left join selected_page on true order by '.$order;

        $result = $matching->getConnection()->select($sql, [
            ...$matching->getBindings(),
            $perPage,
            ($page - 1) * $perPage,
        ]);

        $metadata = $result[0] ?? null;
        $rows = [];

        foreach ($result as $row) {
            if ($row->occurrence_id === null) {
                continue;
            }

            $rows[] = [
                'event_id' => (string) $row->event_id,
                'occurrence_id' => (string) $row->occurrence_id,
                ...(is_numeric($row->distance_km ?? null) ? ['distance_km' => (float) $row->distance_km] : []),
            ];
        }

        return [
            'rows' => $rows,
            'total' => (int) ($metadata->matching_total ?? 0),
            'valid_until' => isset($metadata->valid_until) ? (int) $metadata->valid_until : null,
        ];
    }

    /**
     * @param  EloquentCollection<int, Event>  $events
     */
    public function scheduleFactSet(EloquentCollection $events): EventScheduleFactSet
    {
        $eventIds = [];
        $leaves = [];

        foreach ($events as $event) {
            if (! $this->isCurrentlyPublicParentEvent($event)) {
                continue;
            }

            $eventId = (string) $event->getKey();
            $eventIds[] = $eventId;

            $eventTimeFacts = $this->scheduleTimeFacts($event->timeExpressions);

            foreach ($event->occurrences as $occurrence) {
                if (! PublicSchedulePolicy::isPublicOccurrence($occurrence)) {
                    continue;
                }

                $startsAt = $occurrence->getAttribute('starts_at');

                if (! $startsAt instanceof CarbonInterface) {
                    continue;
                }

                $endsAt = $occurrence->getAttribute('ends_at');
                $sessionIds = [];

                foreach ($occurrence->sessions as $session) {
                    if (PublicSchedulePolicy::isMeaningfulSession($session)) {
                        $sessionIds[] = (string) $session->getKey();
                    }
                }

                $leaves[] = new EventScheduleFact(
                    eventId: $eventId,
                    eventTitle: (string) $event->title,
                    eventStatus: (string) $event->status,
                    occurrenceId: (string) $occurrence->getKey(),
                    occurrenceTitle: (string) $occurrence->title,
                    startsAt: CarbonImmutable::instance($startsAt),
                    endsAt: $endsAt instanceof CarbonInterface ? CarbonImmutable::instance($endsAt) : null,
                    occurrenceTimeExpressions: $this->scheduleTimeFacts($occurrence->timeExpressions),
                    eventTimeExpressions: $eventTimeFacts,
                    sessionIds: $sessionIds,
                    isFeatured: (bool) $occurrence->is_featured,
                );
            }
        }

        return new EventScheduleFactSet($eventIds, $leaves);
    }

    /**
     * @param  Builder<*>|QueryBuilder  $query
     * @param  array<string, mixed>  $filters
     */
    private function applyOccurrenceWindowFilters(Builder|QueryBuilder $query, array $filters, string $occurrencesTable): void
    {
        $endInstant = PrimaryOccurrenceSql::forOccurrenceEnd($occurrencesTable);
        $timeScope = $this->filterQueryBuilder->normalizeTimeScope($filters['time_scope'] ?? null);
        $nowUtc = UserDateTimeFormatter::userNow()->utc();

        if ($timeScope === 'past') {
            $query->where($endInstant, '<', $nowUtc);
        } elseif ($timeScope === 'upcoming') {
            $query->where($endInstant, '>=', $nowUtc);
        }

        $startsAfter = UserDateTimeFormatter::parseUserDateToUtc($filters['starts_after'] ?? null, false);

        if ($startsAfter instanceof CarbonInterface) {
            $query->where($endInstant, '>=', $startsAfter);
        }

        $startsBefore = UserDateTimeFormatter::parseUserDateToUtc($filters['starts_before'] ?? null, true);

        if ($startsBefore instanceof CarbonInterface) {
            $query->where("{$occurrencesTable}.starts_at", '<=', $startsBefore);
        }

        $startsOnLocalDate = $filters['starts_on_local_date'] ?? null;

        if (is_string($startsOnLocalDate) && $startsOnLocalDate !== '') {
            $startsOnLocalDateStart = UserDateTimeFormatter::parseUserDateToUtc($startsOnLocalDate, false);
            $startsOnLocalDateEnd = UserDateTimeFormatter::parseUserDateToUtc($startsOnLocalDate, true);

            if ($startsOnLocalDateStart instanceof CarbonInterface && $startsOnLocalDateEnd instanceof CarbonInterface) {
                $query->whereBetween("{$occurrencesTable}.starts_at", [$startsOnLocalDateStart, $startsOnLocalDateEnd]);
            }
        }

        $hasEndTime = $this->filterQueryBuilder->normalizeBooleanFilter($filters['has_end_time'] ?? null);

        if ($hasEndTime === true) {
            $query->whereNotNull("{$occurrencesTable}.ends_at");
        } elseif ($hasEndTime === false) {
            $query->whereNull("{$occurrencesTable}.ends_at");
        }
    }

    /**
     * Filter occurrences by effective time expression (occurrence-level
     * overrides event-level) and, on pgsql, local clock-time range.
     *
     * @param  array<string, mixed>  $filters
     */
    private function applyOccurrenceTimeExpressionFilters(QueryBuilder $query, array $filters): void
    {
        $occurrencesAlias = 'occ';
        $timeExpressionsTable = (new EventTimeExpression)->getTable();
        $timingMode = $this->filterQueryBuilder->normalizeTimingModeFilter($filters['timing_mode'] ?? null);
        $prayerTimes = $this->filterQueryBuilder->normalizePrayerTimeFilters($filters['prayer_time'] ?? null);

        $whereEffectiveExpressionExists = static function (QueryBuilder $outerQuery, callable $predicate) use ($timeExpressionsTable, $occurrencesAlias): void {
            $outerQuery->where(function (QueryBuilder $scope) use ($timeExpressionsTable, $occurrencesAlias, $predicate): void {
                $scope->whereExists(function (QueryBuilder $occExp) use ($timeExpressionsTable, $occurrencesAlias, $predicate): void {
                    $occExp->selectRaw('1')
                        ->from("{$timeExpressionsTable} as ete")
                        ->whereColumn('ete.event_occurrence_id', "{$occurrencesAlias}.id");
                    $predicate($occExp);
                })->orWhere(function (QueryBuilder $fallbackScope) use ($timeExpressionsTable, $occurrencesAlias, $predicate): void {
                    $fallbackScope
                        ->whereNotExists(function (QueryBuilder $hasOccExp) use ($timeExpressionsTable, $occurrencesAlias): void {
                            $hasOccExp->selectRaw('1')
                                ->from("{$timeExpressionsTable} as ete_occ")
                                ->whereColumn('ete_occ.event_occurrence_id', "{$occurrencesAlias}.id");
                        })
                        ->whereExists(function (QueryBuilder $eventExp) use ($timeExpressionsTable, $occurrencesAlias, $predicate): void {
                            $eventExp->selectRaw('1')
                                ->from("{$timeExpressionsTable} as ete")
                                ->whereColumn('ete.event_id', "{$occurrencesAlias}.event_id")
                                ->whereNull('ete.event_occurrence_id')
                                ->whereNull('ete.event_session_id');
                            $predicate($eventExp);
                        });
                });
            });
        };

        if ($timingMode === TimingMode::PrayerRelative->value) {
            $whereEffectiveExpressionExists($query, static function (QueryBuilder $ete): void {
                $ete->where('ete.time_mode', TimingMode::PrayerRelative->value);
            });
        } elseif ($timingMode === TimingMode::Absolute->value) {
            $query->where(function (QueryBuilder $scope) use ($timeExpressionsTable, $occurrencesAlias): void {
                $scope->where(function (QueryBuilder $occScope) use ($timeExpressionsTable, $occurrencesAlias): void {
                    $occScope
                        ->whereExists(function (QueryBuilder $hasOccExp) use ($timeExpressionsTable, $occurrencesAlias): void {
                            $hasOccExp->selectRaw('1')
                                ->from("{$timeExpressionsTable} as ete_occ")
                                ->whereColumn('ete_occ.event_occurrence_id', "{$occurrencesAlias}.id");
                        })
                        ->whereNotExists(function (QueryBuilder $occPrayer) use ($timeExpressionsTable, $occurrencesAlias): void {
                            $occPrayer->selectRaw('1')
                                ->from("{$timeExpressionsTable} as ete")
                                ->whereColumn('ete.event_occurrence_id', "{$occurrencesAlias}.id")
                                ->where('ete.time_mode', TimingMode::PrayerRelative->value);
                        });
                })->orWhere(function (QueryBuilder $eventScope) use ($timeExpressionsTable, $occurrencesAlias): void {
                    $eventScope
                        ->whereNotExists(function (QueryBuilder $hasOccExp) use ($timeExpressionsTable, $occurrencesAlias): void {
                            $hasOccExp->selectRaw('1')
                                ->from("{$timeExpressionsTable} as ete_occ")
                                ->whereColumn('ete_occ.event_occurrence_id', "{$occurrencesAlias}.id");
                        })
                        ->whereNotExists(function (QueryBuilder $eventPrayer) use ($timeExpressionsTable, $occurrencesAlias): void {
                            $eventPrayer->selectRaw('1')
                                ->from("{$timeExpressionsTable} as ete")
                                ->whereColumn('ete.event_id', "{$occurrencesAlias}.event_id")
                                ->whereNull('ete.event_occurrence_id')
                                ->whereNull('ete.event_session_id')
                                ->where('ete.time_mode', TimingMode::PrayerRelative->value);
                        });
                });
            });
        }

        if ($prayerTimes !== []) {
            $whereEffectiveExpressionExists($query, static function (QueryBuilder $ete) use ($prayerTimes): void {
                $ete->where(function (QueryBuilder $inner) use ($prayerTimes): void {
                    foreach ($prayerTimes as $prayerTime) {
                        $inner->orWhere(static function (QueryBuilder $matchingPrayerQuery) use ($prayerTime): void {
                            $prayerTimeEnum = EventPrayerTime::tryFrom($prayerTime);

                            if (! $prayerTimeEnum instanceof EventPrayerTime) {
                                $needle = '%'.mb_strtolower($prayerTime).'%';

                                $matchingPrayerQuery
                                    ->whereRaw("lower(coalesce(ete.display_label, '')) like ?", [$needle])
                                    ->orWhereRaw("lower(coalesce(ete.anchor_code, '')) like ?", [$needle]);

                                return;
                            }

                            $prayerReference = $prayerTimeEnum->toPrayerReference()?->value;
                            $labelNeedle = '%'.mb_strtolower($prayerTimeEnum->getLabel()).'%';

                            if ($prayerReference === null) {
                                $matchingPrayerQuery->whereRaw("lower(coalesce(ete.display_label, '')) like ?", [$labelNeedle]);

                                return;
                            }

                            $offset = $prayerTimeEnum->getDefaultOffset();
                            $relation = $offset instanceof PrayerOffset && $offset->minutes() < 0 ? 'before' : 'after';

                            $matchingPrayerQuery
                                ->where('ete.relation', $relation)
                                ->where(static function (QueryBuilder $anchorOrLabel) use ($prayerReference, $labelNeedle): void {
                                    $anchorOrLabel
                                        ->where('ete.anchor_code', $prayerReference)
                                        ->orWhereRaw("lower(coalesce(ete.display_label, '')) like ?", [$labelNeedle]);
                                });
                        });
                    }
                });
            });
        }

        $startsTimeFrom = $this->filterQueryBuilder->normalizeTimeFilter($filters['starts_time_from'] ?? null);
        $startsTimeUntil = $this->filterQueryBuilder->normalizeTimeFilter($filters['starts_time_until'] ?? null);

        if (
            $timingMode === TimingMode::Absolute->value
            && ($startsTimeFrom !== null || $startsTimeUntil !== null)
        ) {
            $timezone = UserDateTimeFormatter::resolveTimezone();
            $localTimeExpression = "to_char(occ.starts_at AT TIME ZONE ?, 'HH24:MI')";

            if ($startsTimeFrom !== null && $startsTimeUntil !== null) {
                if ($startsTimeFrom <= $startsTimeUntil) {
                    $query
                        ->whereRaw("{$localTimeExpression} >= ?", [$timezone, $startsTimeFrom])
                        ->whereRaw("{$localTimeExpression} <= ?", [$timezone, $startsTimeUntil]);
                } else {
                    $query->where(static function (QueryBuilder $timeQuery) use ($localTimeExpression, $timezone, $startsTimeFrom, $startsTimeUntil): void {
                        $timeQuery
                            ->whereRaw("{$localTimeExpression} >= ?", [$timezone, $startsTimeFrom])
                            ->orWhereRaw("{$localTimeExpression} <= ?", [$timezone, $startsTimeUntil]);
                    });
                }
            } elseif ($startsTimeFrom !== null) {
                $query->whereRaw("{$localTimeExpression} >= ?", [$timezone, $startsTimeFrom]);
            } else {
                $query->whereRaw("{$localTimeExpression} <= ?", [$timezone, (string) $startsTimeUntil]);
            }
        }
    }

    private function isCurrentlyPublicParentEvent(Event $event): bool
    {
        $visibility = $event->visibility;

        return $event->published_at !== null
            && in_array((string) $event->status, Event::PUBLIC_STATUSES, true)
            && ($visibility instanceof BackedEnum ? $visibility->value : (string) $visibility) === EventVisibility::Public->value;
    }

    /**
     * @param  iterable<EventTimeExpression>  $expressions
     * @return list<EventScheduleTimeFact>
     */
    private function scheduleTimeFacts(iterable $expressions): array
    {
        $facts = [];

        foreach ($expressions as $expression) {
            $facts[] = new EventScheduleTimeFact(
                timeMode: (string) $expression->time_mode,
                displayLabel: (string) $expression->display_label,
                anchorCode: (string) $expression->anchor_code,
                relation: (string) $expression->relation,
            );
        }

        return $facts;
    }

    /**
     * @param  list<mixed>  $values
     * @return list<string>
     */
    private function stringValues(array $values): array
    {
        return array_map(
            static fn (mixed $value): string => $value instanceof BackedEnum ? (string) $value->value : (string) $value,
            $values,
        );
    }
}
