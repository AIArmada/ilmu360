<?php

declare(strict_types=1);

namespace App\Features\Discovery\Api;

final readonly class SearchSignal
{
    /**
     * Normalize a discovery interaction into the exact product-signal payload.
     *
     * @param  array<string, mixed>  $filters
     * @return array{event_name: string, event_category: string, properties: array<string, mixed>}|null
     */
    public static function payload(
        ?string $query,
        array $filters,
        string $surface,
        ?int $resultCount,
    ): ?array {
        $normalizedQuery = $query !== null ? trim($query) : null;
        $allowedFilters = array_fill_keys([...SearchFilterKeys::all(), 'status', 'visibility', 'delivery_mode', 'default_venue_id', 'starts_at_after', 'starts_at_before', 'ends_after', 'ends_before', 'person', 'series', 'lat', 'lng', 'radius_km'], true);
        $normalizedFilters = array_filter(array_intersect_key($filters, $allowedFilters), function (mixed $value): bool {
            if ($value === null || $value === '') {
                return false;
            }

            if (is_array($value)) {
                return $value !== [];
            }

            return true;
        });

        if (($normalizedQuery === null || $normalizedQuery === '') && $normalizedFilters === []) {
            return null;
        }

        $hasQuery = $normalizedQuery !== null && $normalizedQuery !== '';
        $filterKeys = array_keys($normalizedFilters);
        sort($filterKeys, SORT_STRING);

        return [
            'event_name' => $hasQuery ? 'search.executed' : 'listing.filtered',
            'event_category' => $hasQuery ? 'search' : 'discovery',
            'properties' => [
                'interaction_type' => $hasQuery ? 'search' : 'filter',
                'surface' => $surface,
                'filter_keys' => $filterKeys,
                'result_count' => $resultCount,
            ],
        ];
    }
}
