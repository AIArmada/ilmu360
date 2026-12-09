<?php

declare(strict_types=1);

namespace App\Features\Discovery\Services;

use AIArmada\CommerceSupport\Support\StringSimilarity;
use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use AIArmada\Engagement\Enums\BookmarkStatus;
use AIArmada\Engagement\Features\Interactions\Models\Bookmark;
use AIArmada\Events\Data\EventFormat;
use App\Features\Discovery\Api\Data\ProjectionSchedulePage;
use App\Features\Discovery\Api\Data\ProjectionScheduleRow;
use App\Features\Discovery\Api\ProjectionScheduleReader;
use App\Features\Discovery\Models\EventOccurrenceDiscovery;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Features\Events\Api\Enums\TimingMode;
use App\Features\Events\Api\EventCategoryCatalog;
use App\Features\Prayer\Api\EventPrayerTime;
use App\Features\Prayer\Api\PrayerOffset;
use App\Platform\Location\SpatialAddressQuery;
use App\Platform\Search\DatabaseFuzzyMatcher;
use App\Platform\Search\DiscoveryPageBounds;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class ProjectionScheduleReaderService implements ProjectionScheduleReader
{
    /**
     * @var array<string, string>
     */
    private const array ROLE_ID_COLUMNS = [
        'person_in_charge_ids' => 'person_in_charge_ids',
        'moderator_ids' => 'moderator_ids',
        'imam_ids' => 'imam_ids',
        'khatib_ids' => 'khatib_ids',
        'bilal_ids' => 'bilal_ids',
    ];

    public function __construct(
        private EventCategoryCatalog $categories,
        private DatabaseFuzzyMatcher $fuzzyMatcher,
        private SpatialAddressQuery $spatial,
    ) {}

    public function supports(?string $query, array $filters, ?float $latitude, ?float $longitude): bool
    {
        if (! $this->spatial->isPostgisActive()) {
            if ($latitude !== null && $longitude !== null) {
                return false;
            }

            if ($this->spatial->parseBoundingBox($filters['bbox'] ?? null) !== null) {
                return false;
            }

            if ($this->spatial->normalizePolygonWkt($filters['polygon'] ?? null) !== null) {
                return false;
            }
        }

        return true;
    }

    public function paginate(
        ?string $query,
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        ?float $latitude,
        ?float $longitude,
        ?float $radiusKm,
    ): ProjectionSchedulePage {
        $perPage = max(1, $perPage);
        $page = DiscoveryPageBounds::validate($page, $perPage);
        $normalizedQuery = $this->normalizeSearchQuery($query);

        $result = $this->runQuery($normalizedQuery, $filters, $page, $perPage, $sort, $latitude, $longitude, $radiusKm, fuzzy: false);

        if ($result->total > 0 || $normalizedQuery === null || mb_strlen($normalizedQuery) < 3) {
            return $result;
        }

        return $this->runQuery($normalizedQuery, $filters, $page, $perPage, $sort, $latitude, $longitude, $radiusKm, fuzzy: true);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function runQuery(
        ?string $normalizedQuery,
        array $filters,
        int $page,
        int $perPage,
        string $sort,
        ?float $latitude,
        ?float $longitude,
        ?float $radiusKm,
        bool $fuzzy,
    ): ProjectionSchedulePage {
        $query = $this->baseQuery();

        $this->applyWindows($query, $filters);
        $this->applyTimeExpressions($query, $filters);
        $this->applyParentFilters($query, $filters);
        $this->applyText($query, $normalizedQuery, $fuzzy, $filters);

        $hasCoordinates = $latitude !== null && $longitude !== null;

        if ($hasCoordinates) {
            $this->applyNearby($query, $latitude, $longitude, $radiusKm);
        }

        $this->applySort($query, $sort, $normalizedQuery, $fuzzy, $hasCoordinates, $latitude, $longitude, $filters);

        $timeScope = $this->normalizeTimeScope($filters['time_scope'] ?? null);
        $trackBoundary = $page === 1 && $timeScope === 'upcoming' && $normalizedQuery === null && $sort === 'time' && ! $hasCoordinates;

        $aggregate = (clone $query)->reorder()->select([])->selectRaw(
            $trackBoundary
                ? 'count(*) as aggregate, min(floor(extract(epoch from event_occurrence_discovery.effective_end_at))::bigint) as valid_until'
                : 'count(*) as aggregate',
        )->first();

        $total = (int) ($aggregate->aggregate ?? 0);
        $validUntil = $trackBoundary && isset($aggregate->valid_until) ? (int) $aggregate->valid_until : null;

        $rows = (clone $query)
            ->addSelect(['event_occurrence_discovery.event_id', 'event_occurrence_discovery.occurrence_id'])
            ->forPage($page, $perPage)
            ->get()
            ->map(static fn (object $row): ProjectionScheduleRow => new ProjectionScheduleRow(
                eventId: (string) $row->event_id,
                occurrenceId: (string) $row->occurrence_id,
                distanceKm: is_numeric($row->distance_km ?? null) ? (float) $row->distance_km : null,
            ))
            ->values()
            ->all();

        return new ProjectionSchedulePage(array_values($rows), $total, $validUntil);
    }

    /**
     * @return Builder<EventOccurrenceDiscovery>
     */
    private function baseQuery(): Builder
    {
        return EventOccurrenceDiscovery::query()
            ->join('event_discovery_projections as ev', 'ev.event_id', '=', 'event_occurrence_discovery.event_id')
            ->whereNotNull('event_occurrence_discovery.starts_at');
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyWindows(Builder $query, array $filters): void
    {
        $timeScope = $this->normalizeTimeScope($filters['time_scope'] ?? null);
        $nowUtc = UserDateTimeFormatter::userNow()->utc();

        if ($timeScope === 'past') {
            $query->where('event_occurrence_discovery.effective_end_at', '<', $nowUtc);
        } elseif ($timeScope === 'upcoming') {
            $query->where('event_occurrence_discovery.effective_end_at', '>=', $nowUtc);
        }

        $startsAfter = UserDateTimeFormatter::parseUserDateToUtc($filters['starts_after'] ?? null, false);

        if ($startsAfter instanceof CarbonInterface) {
            $query->where('event_occurrence_discovery.effective_end_at', '>=', $startsAfter);
        }

        $startsBefore = UserDateTimeFormatter::parseUserDateToUtc($filters['starts_before'] ?? null, true);

        if ($startsBefore instanceof CarbonInterface) {
            $query->where('event_occurrence_discovery.starts_at', '<=', $startsBefore);
        }

        $startsOnLocalDate = $filters['starts_on_local_date'] ?? null;

        if (is_string($startsOnLocalDate) && $startsOnLocalDate !== '') {
            $start = UserDateTimeFormatter::parseUserDateToUtc($startsOnLocalDate, false);
            $end = UserDateTimeFormatter::parseUserDateToUtc($startsOnLocalDate, true);

            if ($start instanceof CarbonInterface && $end instanceof CarbonInterface) {
                $query->whereBetween('event_occurrence_discovery.starts_at', [$start, $end]);
            }
        }

        $hasEndTime = $this->normalizeBoolean($filters['has_end_time'] ?? null);

        if ($hasEndTime === true) {
            $query->whereNotNull('event_occurrence_discovery.ends_at');
        } elseif ($hasEndTime === false) {
            $query->whereNull('event_occurrence_discovery.ends_at');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyParentFilters(Builder $query, array $filters): void
    {
        if (array_key_exists('matching_event_id', $filters)) {
            $matchingIds = $this->uuidList($filters['matching_event_id']);

            if ($matchingIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('ev.event_id', $matchingIds);
            }
        }

        $savedEventIds = $this->uuidList($filters['saved_event_ids'] ?? null);

        if ($savedEventIds !== []) {
            $query->whereIn('ev.event_id', $savedEventIds);
        }

        $goingEventIds = $this->uuidList($filters['going_event_ids'] ?? null);

        if ($goingEventIds !== []) {
            $query->whereIn('ev.event_id', $goingEventIds);
        }

        if (! empty($filters['institution_id']) && is_string($filters['institution_id'])) {
            $query->where('ev.institution_id', $filters['institution_id']);
        }

        if (! empty($filters['venue_id']) && is_string($filters['venue_id'])) {
            $query->where('ev.venue_id', $filters['venue_id']);
        }

        $this->applyGeography($query, $filters);

        $languageCodes = $this->stringList($filters['language_codes'] ?? null);

        if ($languageCodes !== []) {
            $this->applyOverlap($query, 'ev.language_codes', $languageCodes);
        }

        if (! empty($filters['event_format']) && is_string($filters['event_format'])) {
            $query->where('event_occurrence_discovery.delivery_mode', $filters['event_format']);
        }

        $this->applyTaxonomy($query, $filters);
        $this->applyPeople($query, $filters);
        $this->applyReferences($query, $filters);
        $this->applyAudiences($query, $filters);

        $hasEventUrl = $this->normalizeBoolean($filters['has_event_url'] ?? null);

        if ($hasEventUrl !== null) {
            $query->where('ev.has_event_url', $hasEventUrl);
        }

        $hasLiveUrl = $this->normalizeBoolean($filters['has_live_url'] ?? null);

        if ($hasLiveUrl !== null) {
            $query->where('ev.has_live_url', $hasLiveUrl);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyGeography(Builder $query, array $filters): void
    {
        foreach (['country_id', 'state_id', 'city_id'] as $column) {
            $value = $filters[$column] ?? null;

            if (is_string($value) && $value !== '') {
                $query->where('ev.'.$column, $value);
            }
        }

        $areaAssignments = $filters['area_assignments'] ?? null;

        if (is_array($areaAssignments)) {
            foreach ($areaAssignments as $role => $areaIds) {
                $ids = $this->uuidList($areaIds);

                if ($ids === []) {
                    continue;
                }

                $query->whereRaw('ev.area_assignments @> ?::jsonb', [json_encode([(string) $role => $ids], JSON_THROW_ON_ERROR)]);
            }
        }

        $bbox = $this->spatial->parseBoundingBox($filters['bbox'] ?? null);

        if ($bbox !== null) {
            $query->whereRaw(
                'ev.location_point && ST_MakeEnvelope(?, ?, ?, ?, 4326)::geography',
                [$bbox['west'], $bbox['south'], $bbox['east'], $bbox['north']],
            );
        }

        $polygon = $this->spatial->normalizePolygonWkt($filters['polygon'] ?? null);

        if ($polygon !== null) {
            $query->whereRaw('ST_Within(ev.location_point, ST_GeogFromText(?))', [$polygon]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyTaxonomy(Builder $query, array $filters): void
    {
        foreach ([
            'domain_tag_ids' => 'ev.domain_term_ids',
            'discipline_tag_ids' => 'ev.discipline_term_ids',
            'source_tag_ids' => 'ev.source_term_ids',
            'issue_tag_ids' => 'ev.issue_term_ids',
        ] as $filterKey => $column) {
            $ids = $this->uuidList($filters[$filterKey] ?? null);

            if ($ids !== []) {
                $this->applyOverlap($query, $column, $ids);
            }
        }

        $categoryIds = $this->uuidList($filters['event_category_ids'] ?? null);

        if ($categoryIds !== []) {
            $this->applyOverlap($query, 'ev.category_term_ids', $this->categories->descendantIds($categoryIds));
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyPeople(Builder $query, array $filters): void
    {
        $speakerIds = $this->uuidList($filters['person_ids'] ?? null);

        if ($speakerIds !== []) {
            $this->applyOverlap($query, 'ev.speaker_person_ids', $speakerIds);
        }

        $roles = array_values(array_filter(array_map(
            static fn (mixed $role): ?string => is_string($role) ? EventKeyPersonRole::tryFrom($role)?->value : null,
            $this->arrayFilter($filters['key_person_roles'] ?? null),
        )));

        if ($roles !== []) {
            $this->applyOverlap($query, 'ev.key_people_roles', $roles);
        }

        foreach (self::ROLE_ID_COLUMNS as $filterKey => $column) {
            $ids = $this->uuidList($filters[$filterKey] ?? null);

            if ($ids !== []) {
                $this->applyOverlap($query, 'ev.'.$column, $ids);
            }
        }

        $picSearch = $this->normalizeText($filters['person_in_charge_search'] ?? null);

        if ($picSearch !== null) {
            $query->where('ev.person_in_charge_names', 'ilike', '%'.$picSearch.'%');
        }

        $personSearch = $this->normalizeText($filters['person_name_search'] ?? null);

        if ($personSearch !== null) {
            $query->where('ev.key_people_names', 'ilike', '%'.$personSearch.'%');
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyReferences(Builder $query, array $filters): void
    {
        $referenceIds = $this->uuidList($filters['reference_ids'] ?? null);
        $authorTerms = array_values(array_filter(array_map(
            static fn (mixed $term): ?string => is_string($term) && trim($term) !== '' ? trim($term) : (is_numeric($term) ? trim((string) $term) : null),
            $this->arrayFilter($filters['reference_author_search'] ?? null),
        )));

        if ($referenceIds === [] && $authorTerms === []) {
            return;
        }

        $query->where(function (Builder $group) use ($referenceIds, $authorTerms): void {
            if ($referenceIds !== []) {
                $this->applyOverlap($group, 'ev.reference_ids', $referenceIds);
            }

            foreach ($authorTerms as $term) {
                $group->orWhere('ev.reference_author_names', 'ilike', '%'.$term.'%');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyAudiences(Builder $query, array $filters): void
    {
        $gender = $filters['gender'] ?? null;

        if (is_string($gender) && $gender !== '') {
            $this->applyOverlap($query, 'ev.genders', [$gender]);
        }

        $ageGroups = $this->stringList($filters['age_group'] ?? null);

        if ($ageGroups !== []) {
            $this->applyOverlap($query, 'ev.age_groups', $ageGroups);
        }

        $childrenAllowed = $this->normalizeBoolean($filters['children_allowed'] ?? null);

        if ($childrenAllowed !== null) {
            $query->whereRaw('ev.children_flags @> ?::jsonb', [json_encode([$childrenAllowed], JSON_THROW_ON_ERROR)]);
        }

        $isMuslimOnly = $this->normalizeBoolean($filters['is_muslim_only'] ?? null);

        if ($isMuslimOnly !== null) {
            $query->where('ev.is_muslim_only', $isMuslimOnly);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyText(Builder $query, ?string $normalizedQuery, bool $fuzzy, array $filters): void
    {
        if ($normalizedQuery === null || $normalizedQuery === '') {
            return;
        }

        if ($fuzzy) {
            $normalized = StringSimilarity::normalize($normalizedQuery);
            $query->whereRaw(
                'strict_word_similarity(?, lower(ev.effective_title)) >= ?',
                [$normalized, $this->fuzzyMatcher->rankThreshold($normalized)],
            );

            return;
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim($normalizedQuery)) ?? '';
        $tokens = array_values(array_filter(explode(' ', $collapsed), static fn (string $token): bool => $token !== ''));
        $patterns = array_values(array_unique([
            '%'.$collapsed.'%',
            '%'.str_replace(' ', '%', $collapsed).'%',
            ...array_map(static fn (string $token): string => '%'.$token.'%', array_filter($tokens, static fn (string $token): bool => mb_strlen($token) >= 3)),
        ]));

        $columns = ['ev.title_search_text'];

        if (($filters['search_include_institutions'] ?? true) !== false) {
            $columns[] = 'ev.institution_search_text';
        }

        if (($filters['search_include_persons'] ?? true) !== false) {
            $columns[] = 'ev.key_people_names';
        }

        if (($filters['search_include_references'] ?? true) !== false) {
            $columns[] = 'ev.reference_search_text';
        }

        $query->where(function (Builder $text) use ($patterns, $columns): void {
            foreach ($columns as $column) {
                foreach ($patterns as $pattern) {
                    $text->orWhere($column, 'ilike', $pattern);
                }
            }
        });
    }

    private function applyNearby(Builder $query, float $latitude, float $longitude, ?float $radiusKm): void
    {
        $query->whereIn('event_occurrence_discovery.delivery_mode', [EventFormat::InPerson->value, EventFormat::Hybrid->value])
            ->whereRaw(
                'ST_DWithin(event_occurrence_discovery.location_point, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, ?, false)',
                [$longitude, $latitude, ($radiusKm ?? 15) * 1000],
            )
            ->selectRaw(
                'ST_Distance(event_occurrence_discovery.location_point, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, false) / 1000.0 as distance_km',
                [$longitude, $latitude],
            );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applySort(
        Builder $query,
        string $sort,
        ?string $normalizedQuery,
        bool $fuzzy,
        bool $hasCoordinates,
        ?float $latitude,
        ?float $longitude,
        array $filters,
    ): void {
        $direction = $this->normalizeTimeScope($filters['time_scope'] ?? null) === 'past' ? 'desc' : 'asc';

        if ($hasCoordinates && $sort === 'distance' && $latitude !== null && $longitude !== null) {
            $query->orderByRaw(
                'event_occurrence_discovery.location_point <-> ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography asc',
                [$longitude, $latitude],
            );
        } elseif ($sort === 'relevance' && $normalizedQuery !== null && $normalizedQuery !== '') {
            if ($fuzzy) {
                $query->orderByRaw(
                    'strict_word_similarity(?, lower(ev.effective_title)) desc',
                    [StringSimilarity::normalize($normalizedQuery)],
                );
            } else {
                $query->orderByRaw(
                    'CASE WHEN event_occurrence_discovery.effective_title ILIKE ? THEN 0 WHEN ev.effective_title ILIKE ? THEN 1 ELSE 2 END',
                    ['%'.$normalizedQuery.'%', '%'.$normalizedQuery.'%'],
                );
            }
        } elseif ($sort === 'popular') {
            $bookmarksTable = (new Bookmark)->getTable();
            $query->orderBy(
                DB::table($bookmarksTable)
                    ->selectRaw('count(*)')
                    ->whereColumn($bookmarksTable.'.bookmarkable_id', 'ev.event_id')
                    ->where($bookmarksTable.'.bookmarkable_type', 'event')
                    ->where($bookmarksTable.'.status', BookmarkStatus::Active->value),
                'desc',
            );
        }

        $query->orderBy('event_occurrence_discovery.starts_at', $direction)
            ->orderBy('event_occurrence_discovery.effective_title', $direction)
            ->orderBy('event_occurrence_discovery.occurrence_id', $direction);
    }

    /**
     * @param  'ev.language_codes'|'ev.domain_term_ids'|'ev.discipline_term_ids'|'ev.source_term_ids'|'ev.issue_term_ids'|'ev.category_term_ids'|'ev.speaker_person_ids'|'ev.key_people_roles'|'ev.person_in_charge_ids'|'ev.moderator_ids'|'ev.imam_ids'|'ev.khatib_ids'|'ev.bilal_ids'|'ev.reference_ids'|'ev.genders'|'ev.age_groups'  $column
     * @param  list<string>  $values
     */
    private function applyOverlap(Builder $query, string $column, array $values): void
    {
        if ($values === []) {
            return;
        }

        $fragment = match ($column) {
            'ev.language_codes' => '(ev.language_codes @> ?::jsonb OR (?::jsonb @> ev.language_codes AND ev.language_codes <> \'[]\'::jsonb))',
            'ev.domain_term_ids' => '(ev.domain_term_ids @> ?::jsonb OR (?::jsonb @> ev.domain_term_ids AND ev.domain_term_ids <> \'[]\'::jsonb))',
            'ev.discipline_term_ids' => '(ev.discipline_term_ids @> ?::jsonb OR (?::jsonb @> ev.discipline_term_ids AND ev.discipline_term_ids <> \'[]\'::jsonb))',
            'ev.source_term_ids' => '(ev.source_term_ids @> ?::jsonb OR (?::jsonb @> ev.source_term_ids AND ev.source_term_ids <> \'[]\'::jsonb))',
            'ev.issue_term_ids' => '(ev.issue_term_ids @> ?::jsonb OR (?::jsonb @> ev.issue_term_ids AND ev.issue_term_ids <> \'[]\'::jsonb))',
            'ev.category_term_ids' => '(ev.category_term_ids @> ?::jsonb OR (?::jsonb @> ev.category_term_ids AND ev.category_term_ids <> \'[]\'::jsonb))',
            'ev.speaker_person_ids' => '(ev.speaker_person_ids @> ?::jsonb OR (?::jsonb @> ev.speaker_person_ids AND ev.speaker_person_ids <> \'[]\'::jsonb))',
            'ev.key_people_roles' => '(ev.key_people_roles @> ?::jsonb OR (?::jsonb @> ev.key_people_roles AND ev.key_people_roles <> \'[]\'::jsonb))',
            'ev.person_in_charge_ids' => '(ev.person_in_charge_ids @> ?::jsonb OR (?::jsonb @> ev.person_in_charge_ids AND ev.person_in_charge_ids <> \'[]\'::jsonb))',
            'ev.moderator_ids' => '(ev.moderator_ids @> ?::jsonb OR (?::jsonb @> ev.moderator_ids AND ev.moderator_ids <> \'[]\'::jsonb))',
            'ev.imam_ids' => '(ev.imam_ids @> ?::jsonb OR (?::jsonb @> ev.imam_ids AND ev.imam_ids <> \'[]\'::jsonb))',
            'ev.khatib_ids' => '(ev.khatib_ids @> ?::jsonb OR (?::jsonb @> ev.khatib_ids AND ev.khatib_ids <> \'[]\'::jsonb))',
            'ev.bilal_ids' => '(ev.bilal_ids @> ?::jsonb OR (?::jsonb @> ev.bilal_ids AND ev.bilal_ids <> \'[]\'::jsonb))',
            'ev.reference_ids' => '(ev.reference_ids @> ?::jsonb OR (?::jsonb @> ev.reference_ids AND ev.reference_ids <> \'[]\'::jsonb))',
            'ev.genders' => '(ev.genders @> ?::jsonb OR (?::jsonb @> ev.genders AND ev.genders <> \'[]\'::jsonb))',
            'ev.age_groups' => '(ev.age_groups @> ?::jsonb OR (?::jsonb @> ev.age_groups AND ev.age_groups <> \'[]\'::jsonb))',
        };

        $encoded = json_encode(array_values($values), JSON_THROW_ON_ERROR);
        $query->whereRaw($fragment, [$encoded, $encoded]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyTimeExpressions(Builder $query, array $filters): void
    {
        $timingMode = $this->normalizeTimingMode($filters['timing_mode'] ?? null);
        $prayerTimes = $this->normalizePrayerTimes($filters['prayer_time'] ?? null);

        if ($timingMode === TimingMode::PrayerRelative->value) {
            $query->whereRaw(
                "EXISTS (SELECT 1 FROM jsonb_array_elements(event_occurrence_discovery.prayer_expressions) AS e WHERE e->>'time_mode' = ?)",
                [TimingMode::PrayerRelative->value],
            );
        } elseif ($timingMode === TimingMode::Absolute->value) {
            $query->whereRaw(
                "NOT EXISTS (SELECT 1 FROM jsonb_array_elements(event_occurrence_discovery.prayer_expressions) AS e WHERE e->>'time_mode' = ?)",
                [TimingMode::PrayerRelative->value],
            );
        }

        if ($prayerTimes !== []) {
            $conditions = [];
            $bindings = [];

            foreach ($prayerTimes as $prayerTime) {
                $enum = EventPrayerTime::tryFrom($prayerTime);

                if (! $enum instanceof EventPrayerTime) {
                    $needle = '%'.mb_strtolower($prayerTime).'%';
                    $conditions[] = "(lower(coalesce(e->>'display_label', '')) LIKE ? OR lower(coalesce(e->>'anchor_code', '')) LIKE ?)";
                    $bindings[] = $needle;
                    $bindings[] = $needle;

                    continue;
                }

                $reference = $enum->toPrayerReference()?->value;
                $labelNeedle = '%'.mb_strtolower($enum->getLabel()).'%';

                if ($reference === null) {
                    $conditions[] = "(lower(coalesce(e->>'display_label', '')) LIKE ?)";
                    $bindings[] = $labelNeedle;

                    continue;
                }

                $offset = $enum->getDefaultOffset();
                $relation = $offset instanceof PrayerOffset && $offset->minutes() < 0 ? 'before' : 'after';

                $conditions[] = "(e->>'relation' = ? AND (e->>'anchor_code' = ? OR lower(coalesce(e->>'display_label', '')) LIKE ?))";
                $bindings[] = $relation;
                $bindings[] = $reference;
                $bindings[] = $labelNeedle;
            }

            $query->whereRaw(
                'EXISTS (SELECT 1 FROM jsonb_array_elements(event_occurrence_discovery.prayer_expressions) AS e WHERE '.implode(' OR ', $conditions).')',
                $bindings,
            );
        }

        $startsTimeFrom = $this->normalizeClock($filters['starts_time_from'] ?? null);
        $startsTimeUntil = $this->normalizeClock($filters['starts_time_until'] ?? null);

        if ($timingMode === TimingMode::Absolute->value && ($startsTimeFrom !== null || $startsTimeUntil !== null)) {
            $timezone = UserDateTimeFormatter::resolveTimezone();
            $localTimeExpression = "to_char(event_occurrence_discovery.starts_at AT TIME ZONE ?, 'HH24:MI')";

            if ($startsTimeFrom !== null && $startsTimeUntil !== null) {
                if ($startsTimeFrom <= $startsTimeUntil) {
                    $query->whereRaw("{$localTimeExpression} >= ?", [$timezone, $startsTimeFrom])
                        ->whereRaw("{$localTimeExpression} <= ?", [$timezone, $startsTimeUntil]);
                } else {
                    $query->where(function (Builder $timeQuery) use ($localTimeExpression, $timezone, $startsTimeFrom, $startsTimeUntil): void {
                        $timeQuery->whereRaw("{$localTimeExpression} >= ?", [$timezone, $startsTimeFrom])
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

    /**
     * @return list<string>
     */
    private function normalizePrayerTimes(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];
        $normalized = [];

        foreach ($values as $prayerTime) {
            if (! is_string($prayerTime)) {
                continue;
            }

            $candidate = mb_strtolower(trim($prayerTime));

            if ($candidate === '') {
                continue;
            }

            $enum = EventPrayerTime::tryFrom($candidate);
            $candidate = $enum instanceof EventPrayerTime ? $enum->value : $candidate;
            $normalized[$candidate] = $candidate;
        }

        return array_values($normalized);
    }

    private function normalizeClock(mixed $value): ?string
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
        } catch (\Throwable) {
            return null;
        }
    }

    private function normalizeTimeScope(mixed $value): string
    {
        return is_string($value) && in_array($value, ['upcoming', 'past', 'all'], true) ? $value : 'upcoming';
    }

    private function normalizeTimingMode(mixed $value): ?string
    {
        return is_string($value) && in_array($value, [TimingMode::Absolute->value, TimingMode::PrayerRelative->value], true) ? $value : null;
    }

    private function normalizeSearchQuery(?string $query): ?string
    {
        if ($query === null) {
            return null;
        }

        $normalized = trim($query);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeText(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeBoolean(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
    }

    /**
     * @return list<string>
     */
    private function uuidList(mixed $value): array
    {
        return array_values(array_filter(
            $this->arrayFilter($value),
            static fn (mixed $candidate): bool => is_string($candidate) && Str::isUuid($candidate),
        ));
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return array_values(array_filter(
            $this->arrayFilter($value),
            static fn (mixed $candidate): bool => is_string($candidate) && $candidate !== '',
        ));
    }

    /**
     * @return list<mixed>
     */
    private function arrayFilter(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }

        $values = is_array($value) ? $value : [$value];

        return array_values(array_filter($values, static fn (mixed $item): bool => $item !== null && $item !== ''));
    }
}
