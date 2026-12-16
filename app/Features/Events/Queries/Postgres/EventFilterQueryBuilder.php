<?php

declare(strict_types=1);

namespace App\Features\Events\Queries\Postgres;

use AIArmada\Addressing\Data\AddressLocationData;
use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\CommerceSupport\Support\StringSimilarity;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Events\Data\EventFormat;
use AIArmada\Events\Features\Catalog\Models\EventOccurrence;
use AIArmada\Events\Features\Catalog\Models\EventSession;
use App\Features\Discovery\Api\Data\EventDiscoveryCriteria;
use App\Features\Discovery\Api\Data\EventSearchHitIds;
use App\Features\Events\Api\Data\EventDiscoveryPage;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Events\Models\Builders\EventBuilder;
use App\Features\Events\Models\Event;
use App\Features\Events\Queries\EventDiscoveryFilterSet;
use App\Features\Events\Queries\EventDiscoveryPageProjector;
use App\Features\Events\Queries\FuzzyEventMatcher;
use App\Features\Events\Queries\PrimaryLocationSql;
use App\Features\Events\Queries\PrimaryOccurrenceSql;
use App\Features\Events\Queries\PublicEventQuery;
use App\Features\Events\Queries\PublicReferenceConstraint;
use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Places\Api\PlaceCatalog;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Features\Prayer\Api\PrayerReference;
use App\Features\References\Api\ReferenceQueries;
use App\Platform\Location\SpatialAddressQuery;
use App\Platform\Search\PublicSearchIdPredicate;
use App\Shared\Discovery\PublicSearchIdsSql;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;
use Throwable;

