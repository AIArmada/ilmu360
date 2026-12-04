<?php

declare(strict_types=1);

namespace App\Features\Discovery\Services;

use AIArmada\CommerceSupport\Support\UserDateTimeFormatter;
use App\Features\Discovery\Api\Data\EventDiscoveryCriteria;
use App\Features\Events\Api\Enums\EventAgeGroup;
use App\Features\Events\Api\Enums\EventFormat;
use App\Features\Events\Api\Enums\EventGenderRestriction;
use App\Features\Events\Api\Enums\EventKeyPersonRole;
use App\Platform\Location\SpatialAddressQuery;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Str;

final readonly class EventDiscoveryCriteriaFactory implements \App\Features\Discovery\Api\EventDiscoveryCriteriaBuilder
{
    public function __construct(
        private SpatialAddressQuery $spatialAddressQuery = new SpatialAddressQuery,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function fromSearch(
        ?string $text,
        array $filters,
        int $perPage,
        string $sort,
        ?float $latitude = null,
        ?float $longitude = null,
        ?float $radiusKm = null,
        ?int $page = null,
    ): EventDiscoveryCriteria {
        $normalizedFilters = $this->normalizeFilters($filters);
        $normalizedText = $this->normalizeText($text);
        $startsAfter = $this->parseDate($normalizedFilters['starts_after'] ?? null, false);
        $startsBefore = $this->parseDate($normalizedFilters['starts_before'] ?? null, true);

        return new EventDiscoveryCriteria(
            text: $normalizedText,
            fuzzyEligible: $normalizedText !== null && mb_strlen($normalizedText) >= 3,
            startsAfterUtc: $startsAfter,
            startsBeforeUtc: $startsBefore,
            sort: $sort,
            countryId: $this->uuid($normalizedFilters['country_id'] ?? null),
            stateId: $this->uuid($normalizedFilters['state_id'] ?? null),
            cityId: $this->uuid($normalizedFilters['city_id'] ?? null),
            areaAssignments: $this->normalizeAssignments($normalizedFilters['area_assignments'] ?? []),
            eventFilters: $this->select($normalizedFilters, [
                'status', 'visibility', 'event_format', 'event_category_ids', 'gender', 'age_group',
                'children_allowed', 'time_scope', 'timing_mode', 'prayer_time', 'starts_after',
                'starts_before', 'starts_on_local_date', 'starts_time_from', 'starts_time_until',
                'has_end_time', 'has_event_url', 'has_live_url', 'is_muslim_only',
                'search_include_institutions', 'search_include_persons', 'search_include_references',
            ]),
            relationFilters: $this->select($normalizedFilters, [
                'country_id', 'state_id', 'city_id', 'area_assignments', 'bbox', 'polygon',
                'institution_id', 'venue_id', 'person_ids', 'reference_ids', 'language_codes',
                'person_in_charge_ids', 'person_in_charge_search', 'person_name_search',
                'domain_tag_ids', 'discipline_tag_ids',
                'source_tag_ids', 'issue_tag_ids', 'event_category_ids',
            ]),
            latitude: $latitude,
            longitude: $longitude,
            radiusKm: $radiusKm,
            page: max(1, $page ?? Paginator::resolveCurrentPage()),
            perPage: $perPage,
            requiresDatabaseFiltering: $this->requiresDatabaseFiltering($normalizedFilters),
            filters: $normalizedFilters,
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function normalizeFilters(array $filters): array
    {
        $normalized = [];

        foreach ($filters as $key => $value) {
            if ($key === 'area_assignments') {
                $normalized[$key] = $this->normalizeAssignments($value);
            } elseif ($key === 'bbox') {
                $normalized[$key] = $this->spatialAddressQuery->parseBoundingBox($value);
            } elseif ($key === 'polygon') {
                $normalized[$key] = $this->spatialAddressQuery->normalizePolygonWkt($value);
            } else {
                $normalized[$key] = $this->normalizeValue($value);
            }
        }

        foreach (['country_id', 'state_id', 'city_id', 'institution_id', 'venue_id'] as $key) {
            if (array_key_exists($key, $normalized)) {
                $normalized[$key] = $this->uuid($normalized[$key]);
            }
        }

        foreach (['person_ids', 'reference_ids', 'person_in_charge_ids', 'moderator_ids', 'imam_ids', 'khatib_ids', 'bilal_ids', 'domain_tag_ids', 'discipline_tag_ids', 'source_tag_ids', 'issue_tag_ids', 'event_category_ids'] as $key) {
            if (array_key_exists($key, $normalized)) {
                $normalized[$key] = $this->uuidList($normalized[$key]);
            }
        }

        foreach ([
            'event_format' => array_column(EventFormat::cases(), 'value'),
            'age_group' => array_column(EventAgeGroup::cases(), 'value'),
            'key_person_roles' => array_column(EventKeyPersonRole::cases(), 'value'),
        ] as $key => $allowed) {
            if (array_key_exists($key, $normalized)) {
                $normalized[$key] = array_values(array_intersect($this->stringList($normalized[$key]), $allowed));
            }
        }

        if (array_key_exists('gender', $normalized) && ! in_array($normalized['gender'], array_column(EventGenderRestriction::cases(), 'value'), true)) {
            $normalized['gender'] = null;
        }

        if (array_key_exists('language_codes', $normalized)) {
            $normalized['language_codes'] = array_values(array_filter(
                $this->stringList($normalized['language_codes']),
                static fn (string $code): bool => preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,11}\z/', $code) === 1,
            ));
        }

        foreach (['person_in_charge_search', 'person_name_search', 'starts_time_from', 'starts_time_until'] as $key) {
            if (array_key_exists($key, $normalized)) {
                $normalized[$key] = $this->normalizeText($normalized[$key]);
            }
        }

        if (array_key_exists('matching_event_id', $filters)) {
            $normalized['matching_event_id'] = $this->uuidList($normalized['matching_event_id']);
        }

        return array_filter($normalized, static fn (mixed $value, string|int $key): bool => $key === 'matching_event_id' || ($value !== null && $value !== []), ARRAY_FILTER_USE_BOTH);
    }

    /** @return array<string, string> */
    private function normalizeAssignments(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $assignments = [];

        foreach ($value as $role => $areaId) {
            if (is_string($role) && preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $role) === 1 && is_string($areaId) && Str::isUuid($areaId)) {
                $assignments[$role] = $areaId;
            }
        }

        return $assignments;
    }

    private function normalizeValue(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map($this->normalizeValue(...), $value), static fn (mixed $item): bool => $item !== null));
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? null : $trimmed;
        }

        return $value;
    }

    private function normalizeText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $normalized = trim($value);

        return $normalized === '' ? null : $normalized;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return array_values(array_unique(array_filter(is_array($value) ? $value : [$value], is_string(...))));
    }

    private function uuid(mixed $value): ?string
    {
        return is_string($value) && Str::isUuid($value) ? $value : null;
    }

    /**
     * @return list<string>
     */
    private function uuidList(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];

        return array_values(array_unique(array_filter($values, fn (mixed $item): bool => $this->uuid($item) !== null)));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function select(array $values, array $keys): array
    {
        return array_intersect_key($values, array_flip($keys));
    }

    private function parseDate(mixed $value, bool $endOfDay): ?CarbonImmutable
    {
        $date = UserDateTimeFormatter::parseUserDateToUtc($value, $endOfDay);

        return $date instanceof CarbonImmutable ? $date : ($date?->toImmutable());
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function requiresDatabaseFiltering(array $filters): bool
    {
        return $this->arrayValue($filters['prayer_time'] ?? null) !== []
            || array_key_exists('matching_event_id', $filters)
            || $this->uuidList($filters['saved_event_ids'] ?? null) !== []
            || $this->uuidList($filters['going_event_ids'] ?? null) !== []
            || $this->arrayValue($filters['reference_author_search'] ?? null) !== []
            || $this->normalizeText($filters['person_in_charge_search'] ?? null) !== null
            || $this->normalizeText($filters['person_name_search'] ?? null) !== null
            || $this->normalizeText($filters['starts_time_from'] ?? null) !== null
            || $this->normalizeText($filters['starts_time_until'] ?? null) !== null
            || filled($filters['venue_id'] ?? null)
            || $this->spatialAddressQuery->parseBoundingBox($filters['bbox'] ?? null) !== null
            || $this->spatialAddressQuery->normalizePolygonWkt($filters['polygon'] ?? null) !== null;
    }

    /**
     * @return list<mixed>
     */
    private function arrayValue(mixed $value): array
    {
        return is_array($value) ? array_values($value) : ($value === null ? [] : [$value]);
    }
}
