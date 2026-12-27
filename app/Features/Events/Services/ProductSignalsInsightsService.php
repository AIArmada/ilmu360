<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsQuery;
use AIArmada\Signals\Features\Ingestion\Api\AnalyticsRead;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use App\Features\Events\Api\ProductSignalsInsights;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * @phpstan-import-type ProductSignalsDashboard from ProductSignalsInsights
 */
final readonly class ProductSignalsInsightsService implements ProductSignalsInsights
{
    /** @var list<string> */
    private const array DISCOVERY_EVENTS = ['search.executed', 'listing.filtered'];

    public function __construct(
        private BrowserPropertyResolver $properties,
        private AnalyticsRead $analytics,
    ) {}

    /** @return ProductSignalsDashboard */
    public function dashboard(int $days = 30, int $limit = 5000): array
    {
        $limit = clamp($limit, 1, 5000);
        $days = clamp($days, 1, 365);
        $discovery = $this->discoveryMetrics($days);
        $durations = EventSubmission::query()
            ->whereNotNull('submitted_at')
            ->whereHas('event', fn ($query) => $query
                ->whereBetween('published_at', [now()->subDays($days), now()])
                ->whereColumn('published_at', '>=', 'event_submissions.submitted_at'))
            ->with('event:id,published_at')
            ->latest('submitted_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'event_id', 'submitted_at'])
            ->map(function (EventSubmission $submission): ?float {
                $publishedAt = $submission->event?->published_at;

                return $publishedAt === null ? null : $submission->submitted_at?->diffInMinutes($publishedAt);
            })
            ->filter(fn (?float $minutes): bool => $minutes !== null && $minutes >= 0)
            ->sort()
            ->values();

        return [
            'zero_result_filters' => $discovery['zero_result_filters'],
            'search_to_result' => $discovery['search_to_result'],
            'moderation_minutes' => [
                'median' => $this->percentile($durations, 0.5),
                'p90' => $this->percentile($durations, 0.9),
            ],
            'imminent_pending' => Event::query()
                ->where('status', 'pending')
                ->whereBetween('starts_at', [now(), now()->addDay()])
                ->count(),
        ];
    }

    /** @param  Collection<int, covariant float>  $values */
    private function percentile(Collection $values, float $percentile): float
    {
        if ($values->isEmpty()) {
            return 0.0;
        }

        $index = (int) ceil($values->count() * $percentile) - 1;

        return round((float) $values->get(max(0, $index)), 1);
    }

    /**
     * @return array{zero_result_filters: list<array{key: string, count: int}>, search_to_result: array{searches: int, with_results: int, rate: float}}
     */
    private function discoveryMetrics(int $days): array
    {
        return OwnerContext::withOwner(null, function () use ($days): array {
            $property = $this->properties->resolve();

            if (! $property instanceof BrowserProperty) {
                return [
                    'zero_result_filters' => [],
                    'search_to_result' => ['searches' => 0, 'with_results' => 0, 'rate' => 0.0],
                ];
            }

            $until = CarbonImmutable::now('UTC')->toDateString();
            $from = CarbonImmutable::now('UTC')->subDays($days)->toDateString();

            $searches = $this->analyticsCount($from, $until, $property->id);
            $withResults = $this->analyticsCount($from, $until, $property->id, [
                ['field' => 'properties.result_count', 'operator' => 'greater_than', 'value' => '0'],
            ]);

            $zeroResultResponse = $this->analytics->query(new AnalyticsQuery(
                from: $from,
                until: $until,
                propertyId: $property->id,
                eventNames: self::DISCOVERY_EVENTS,
                metric: 'count',
                dimensions: ['surface', 'filter_keys'],
                conditions: [
                    ['field' => 'properties.result_count', 'operator' => 'equals', 'value' => '0'],
                ],
                limit: 10,
            ));

            $zeroResultFilters = array_map(
                static function (array $row): array {
                    $surface = $row['dimensions']['surface'] ?? null;
                    $filterKeys = $row['dimensions']['filter_keys'] ?? null;

                    return [
                        'key' => ($surface !== null && $surface !== '' ? $surface : 'unknown').' · '.($filterKeys ?? ''),
                        'count' => (int) ($row['value'] ?? 0),
                    ];
                },
                $zeroResultResponse['rows'],
            );

            return [
                'zero_result_filters' => $zeroResultFilters,
                'search_to_result' => [
                    'searches' => $searches,
                    'with_results' => $withResults,
                    'rate' => $searches > 0 ? round(($withResults / $searches) * 100, 1) : 0.0,
                ],
            ];
        });
    }

    /**
     * @param  list<array{field: string, operator: string, value: string}>  $conditions
     */
    private function analyticsCount(string $from, string $until, string $propertyId, array $conditions = []): int
    {
        $result = $this->analytics->query(new AnalyticsQuery(
            from: $from,
            until: $until,
            propertyId: $propertyId,
            eventNames: self::DISCOVERY_EVENTS,
            metric: 'count',
            dimensions: [],
            conditions: $conditions,
        ));

        return (int) ($result['rows'][0]['value'] ?? 0);
    }
}