final readonly class EventFilterQueryBuilder
{
    public function __construct(
        private FuzzyEventMatcher $fuzzyMatcher,
        private EventDiscoveryFilterSet $filterSet,
        private PersonLookup $personLookup,
        private InstitutionLookup $institutionLookup,
        private PlaceCatalog $placeCatalog,
        private EventCategoryCatalog $categoryCatalog,
        private ReferenceQueries $referenceQueries,
        private PublicReferenceConstraint $publicReferenceConstraint,
        private SpatialAddressQuery $spatialAddressQuery,
    ) {}

    public function search(EventDiscoveryCriteria $criteria): EventDiscoveryPage
    {
        $query = $this->normalizeSearchQuery($criteria->text);
        $filters = $criteria->filters;
        $perPage = $criteria->perPage;
        $sort = $criteria->sort;
        $timeScope = $this->normalizeTimeScope($filters['time_scope'] ?? null);

        if ($query === null) {
            $queryBuilder = $this->buildDatabaseQuery(null, $filters);

            $this->applyDatabaseOrdering($queryBuilder, $sort, null, $timeScope);

            return EventDiscoveryPageProjector::fromPaginator($queryBuilder->paginate($perPage, page: $criteria->page));
        }

        $directQuery = $this->buildDatabaseQuery(null, $filters);
        $this->applyDirectSearch(
            $directQuery,
            $query,
            (bool) ($filters['search_include_institutions'] ?? true),
            (bool) ($filters['search_include_persons'] ?? true),
            (bool) ($filters['search_include_references'] ?? true),
        );
        $this->applyDatabaseOrdering($directQuery, $sort, $query, $timeScope);

        $directMatches = $directQuery->paginate($perPage, page: $criteria->page);

        if ($directMatches->total() > 0 || mb_strlen($query) < 3) {
            return EventDiscoveryPageProjector::fromPaginator($directMatches);
        }

        return $this->readIndexedFuzzy(
            $this->rankedFuzzyQuery($query, $filters, $sort),
            $query,
            static fn (EventBuilder $ranked): EventDiscoveryPage => EventDiscoveryPageProjector::fromPaginator($ranked->paginate($perPage, page: $criteria->page)),
        );
    }

    public function searchIds(EventDiscoveryCriteria $criteria): EventSearchHitIds
    {
        $query = $this->normalizeSearchQuery($criteria->text);
        $filters = $criteria->filters;
        $perPage = $criteria->perPage;
        $sort = $criteria->sort;
        $timeScope = $this->normalizeTimeScope($filters['time_scope'] ?? null);

        if ($query === null) {
            $queryBuilder = $this->buildDatabaseQuery(null, $filters);
            $this->applyDatabaseOrdering($queryBuilder, $sort, null, $timeScope);

            return $this->hitIdsFromPaginator($queryBuilder->paginate($perPage, ['events.id'], 'page', $criteria->page));
        }

        $directQuery = $this->buildDatabaseQuery(null, $filters);
        $this->applyDirectSearch(
            $directQuery,
            $query,
            (bool) ($filters['search_include_institutions'] ?? true),
            (bool) ($filters['search_include_persons'] ?? true),
            (bool) ($filters['search_include_references'] ?? true),
        );
        $this->applyDatabaseOrdering($directQuery, $sort, $query, $timeScope);

        $directMatches = $directQuery->paginate($perPage, ['events.id'], 'page', $criteria->page);

        if ($directMatches->total() > 0 || mb_strlen($query) < 3) {
            return $this->hitIdsFromPaginator($directMatches);
        }

        return $this->readIndexedFuzzy(
            $this->rankedFuzzyQuery($query, $filters, $sort),
            $query,
            fn (EventBuilder $ranked): EventSearchHitIds => $this->hitIdsFromPaginator($ranked->paginate($perPage, ['events.id'], 'page', $criteria->page)),
        );
    }

    public function nearby(EventDiscoveryCriteria $criteria): EventDiscoveryPage
    {
        return EventDiscoveryPageProjector::fromPaginator($this->searchNearbyWithDatabase(
            $criteria->latitude ?? 0.0,
            $criteria->longitude ?? 0.0,
            (int) ($criteria->radiusKm ?? 0.0),
            $criteria->filters,
            $criteria->perPage,
            $criteria->page,
        ));
    }

    public function nearbyIds(EventDiscoveryCriteria $criteria): EventSearchHitIds
    {
        $eventsTable = (new Event)->getTable();

        return $this->hitIdsFromPaginator($this->paginateNearby(
            $this->buildDatabaseQuery(null, $criteria->filters),
            $criteria->latitude ?? 0.0,
            $criteria->longitude ?? 0.0,
            (int) ($criteria->radiusKm ?? 0.0),
            $criteria->perPage,
            ["{$eventsTable}.id"],
            $criteria->page,
            $this->normalizeTimeScope($criteria->filters['time_scope'] ?? null),
        ));
    }

    public function nearbyWithQuery(EventDiscoveryCriteria $criteria): EventDiscoveryPage
    {
        return EventDiscoveryPageProjector::fromPaginator($this->searchNearbyWithDatabaseQuery(
            $criteria->text ?? '',
            $criteria->latitude ?? 0.0,
            $criteria->longitude ?? 0.0,
            (int) ($criteria->radiusKm ?? 0.0),
            $criteria->filters,
            $criteria->perPage,
            $criteria->page,
        ));
    }

    public function nearbyWithQueryIds(EventDiscoveryCriteria $criteria): EventSearchHitIds
    {
        $eventsTable = (new Event)->getTable();
        $queryBuilder = $this->buildDatabaseQuery(null, $criteria->filters);
        $this->applyDirectSearch(
            $queryBuilder,
            $criteria->text ?? '',
            (bool) ($criteria->filters['search_include_institutions'] ?? true),
            (bool) ($criteria->filters['search_include_persons'] ?? true),
            (bool) ($criteria->filters['search_include_references'] ?? true),
        );

        return $this->hitIdsFromPaginator($this->paginateNearby(
            $queryBuilder,
            $criteria->latitude ?? 0.0,
            $criteria->longitude ?? 0.0,
            (int) ($criteria->radiusKm ?? 0.0),
            $criteria->perPage,
            ["{$eventsTable}.id"],
            $criteria->page,
            $this->normalizeTimeScope($criteria->filters['time_scope'] ?? null),
        ));
    }

    /**
     * Build the public parent-event query used by schedule-unit discovery.
     *
     * The caller can remove parent-projected time filters before hydration and
     * apply them to the effective occurrence/session timestamp instead.
     *
     * @param  array<string, mixed>  $filters
     */
    public function buildPublicEventQuery(?string $query, array $filters, bool $requireOccurrence = true): EventBuilder
    {
        return $this->buildDatabaseQuery($this->normalizeSearchQuery($query), $filters, $requireOccurrence);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function buildDatabaseQuery(?string $query, array $filters, bool $requireOccurrence = true): EventBuilder
    {
        $timeScope = $this->normalizeTimeScope($filters['time_scope'] ?? null);

        $queryBuilder = Event::query();
        $table = $queryBuilder->getModel()->getTable();
        $startsAtColumn = PrimaryOccurrenceSql::forColumn('starts_at', $table, publicOnly: true);
        $endsAtColumn = PrimaryOccurrenceSql::forColumn('ends_at', $table, publicOnly: true);
        $endInstantColumn = PrimaryOccurrenceSql::forCoalescedEnd($table, publicOnly: true);

        PublicEventQuery::constrain($queryBuilder, $requireOccurrence);

        if (array_key_exists('matching_event_id', $filters)) {
            $queryBuilder->whereKey($this->uuidFilterValues($filters['matching_event_id']));
        }

        $startsAfter = $this->startsAfterDateTime($filters, $timeScope);

        if ($startsAfter instanceof CarbonInterface) {
            $queryBuilder->where($endInstantColumn, '>=', $startsAfter);
        }

        $startsBefore = $this->startsBeforeDateTime($filters);

        if ($startsBefore instanceof CarbonInterface) {
            $queryBuilder->where($startsAtColumn, '<=', $startsBefore);
        } elseif ($timeScope === 'past') {
            $queryBuilder->where($endInstantColumn, '<', now());
        }

        $startsOnLocalDateRange = $this->startsOnLocalDateRange($filters);

        if ($startsOnLocalDateRange !== null) {
            [$startsOnLocalDateStart, $startsOnLocalDateEnd] = $startsOnLocalDateRange;

            $queryBuilder->whereBetween($startsAtColumn, [$startsOnLocalDateStart, $startsOnLocalDateEnd]);
        }

        if (filled($query)) {
            $this->applyDirectSearch(
                $queryBuilder,
                $query,
                (bool) ($filters['search_include_institutions'] ?? true),
                (bool) ($filters['search_include_persons'] ?? true),
                (bool) ($filters['search_include_references'] ?? true),
            );
        }

        $this->applyLocationAddressFilter($queryBuilder, $this->filterSet->location($filters));

        $bbox = $this->spatialAddressQuery->parseBoundingBox($filters['bbox'] ?? null);

        if ($bbox !== null) {
            [$effectiveVenue, $venueExists, $venueMorphType, $institutionMorphType] = $this->eventSpatialOwnerContext($table);

            $this->spatialAddressQuery->applyEventWithinBounds(
                $queryBuilder,
                $bbox['west'],
                $bbox['south'],
                $bbox['east'],
                $bbox['north'],
                $table,
                $effectiveVenue,
                $venueExists,
                $venueMorphType,
                $institutionMorphType,
            );
        }

        $polygon = $this->spatialAddressQuery->normalizePolygonWkt($filters['polygon'] ?? null);

        if ($polygon !== null) {
            [$effectiveVenue, $venueExists, $venueMorphType, $institutionMorphType] = $this->eventSpatialOwnerContext($table);

            $this->spatialAddressQuery->applyEventWithinPolygon(
                $queryBuilder,
                $polygon,
                $table,
                $effectiveVenue,
                $venueExists,
                $venueMorphType,
                $institutionMorphType,
            );
        }

        $languageCodes = $this->normalizeArrayFilter($filters['language_codes'] ?? null);

        if ($languageCodes !== []) {
            $eventTable = $queryBuilder->getModel()->getTable();
            $languageTable = (new \AIArmada\Events\Features\Catalog\Models\EventLanguage)->getTable();

            $queryBuilder->whereExists(function ($languageQuery) use ($eventTable, $languageCodes, $languageTable): void {
                $languageQuery
                    ->selectRaw('1')
                    ->from("{$languageTable} as event_language_filters")
                    ->whereColumn('event_language_filters.event_id', "{$eventTable}.id")
                    ->whereIn('event_language_filters.language_code', $languageCodes);
            });
        }

        $rawCategoryIds = $this->uuidFilterValues($filters['event_category_ids'] ?? null);
        $categoryIds = $rawCategoryIds !== [] ? $this->categoryCatalog->descendantIds($rawCategoryIds) : [];

        if ($categoryIds !== []) {
            $queryBuilder->whereHas('classifications', function (Builder $classificationQuery) use ($categoryIds): void {
                $classificationQuery
                    ->whereIn('event_term_id', $categoryIds)
                    ->where('taxonomy_code', EventCategoryCatalog::TAXONOMY_CODE);
            });
        }

        $eventFormats = $this->normalizeArrayFilter($filters['event_format'] ?? null);

        if ($eventFormats !== []) {
            $queryBuilder->whereIn('delivery_mode', $eventFormats);
        }

        if (! empty($filters['gender'])) {
            $queryBuilder->whereHas('audiences', function (Builder $genderQuery) use ($filters): void {
                $genderQuery
                    ->where('audience_type', 'gender')
                    ->where('value', $filters['gender']);
            });
        }

        $ageGroups = $this->normalizeArrayFilter($filters['age_group'] ?? null);

        if ($ageGroups !== []) {
            $queryBuilder->whereHas('audiences', function (Builder $ageGroupQuery) use ($ageGroups): void {
                $ageGroupQuery
                    ->where('audience_type', 'age_group')
                    ->whereIn('value', $ageGroups);
            });
        }

        $childrenAllowed = $this->normalizeBooleanFilter($filters['children_allowed'] ?? null);

        if ($childrenAllowed !== null) {
            $queryBuilder->whereHas('audienceProfiles', fn (Builder $q) => $q->where('is_child_friendly', $childrenAllowed));
        }

        $isMuslimOnly = $this->normalizeBooleanFilter($filters['is_muslim_only'] ?? null);

        if ($isMuslimOnly !== null) {
            if ($isMuslimOnly) {
                $queryBuilder->whereHas('audiences', fn (Builder $q) => $q->where('audience_type', 'religion')->where('value', 'muslim_only'));
            } else {
                $queryBuilder->whereDoesntHave('audiences', fn (Builder $q) => $q->where('audience_type', 'religion'));
            }
        }

        if (! empty($filters['institution_id'])) {
            $queryBuilder->where('institution_id', $filters['institution_id']);
        }

        $savedEventIds = $this->uuidFilterValues($filters['saved_event_ids'] ?? null);

        if ($savedEventIds !== []) {
            $queryBuilder->whereIn('events.id', $savedEventIds);
        }

        $goingEventIds = $this->uuidFilterValues($filters['going_event_ids'] ?? null);

        if ($goingEventIds !== []) {
            $queryBuilder->whereIn('events.id', $goingEventIds);
        }

        if (! empty($filters['venue_id'])) {
            $venueId = $filters['venue_id'];

            $queryBuilder->where(function (Builder $venueFilterQuery) use ($venueId): void {
                // An explicit default marker always wins: the package
                // branch only applies when no default is set, mirroring
                // the resolver and the geographic address filter. A
                // missing (orphan) default marker is still explicit, so
                // it suppresses the package branch too.
                $venueFilterQuery
                    ->where('default_venue_id', $venueId)
                    ->orWhere(function (Builder $packageVenueQuery) use ($venueId): void {
                        $packageVenueQuery
                            ->whereNull('events.default_venue_id')
                            ->whereHas('locations', function (Builder $locationQuery) use ($venueId): void {
                                PrimaryLocationSql::constrainToSelected($locationQuery->getQuery());
                                $locationQuery->where('venue_id', $venueId);
                            });
                    });
            });
        }

        $personIds = $this->uuidFilterValues($filters['person_ids'] ?? null);

        if ($personIds !== []) {
            $queryBuilder->whereHas('keyPeople', function (Builder $keyPersonQuery) use ($personIds): void {
                $this->constrainPublicKeyPeople($keyPersonQuery);
                $keyPersonQuery
                    ->where('role_code', EventKeyPersonRole::Speaker->value)
                    ->where('involveable_type', 'person')
                    ->whereIn('involveable_id', $personIds);
            });
        }

        $keyPersonRoles = $this->normalizeKeyPersonRoles($filters['key_person_roles'] ?? null);

        if ($keyPersonRoles !== []) {
            $queryBuilder->whereHas('keyPeople', function (Builder $keyPersonQuery) use ($keyPersonRoles): void {
                $this->constrainPublicKeyPeople($keyPersonQuery);
                $keyPersonQuery->whereIn('role_code', $keyPersonRoles);
            });
        }

        foreach ([
            'person_in_charge_ids' => EventKeyPersonRole::PersonInCharge,
            'moderator_ids' => EventKeyPersonRole::Moderator,
            'imam_ids' => EventKeyPersonRole::Imam,
            'khatib_ids' => EventKeyPersonRole::Khatib,
            'bilal_ids' => EventKeyPersonRole::Bilal,
        ] as $filterKey => $role) {
            $roleSpecificIds = $this->uuidFilterValues($filters[$filterKey] ?? null);

            if ($roleSpecificIds === []) {
                continue;
            }

            $queryBuilder->whereHas('keyPeople', function (Builder $keyPersonQuery) use ($roleSpecificIds, $role): void {
                $this->constrainPublicKeyPeople($keyPersonQuery);
                $keyPersonQuery
                    ->where('role_code', $role->value)
                    ->where('involveable_type', 'person')
                    ->whereIn('involveable_id', $roleSpecificIds);
            });
        }

        $personInChargeSearch = $this->normalizeTextFilter($filters['person_in_charge_search'] ?? null);

        if ($personInChargeSearch !== null) {
            $queryBuilder->whereHas('keyPeople', function (Builder $keyPersonQuery) use ($personInChargeSearch): void {
                $this->constrainPublicKeyPeople($keyPersonQuery);
                $keyPersonQuery->where('role_code', EventKeyPersonRole::PersonInCharge->value);
                $this->applyKeyPersonNameSearch($keyPersonQuery, $personInChargeSearch);
            });
        }

        $personNameSearch = $this->normalizeTextFilter($filters['person_name_search'] ?? null);

        if ($personNameSearch !== null) {
            $queryBuilder->whereHas('keyPeople', function (Builder $keyPersonQuery) use ($personNameSearch): void {
                $this->constrainPublicKeyPeople($keyPersonQuery);
                $this->applyKeyPersonNameSearch($keyPersonQuery, $personNameSearch);
            });
        }

        $disciplineTagIds = $this->normalizeArrayFilter($filters['discipline_tag_ids'] ?? null);

        if ($disciplineTagIds !== []) {
            $queryBuilder->whereHas('classifications', function (Builder $classificationQuery) use ($disciplineTagIds): void {
                $classificationQuery
                    ->whereIn('event_term_id', $disciplineTagIds)
                    ->where('taxonomy_code', 'discipline');
            });
        }

        $domainTagIds = $this->normalizeArrayFilter($filters['domain_tag_ids'] ?? null);

        if ($domainTagIds !== []) {
            $queryBuilder->whereHas('classifications', function (Builder $classificationQuery) use ($domainTagIds): void {
                $classificationQuery
                    ->whereIn('event_term_id', $domainTagIds)
                    ->where('taxonomy_code', 'domain');
            });
        }

        $sourceTagIds = $this->normalizeArrayFilter($filters['source_tag_ids'] ?? null);

        if ($sourceTagIds !== []) {
            $queryBuilder->whereHas('classifications', function (Builder $classificationQuery) use ($sourceTagIds): void {
                $classificationQuery
                    ->whereIn('event_term_id', $sourceTagIds)
                    ->where('taxonomy_code', 'source');
            });
        }

        $issueTagIds = $this->normalizeArrayFilter($filters['issue_tag_ids'] ?? null);

        if ($issueTagIds !== []) {
            $queryBuilder->whereHas('classifications', function (Builder $classificationQuery) use ($issueTagIds): void {
                $classificationQuery
                    ->whereIn('event_term_id', $issueTagIds)
                    ->where('taxonomy_code', 'issue');
            });
        }

        $referenceFilter = $this->resolvedReferenceFilter($filters);

        if ($referenceFilter['ids'] !== [] || $referenceFilter['author_queries'] !== []) {
            $queryBuilder->whereHas('references', function (Builder $referenceQuery) use ($referenceFilter): void {
                $this->publicReferenceConstraint->apply($referenceQuery)
                    ->where(function (Builder $matches) use ($referenceFilter): void {
                        $matches->whereIn('references.id', $referenceFilter['ids']);

                        foreach ($referenceFilter['author_queries'] as $authorQuery) {
                            $matches->whereRaw(new PublicSearchIdPredicate('references.id', $authorQuery), $authorQuery->bindings, 'or');
                        }
                    });
            });
        } elseif ($referenceFilter['has_id_filter']) {
            $queryBuilder->whereRaw('1 = 0');
        }

        $timingMode = $this->normalizeTimingModeFilter($filters['timing_mode'] ?? null);
        $prayerTimes = $this->normalizePrayerTimeFilters($filters['prayer_time'] ?? null);

        if ($prayerTimes !== [] && $timingMode !== TimingMode::Absolute->value) {
            $queryBuilder
                ->whereHas('timeExpressions', function (Builder $prayerQuery) use ($prayerTimes): void {
                    $prayerQuery->where('time_mode', TimingMode::PrayerRelative->value);
                    $prayerQuery->where('anchor_type', 'prayer');

                    $prayerQuery->where(function (Builder $inner) use ($prayerTimes): void {
                        foreach ($prayerTimes as $prayerTime) {
                            $inner->orWhere(function (Builder $matchingPrayerQuery) use ($prayerTime): void {
                                $prayerTimeEnum = EventPrayerTime::tryFrom($prayerTime);

                                if ($prayerTimeEnum instanceof EventPrayerTime) {
                                    $prayerReference = $prayerTimeEnum->toPrayerReference();
                                    $prayerLabel = mb_strtolower($prayerTimeEnum->getLabel());

                                    if ($prayerReference instanceof PrayerReference) {
                                        $offset = $prayerTimeEnum->getDefaultOffset();
                                        $relation = $offset instanceof PrayerOffset && $offset->minutes() < 0 ? 'before' : 'after';

                                        $matchingPrayerQuery
                                            ->where('relation', $relation)
                                            ->where(function (Builder $prayerMatch) use ($prayerLabel, $prayerReference): void {
                                                $prayerMatch
                                                    ->where('anchor_code', $prayerReference->value)
                                                    ->orWhereLike('display_label', "%{$prayerLabel}%");
                                            });

                                        return;
                                    }

                                    $matchingPrayerQuery->whereLike('display_label', "%{$prayerLabel}%");

                                    return;
                                }

                                $matchingPrayerQuery->whereLike('display_label', "%{$prayerTime}%");

                                if (($prayerReference = $this->resolvePrayerReferenceFromFilter($prayerTime)) instanceof PrayerReference) {
                                    $matchingPrayerQuery->orWhere('anchor_code', $prayerReference->value);
                                }
                            });
                        }
                    });
                });
        }

        if ($timingMode !== null) {
            if ($timingMode === TimingMode::PrayerRelative->value) {
                $queryBuilder->whereHas('timeExpressions', fn (Builder $timeQuery) => $timeQuery->where('time_mode', TimingMode::PrayerRelative->value));
            } else {
                $queryBuilder->whereDoesntHave('timeExpressions', fn (Builder $timeQuery) => $timeQuery->where('time_mode', TimingMode::PrayerRelative->value));
            }
        }

        $startsTimeFrom = $this->normalizeTimeFilter($filters['starts_time_from'] ?? null);
        $startsTimeUntil = $this->normalizeTimeFilter($filters['starts_time_until'] ?? null);

        if (
            $timingMode === TimingMode::Absolute->value
            && ($startsTimeFrom !== null || $startsTimeUntil !== null)
        ) {
            $this->applyAbsoluteTimeRangeFilter($queryBuilder, $startsTimeFrom, $startsTimeUntil);
        }

        $hasEventUrl = $this->normalizeBooleanFilter($filters['has_event_url'] ?? null);

        if ($hasEventUrl === true) {
            $queryBuilder->whereHas('links', fn (Builder $q) => $q->where('link_type', 'external')->where('url', '!=', ''));
        } elseif ($hasEventUrl === false) {
            $queryBuilder->whereDoesntHave('links', fn (Builder $q) => $q->where('link_type', 'external')->where('url', '!=', ''));
        }

        $hasLiveUrl = $this->normalizeBooleanFilter($filters['has_live_url'] ?? null);

        if ($hasLiveUrl === true) {
            $queryBuilder->whereHas('links', fn (Builder $q) => $q->where('link_type', 'streaming')->where('url', '!=', ''));
        } elseif ($hasLiveUrl === false) {
            $queryBuilder->whereDoesntHave('links', fn (Builder $q) => $q->where('link_type', 'streaming')->where('url', '!=', ''));
        }

        $hasEndTime = $this->normalizeBooleanFilter($filters['has_end_time'] ?? null);

        if ($hasEndTime === true) {
            $queryBuilder->whereNotNull($endsAtColumn);
        } elseif ($hasEndTime === false) {
            $queryBuilder->whereNull($endsAtColumn);
        }

        return $queryBuilder;
    }

    public function normalizeTimeScope(mixed $value): string
    {
        if (! is_string($value)) {
            return 'upcoming';
        }

        return in_array($value, ['upcoming', 'past', 'all'], true) ? $value : 'upcoming';
    }

    public function normalizeBooleanFilter(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (in_array($value, [1, '1', 'true', 'on', 'yes'], true)) {
            return true;
        }

        if (in_array($value, [0, '0', 'false', 'off', 'no'], true)) {
            return false;
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function normalizePrayerTimeFilters(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $normalizedPrayerTimes = [];

        foreach ($values as $prayerTime) {
            if (! is_string($prayerTime)) {
                continue;
            }

            $normalized = mb_strtolower(trim($prayerTime));

            if ($normalized === '') {
                continue;
            }

            $enum = EventPrayerTime::tryFrom($normalized);
            $normalized = $enum instanceof EventPrayerTime ? $enum->value : $normalized;
            $normalizedPrayerTimes[$normalized] = $normalized;
        }

        return array_values($normalizedPrayerTimes);
    }

    public function normalizeTimingModeFilter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        return in_array($value, [TimingMode::Absolute->value, TimingMode::PrayerRelative->value], true)
            ? $value
            : null;
    }

    public function normalizeTimeFilter(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);

        if ($normalized === '') {
            return null;
        }

        try {
            return now(UserDateTimeFormatter::resolveTimezone())
                ->setTimeFromTimeString($normalized)
                ->format('H:i');
        } catch (Throwable) {
            return null;
        }
    }

    public function normalizeSearchQuery(?string $query): ?string
    {
        if (! is_string($query)) {
            return null;
        }

        $normalizedQuery = trim($query);

        return $normalizedQuery === '' ? null : $normalizedQuery;
    }

    private function applyDirectSearch(
        EventBuilder $queryBuilder,
        string $search,
        bool $includeInstitutions = true,
        bool $includePersons = true,
        bool $includeReferences = true,
    ): void {
        $normalizedSearch = trim($search);

        if ($normalizedSearch === '') {
            return;
        }

        $collapsedSearch = preg_replace('/\s+/u', ' ', $normalizedSearch) ?? '';
        $collapsedWildcardSearch = '%'.str_replace(' ', '%', $collapsedSearch).'%';

        /** @var list<string> $searchTokens */
        $searchTokens = array_values(array_filter(
            explode(' ', $collapsedSearch),
            static fn (string $token): bool => $token !== ''
        ));

        $personIds = $includePersons ? $this->personLookup->publicSearchIdsSql($normalizedSearch) : null;
        $institutionIds = $includeInstitutions ? $this->institutionLookup->publicSearchIdsSql($normalizedSearch) : null;
        $referenceIds = $includeReferences ? $this->referenceQueries->publicSearchIdsSql($normalizedSearch) : null;

        $occurrences = EventOccurrence::query()
            ->whereIn('status', Event::PUBLIC_SCHEDULE_STATUSES)
            ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES);
        $this->applyTitleSearch($occurrences, $normalizedSearch, $collapsedWildcardSearch, $searchTokens);

        $occurrenceTable = $occurrences->getModel()->getTable();
        $sessions = EventSession::query()
            ->whereIn('status', Event::PUBLIC_SCHEDULE_STATUSES)
            ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES);
        $sessionTable = $sessions->getModel()->getTable();
        $this->applyTitleSearch($sessions, $normalizedSearch, $collapsedWildcardSearch, $searchTokens);
        $sessions->whereHas('occurrence', function (Builder $occurrence) use ($occurrenceTable, $sessionTable): void {
            $occurrence
                ->whereColumn("{$occurrenceTable}.event_id", "{$sessionTable}.event_id")
                ->whereIn('status', Event::PUBLIC_SCHEDULE_STATUSES)
                ->whereIn('visibility', Event::PUBLIC_SCHEDULE_VISIBILITIES);
        });

        $queryBuilder->where(function (Builder $candidateMatches) use ($normalizedSearch, $collapsedWildcardSearch, $searchTokens, $occurrences, $sessions, $institutionIds, $includePersons, $personIds, $referenceIds): void {
            $candidateMatches->where(function (Builder $parentTitle) use ($normalizedSearch, $collapsedWildcardSearch, $searchTokens): void {
                $this->applyTitleSearch($parentTitle, $normalizedSearch, $collapsedWildcardSearch, $searchTokens, 'events.title');
            });
            $candidateMatches->getQuery()->orWhereIn('events.id', $occurrences->select('event_id')->toBase());
            $candidateMatches->getQuery()->orWhereIn('events.id', $sessions->select('event_id')->toBase());

            if ($institutionIds instanceof PublicSearchIdsSql) {
                $institutions = Event::query()->select('events.id')
                    ->whereRaw(new PublicSearchIdPredicate('events.institution_id', $institutionIds), $institutionIds->bindings);
                $candidateMatches->getQuery()->orWhereIn('events.id', $institutions->toBase());
            }

            if ($includePersons) {
                $people = Relation::noConstraints(static fn () => (new Event)->keyPeople())->getQuery();
                $this->constrainPublicKeyPeople($people);
                $this->applyKeyPersonNameSearch($people, $normalizedSearch, $personIds);

                $candidateMatches->getQuery()->orWhereIn('events.id', $people->reorder()->select('event_involvements.event_id')->toBase());
            }

            if ($referenceIds instanceof PublicSearchIdsSql) {
                $relation = Relation::noConstraints(static fn () => (new Event)->references());
                $references = $relation->getQuery();
                $this->publicReferenceConstraint->apply($references)
                    ->whereRaw(new PublicSearchIdPredicate('references.id', $referenceIds), $referenceIds->bindings);

                $candidateMatches->getQuery()->orWhereIn('events.id', $references->reorder()->select($relation->getQualifiedForeignPivotKeyName())->toBase());
            }
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  list<string>  $tokens
     */
    private function applyTitleSearch(Builder $query, string $search, string $wildcard, array $tokens, string $titleColumn = 'title'): void
    {
        $tokenPatterns = array_map(static fn (string $token): string => "%{$token}%", array_filter($tokens, static fn (string $token): bool => mb_strlen($token) >= 3));
        $plainSearch = preg_match('/^[\p{L}\p{M}\p{N}\s]+$/uD', $search) === 1;
        $patterns = array_unique($plainSearch && $tokenPatterns !== [] ? $tokenPatterns : ["%{$search}%", $wildcard, ...$tokenPatterns]);

        $query->where(function (Builder $titleQuery) use ($patterns, $titleColumn): void {
            foreach ($patterns as $pattern) {
                $titleQuery->orWhereLike($titleColumn, $pattern);
            }
        });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function constrainPublicKeyPeople(Builder $query): void
    {
        $query
            ->where('event_involvements.status', 'active')
            ->where('event_involvements.visibility', 'public')
            ->where(function (Builder $eligible): void {
                $eligible
                    ->whereNull('event_involvements.involveable_id')
                    ->orWhere(function (Builder $linked): void {
                        $linked
                            ->where('event_involvements.involveable_type', 'person')
                            ->whereHas('person', fn (Builder $personQuery) => $personQuery
                                ->whereIn('persons.status', ['verified', 'pending']));
                    });
            });
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function applyKeyPersonNameSearch(Builder $query, string $search, ?PublicSearchIdsSql $personIds = null): void
    {
        $query->where(function (Builder $matches) use ($search, $personIds): void {
            $matches
                ->whereLike('event_involvements.display_name', "%{$search}%")
                ->orWhereHas('person', fn (Builder $personQuery) => $personQuery
                    ->where(fn (Builder $name) => $name
                        ->whereLike('persons.name', "%{$search}%")
                        ->orWhereLike('persons.searchable_name', "%{$search}%")));

            if ($personIds instanceof PublicSearchIdsSql) {
                $matches->whereRaw(new PublicSearchIdPredicate('event_involvements.involveable_id', $personIds), $personIds->bindings, 'or');
            }
        });
    }

    /**
     * @param  Builder<Event>  $queryBuilder
     */
    /**
     * @param  Builder<Event>  $queryBuilder
     * @param  'asc'|'desc'  $direction
     */
    private function applyParentChronoTail(Builder $queryBuilder, string $eventsTable, string $direction): void
    {
        $startsAtColumn = PrimaryOccurrenceSql::forColumn('starts_at', $eventsTable, publicOnly: true);

        if ($direction === 'desc') {
            $queryBuilder->orderBy($startsAtColumn->nullGuard());
        }

        $queryBuilder
            ->orderBy($startsAtColumn, $direction)
            ->orderBy("{$eventsTable}.title", $direction)
            ->orderBy("{$eventsTable}.id", $direction);
    }

    private function applyDatabaseOrdering(Builder $queryBuilder, string $sort, ?string $query, string $timeScope = 'upcoming'): void
    {
        $eventsTable = $queryBuilder->getModel()->getTable();
        $direction = $timeScope === 'past' ? 'desc' : 'asc';

        if ($sort === 'relevance' && is_string($query) && $query !== '') {
            $queryBuilder->orderByRaw(
                'CASE WHEN events.title ILIKE ? THEN 1 ELSE 2 END',
                ["%{$query}%"],
            );
            $this->applyParentChronoTail($queryBuilder, $eventsTable, $direction);

            return;
        }

        if ($sort === 'popular') {
            $queryBuilder
                ->withCount('savedBy')
                ->orderByDesc('saved_by_count');
            $this->applyParentChronoTail($queryBuilder, $eventsTable, $direction);

            return;
        }

        $this->applyParentChronoTail($queryBuilder, $eventsTable, $direction);
    }

    /** @param array<string, mixed> $filters */
    public function buildFuzzyPublicEventQuery(string $search, array $filters, bool $requireOccurrence = true): EventBuilder
    {
        $query = $this->buildDatabaseQuery(null, $filters, $requireOccurrence);
        $normalizedSearch = StringSimilarity::normalize($search);

        if (mb_strlen($normalizedSearch) < 3) {
            return $query->whereRaw('1 = 0');
        }

        $this->fuzzyMatcher->constrain($query, $normalizedSearch);

        return $query;
    }

    /**
     * @template TResult
     *
     * @param  Closure(EventBuilder): TResult  $read
     * @return TResult
     */
    public function readIndexedFuzzy(EventBuilder $query, string $search, Closure $read): mixed
    {
        return $this->fuzzyMatcher->readIndexed($query, StringSimilarity::normalize($search), $read);
    }

    /** @param array<string, mixed> $filters */
    private function rankedFuzzyQuery(string $search, array $filters, string $sort): EventBuilder
    {
        $query = $this->buildFuzzyPublicEventQuery($search, $filters);

        if ($sort === 'relevance') {
            $this->fuzzyMatcher->order($query, StringSimilarity::normalize($search));
        }

        $this->applyDatabaseOrdering($query, $sort, null, $this->normalizeTimeScope($filters['time_scope'] ?? null));

        return $query;
    }

    /**
     * @param  LengthAwarePaginator<int, Event>  $paginator
     */
    private function hitIdsFromPaginator(LengthAwarePaginator $paginator): EventSearchHitIds
    {
        /** @var list<string> $eventIds */
        $eventIds = [];
        /** @var array<string, float> $distances */
        $distances = [];

        foreach ($paginator->items() as $event) {
            $eventId = (string) $event->getKey();
            $eventIds[] = $eventId;
            $distance = $event->getAttributes()['distance_km'] ?? null;

            if (is_numeric($distance)) {
                $distances[$eventId] = round((float) $distance, 3);
            }
        }

        return new EventSearchHitIds(
            eventIds: $eventIds,
            distances: $distances,
            total: $paginator->total(),
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Event>
     */
    private function searchNearbyWithDatabase(
        float $lat,
        float $lng,
        int $radiusKm,
        array $filters,
        int $perPage,
        int $page,
    ): LengthAwarePaginator {
        return $this->paginateNearby($this->buildDatabaseQuery(null, $filters), $lat, $lng, $radiusKm, $perPage, page: $page, timeScope: $this->normalizeTimeScope($filters['time_scope'] ?? null));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator<int, Event>
     */
    private function searchNearbyWithDatabaseQuery(
        string $query,
        float $lat,
        float $lng,
        int $radiusKm,
        array $filters,
        int $perPage,
        int $page,
    ): LengthAwarePaginator {
        $queryBuilder = $this->buildDatabaseQuery(null, $filters);
        $this->applyDirectSearch(
            $queryBuilder,
            $query,
            (bool) ($filters['search_include_institutions'] ?? true),
            (bool) ($filters['search_include_persons'] ?? true),
            (bool) ($filters['search_include_references'] ?? true),
        );

        return $this->paginateNearby($queryBuilder, $lat, $lng, $radiusKm, $perPage, page: $page, timeScope: $this->normalizeTimeScope($filters['time_scope'] ?? null));
    }

    /**
     * Join the effective venue (default, otherwise the canonically ordered
     * primary package location venue) plus the institution place, then
     * measure distance from the selected address entirely in SQL.
     *
     * @param  list<string>|null  $columns
     * @return LengthAwarePaginator<int, Event>
     */
    private function paginateNearby(EventBuilder $queryBuilder, float $lat, float $lng, int $radiusKm, int $perPage, ?array $columns = null, ?int $page = null, string $timeScope = 'upcoming'): LengthAwarePaginator
    {
        $eventsTable = (new Event)->getTable();
        [$effectiveVenue, $venueExists, $venueMorphType, $institutionMorphType] = $this->eventSpatialOwnerContext($eventsTable);

        $this->spatialAddressQuery->applyEventNearby(
            $queryBuilder,
            $lat,
            $lng,
            $radiusKm,
            $eventsTable,
            $effectiveVenue,
            $venueExists,
            $venueMorphType,
            $institutionMorphType,
            $columns,
        );

        $direction = $timeScope === 'past' ? 'desc' : 'asc';

        $this->applyParentChronoTail($queryBuilder, $eventsTable, $direction);

        return $queryBuilder->paginate($perPage, page: $page);
    }

    private function joinOccurrenceLocationOwners(QueryBuilder $query): PrimaryLocationSql
    {
        $query
            ->leftJoinSub(PrimaryLocationSql::selectedRowsQuery()->where('status', 'active')->where('visibility', 'public'), 'nearby_event_location', 'nearby_event_location.event_id', '=', 'ev.id')
            ->leftJoinSub(PrimaryLocationSql::selectedOccurrenceRowsQuery(), 'nearby_occurrence_location', static function ($join): void {
                $join->on('nearby_occurrence_location.event_id', '=', 'ev.id')
                    ->on('nearby_occurrence_location.event_occurrence_id', '=', 'occ.id');
            });

        return PrimaryLocationSql::effectiveOccurrenceVenue('ev', 'nearby_event_location', 'nearby_occurrence_location');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function applyOccurrenceLocationFilters(QueryBuilder $query, array $filters, ?float $latitude, ?float $longitude, int $radiusKm): void
    {
        $location = $this->filterSet->location($filters);
        $hasGeography = $location->criteria() !== [] || $location->assignments() !== [];
        $bbox = $this->spatialAddressQuery->parseBoundingBox($filters['bbox'] ?? null);
        $polygon = $this->spatialAddressQuery->normalizePolygonWkt($filters['polygon'] ?? null);
        $hasNearby = $latitude !== null && $longitude !== null;
        $venueId = $filters['venue_id'] ?? null;
        $formats = $this->normalizeArrayFilter($filters['event_format'] ?? null);

        if ($formats !== []) {
            $query->whereIn($query->raw("coalesce(occ.delivery_mode, ev.delivery_mode, 'in_person')"), $formats);
        }

        if (! $hasGeography && $bbox === null && $polygon === null && ! $hasNearby && empty($venueId)) {
            return;
        }

        $venue = $this->joinOccurrenceLocationOwners($query);
        $venueExists = PrimaryLocationSql::venueExistsFor($venue, $this->placeCatalog->venueTable());
        $venueMorphType = $this->placeCatalog->venueMorphType();
        $institutionMorphType = $this->institutionLookup->institutionMorphType();

        if ($hasGeography) {
            $matchingAddresses = $this->matchingLocationAddresses($query, $location);
            $addressablesTable = AddressingTableResolver::resolve('addressables');
            $venueIds = (clone $matchingAddresses)->where("{$addressablesTable}.addressable_type", $venueMorphType);
            $institutionIds = (clone $matchingAddresses)->where("{$addressablesTable}.addressable_type", $institutionMorphType);

            $query->where(static function (QueryBuilder $matches) use ($venue, $venueExists, $venueIds, $institutionIds, $hasNearby): void {
                $matches->where(static function (QueryBuilder $explicit) use ($venue, $venueExists, $venueIds, $hasNearby): void {
                    $explicit->whereIn($venue, $venueIds);

                    if (! $hasNearby) {
                        $explicit->whereRaw($venueExists);
                    }
                })->orWhere(static function (QueryBuilder $fallback) use ($venue, $institutionIds): void {
                    $fallback->whereNull($venue)->whereIn('ev.institution_id', $institutionIds);
                });
            });
        }

        if (! empty($venueId)) {
            $query->where($venue, '=', $venueId);
        }

        if ($bbox !== null) {
            $this->spatialAddressQuery->applyEventWithinBounds($query, $bbox['west'], $bbox['south'], $bbox['east'], $bbox['north'], 'ev', $venue, $venueExists, $venueMorphType, $institutionMorphType);
        }

        if ($polygon !== null) {
            $this->spatialAddressQuery->applyEventWithinPolygon($query, $polygon, 'ev', $venue, $venueExists, $venueMorphType, $institutionMorphType);
        }

        if ($latitude !== null && $longitude !== null) {
            $this->applyOccurrenceNearby($query, $latitude, $longitude, $radiusKm, $venue);
        }
    }

    private function applyOccurrenceNearby(QueryBuilder $query, float $latitude, float $longitude, int $radiusKm, PrimaryLocationSql $venue): void
    {
        $query->whereRaw('coalesce(occ.delivery_mode, ev.delivery_mode, ?) in (?, ?)', [
            EventFormat::InPerson->value,
            EventFormat::InPerson->value,
            EventFormat::Hybrid->value,
        ]);

        $this->spatialAddressQuery->applyNearbyOwnerDistance(
            $query,
            $latitude,
            $longitude,
            $radiusKm,
            'ev',
            $venue,
            PrimaryLocationSql::venueExistsFor($venue, $this->placeCatalog->venueTable()),
            $this->placeCatalog->venueMorphType(),
            $this->institutionLookup->institutionMorphType(),
            ['occ.event_id', 'occ.id as occurrence_id'],
        );
    }

    /**
     * @return array{0: PrimaryLocationSql, 1: PrimaryLocationSql, 2: string, 3: string}
     */
    private function eventSpatialOwnerContext(string $eventsTable): array
    {
        $effectiveVenue = PrimaryLocationSql::effectiveVenue($eventsTable);
        $venueExists = PrimaryLocationSql::venueExists($eventsTable, $this->placeCatalog->venueTable());

        return [
            $effectiveVenue,
            $venueExists,
            $this->placeCatalog->venueMorphType(),
            $this->institutionLookup->institutionMorphType(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function startsAfterDateTime(array $filters, string $timeScope = 'upcoming'): ?CarbonInterface
    {
        $startsAfter = $this->parseDateFilter($filters['starts_after'] ?? null, false);

        if ($startsAfter instanceof CarbonInterface) {
            if ($timeScope === 'upcoming' && now()->greaterThan($startsAfter)) {
                return now();
            }

            return $startsAfter;
        }

        if ($timeScope === 'upcoming') {
            return now();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function startsBeforeDateTime(array $filters): ?CarbonInterface
    {
        return $this->parseDateFilter($filters['starts_before'] ?? null, true);
    }

    private function matchingLocationAddresses(QueryBuilder $query, AddressLocationData $location): QueryBuilder
    {
        $criteria = $location->criteria();
        $assignments = $location->assignments();
        $addressesTable = AddressingTableResolver::resolve('addresses');
        $addressablesTable = AddressingTableResolver::resolve('addressables');
        $assignmentsTable = AddressingTableResolver::resolve('address_area_assignments');
        $connection = $query->getConnection();
        $matchingAddresses = $connection->table($addressesTable)
            ->join($addressablesTable, "{$addressesTable}.id", '=', "{$addressablesTable}.address_id")
            ->where("{$addressablesTable}.is_primary", true)
            ->select("{$addressablesTable}.addressable_id");

        foreach ($criteria as $column => $value) {
            $matchingAddresses->where("{$addressesTable}.{$column}", $value);
        }

        if ($assignments !== []) {
            $matchingAddresses->whereExists(function (QueryBuilder $assignmentQuery) use ($assignmentsTable, $addressesTable, $assignments): void {
                $assignmentQuery
                    ->selectRaw('1')
                    ->from($assignmentsTable)
                    ->whereColumn("{$assignmentsTable}.address_id", "{$addressesTable}.id")
                    ->where("{$assignmentsTable}.is_primary", true)
                    ->where(function (QueryBuilder $matches) use ($assignmentsTable, $assignments): void {
                        foreach ($assignments as $role => $areaId) {
                            $matches->orWhere(static function (QueryBuilder $pair) use ($assignmentsTable, $role, $areaId): void {
                                $pair->where("{$assignmentsTable}.role", $role)
                                    ->where("{$assignmentsTable}.address_area_id", $areaId);
                            });
                        }
                    });

                if (count($assignments) > 1) {
                    $assignmentQuery->groupBy("{$assignmentsTable}.address_id")
                        ->havingRaw('count(distinct (role, address_area_id)) = ?', [count($assignments)]);
                }
            });
        }

        return $matchingAddresses;
    }

    private function applyLocationAddressFilter(EventBuilder $queryBuilder, AddressLocationData $location): void
    {
        if ($location->criteria() === [] && $location->assignments() === []) {
            return;
        }

        $addressablesTable = AddressingTableResolver::resolve('addressables');
        $venueTable = $this->placeCatalog->venueTable();
        $venueMorphType = $this->placeCatalog->venueMorphType();
        $institutionMorphType = $this->institutionLookup->institutionMorphType();
        $connection = $queryBuilder->getModel()->getConnection();
        $matchingAddresses = $this->matchingLocationAddresses($queryBuilder->getQuery(), $location);

        $venueIds = (clone $matchingAddresses)->where("{$addressablesTable}.addressable_type", $venueMorphType);
        $institutionIds = (clone $matchingAddresses)->where("{$addressablesTable}.addressable_type", $institutionMorphType);
        $locations = Relation::noConstraints(static fn () => (new Event)->locations())->getQuery();
        $locationsTable = $locations->getModel()->getTable();

        $selectedWithVenue = $locations
            ->whereIn("{$locationsTable}.id", $connection->query()
                ->fromSub(PrimaryLocationSql::selectedRowsQuery()->where('status', 'active')->where('visibility', 'public'), 'selected_primary')
                ->select('selected_primary.id'))
            ->whereNotNull("{$locationsTable}.venue_id")
            ->whereNotNull("{$locationsTable}.event_id")
            ->reorder()
            ->select("{$locationsTable}.event_id", "{$locationsTable}.venue_id")
            ->withExists(['venue as matches_geography' => static fn (Builder $venueQuery): Builder => $venueQuery->whereIn("{$venueTable}.id", clone $venueIds)]);

        $matchingEvents = Event::query()->select('events.id')->toBase()
            ->leftJoinSub($selectedWithVenue->toBase(), 'geography_primary', 'geography_primary.event_id', '=', 'events.id')
            ->where(function (QueryBuilder $matches) use ($venueIds, $institutionIds, $venueTable): void {
                $matches->where(function (QueryBuilder $default) use ($venueIds, $venueTable): void {
                    $default->whereIn('events.default_venue_id', $venueIds)
                        ->whereExists(static fn (QueryBuilder $venue): QueryBuilder => $venue->selectRaw('1')->from($venueTable)->whereColumn("{$venueTable}.id", 'events.default_venue_id'));
                })
                    ->orWhere(function (QueryBuilder $withoutDefault) use ($institutionIds): void {
                        $withoutDefault->whereNull('events.default_venue_id')
                            ->where(function (QueryBuilder $selectedOwner) use ($institutionIds): void {
                                $selectedOwner->where('geography_primary.matches_geography', true)
                                    ->orWhere(function (QueryBuilder $fallback) use ($institutionIds): void {
                                        $fallback->whereNull('geography_primary.venue_id')
                                            ->whereIn('events.institution_id', $institutionIds);
                                    });
                            });
                    });
            });

        $queryBuilder->getQuery()->whereIn('events.id', $matchingEvents);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: CarbonInterface, 1: CarbonInterface}|null
     */
    private function startsOnLocalDateRange(array $filters): ?array
    {
        $startsOnLocalDateStart = $this->parseDateFilter($filters['starts_on_local_date'] ?? null, false);
        $startsOnLocalDateEnd = $this->parseDateFilter($filters['starts_on_local_date'] ?? null, true);

        if ($startsOnLocalDateStart instanceof CarbonInterface && $startsOnLocalDateEnd instanceof CarbonInterface) {
            return [$startsOnLocalDateStart, $startsOnLocalDateEnd];
        }

        return null;
    }

    private function parseDateFilter(mixed $value, bool $endOfDay): ?CarbonInterface
    {
        return UserDateTimeFormatter::parseUserDateToUtc($value, $endOfDay);
    }

    /**
     * @return array<int, mixed>
     */
    private function normalizeArrayFilter(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = is_array($value) ? $value : [$value];

        return array_values(array_filter($values, fn (mixed $item): bool => $item !== null && $item !== ''));
    }

    /**
     * @return list<string>
     */
    private function uuidFilterValues(mixed $value): array
    {
        return array_values(array_filter(
            $this->normalizeArrayFilter($value),
            fn (mixed $candidate): bool => is_string($candidate) && Str::isUuid($candidate),
        ));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{ids: list<string>, author_queries: list<PublicSearchIdsSql>, has_id_filter: bool}
     */
    private function resolvedReferenceFilter(array $filters): array
    {
        $referenceIdValues = $this->uuidFilterValues($filters['reference_ids'] ?? null);
        $hasIdFilter = $referenceIdValues !== [];
        $referenceIds = $referenceIdValues !== []
            ? $this->referenceQueries->expandReferenceIdsForFiltering($referenceIdValues)
            : [];
        $authorQueries = [];

        foreach ($this->normalizeArrayFilter($filters['reference_author_search'] ?? null) as $authorSearch) {
            if (! is_string($authorSearch) && ! is_numeric($authorSearch)) {
                continue;
            }

            $authorSearch = trim((string) $authorSearch);

            if ($authorSearch === '') {
                continue;
            }

            $authorQueries[] = $this->referenceQueries->publicSearchIdsSql($authorSearch);
        }

        return [
            'ids' => $referenceIds,
            'author_queries' => $authorQueries,
            'has_id_filter' => $hasIdFilter,
        ];
    }

    /**
     * @return list<string>
     */
    private function normalizeKeyPersonRoles(mixed $value): array
    {
        return array_values(collect($this->normalizeArrayFilter($value))
            ->map(fn (mixed $role): ?string => is_string($role) ? EventKeyPersonRole::tryFrom($role)?->value : null)
            ->filter()
            ->all());
    }

    private function normalizeTextFilter(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function applyAbsoluteTimeRangeFilter(
        EventBuilder $queryBuilder,
        ?string $startsTimeFrom,
        ?string $startsTimeUntil
    ): void {
        if ($startsTimeFrom === null && $startsTimeUntil === null) {
            return;
        }

        $expression = PrimaryOccurrenceSql::forUserTime($this->userUtcOffsetMinutes(), publicOnly: true);

        if ($startsTimeFrom !== null && $startsTimeUntil !== null) {
            if ($startsTimeFrom <= $startsTimeUntil) {
                $queryBuilder
                    ->where($expression, '>=', $startsTimeFrom)
                    ->where($expression, '<=', $startsTimeUntil);

                return;
            }

            $queryBuilder->where(function (Builder $timeQuery) use ($expression, $startsTimeFrom, $startsTimeUntil): void {
                $timeQuery
                    ->where($expression, '>=', $startsTimeFrom)
                    ->orWhere($expression, '<=', $startsTimeUntil);
            });

            return;
        }

        if ($startsTimeFrom !== null) {
            $queryBuilder->where($expression, '>=', $startsTimeFrom);

            return;
        }

        $queryBuilder->where($expression, '<=', (string) $startsTimeUntil);
    }

    private function resolvePrayerReferenceFromFilter(string $prayerTime): ?PrayerReference
    {
        if (str_contains($prayerTime, 'jumaat') || str_contains($prayerTime, 'friday')) {
            return PrayerReference::FridayPrayer;
        }

        if (str_contains($prayerTime, 'maghrib')) {
            return PrayerReference::Maghrib;
        }

        if (str_contains($prayerTime, 'asar') || str_contains($prayerTime, 'asr')) {
            return PrayerReference::Asr;
        }

        if (str_contains($prayerTime, 'subuh') || str_contains($prayerTime, 'fajr')) {
            return PrayerReference::Fajr;
        }

        if (str_contains($prayerTime, 'zohor') || str_contains($prayerTime, 'zuhur') || str_contains($prayerTime, 'dhuhr')) {
            return PrayerReference::Dhuhr;
        }

        if (str_contains($prayerTime, 'isyak') || str_contains($prayerTime, 'isha')) {
            return PrayerReference::Isha;
        }

        return null;
    }

    private function userUtcOffsetMinutes(): int
    {
        return now(UserDateTimeFormatter::resolveTimezone())->utcOffset();
    }
}
