<?php

declare(strict_types=1);

namespace App\Features\Events\Services;

use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Signals\Features\Ingestion\Api\BrowserProperty;
use AIArmada\Signals\Features\Ingestion\Api\BrowserPropertyResolver;
use AIArmada\Signals\Features\Ingestion\Models\SignalEvent;
use App\Features\Events\Api\ProductSignalsInsights;
use App\Features\Events\Models\Event;
use App\Features\Events\Models\EventSubmission;
use Illuminate\Support\Collection;

/**
 * @phpstan-import-type ProductSignalsDashboard from ProductSignalsInsights
 */
final readonly class ProductSignalsInsightsService implements ProductSignalsInsights
{
    public function __construct(private BrowserPropertyResolver $properties) {}

    /** @return ProductSignalsDashboard */
    public function dashboard(int $days = 30, int $limit = 5000): array
    {
        $limit = max(1, min(5000, $limit));
        $days = max(1, $days);
        $discoveryEvents = $this->recentDiscoveryEvents($days, $limit);
        $zeroResultEvents = $discoveryEvents->filter(fn (SignalEvent $event): bool => (int) data_get($event->properties, 'result_count', -1) === 0);
        $keyFor = fn (SignalEvent $event): string => data_get($event->properties, 'surface', 'unknown').' · '.implode(',', (array) data_get($event->properties, 'filter_keys', []));
        $zeroResultFilters = $zeroResultEvents->groupBy($keyFor)->map(fn (Collection $group, string $key): array => ['key' => $key, 'count' => $group->count()])->sortByDesc('count')->take(10)->values()->all();

        $searches = $discoveryEvents->count();
        $withResults = $discoveryEvents->filter(fn (SignalEvent $event): bool => (int) data_get($event->properties, 'result_count', 0) > 0)->count();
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
            'zero_result_filters' => array_values($zeroResultFilters),
            'search_to_result' => [
                'searches' => $searches,
                'with_results' => $withResults,
                'rate' => $searches > 0 ? round(($withResults / $searches) * 100, 1) : 0.0,
            ],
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
     * @return Collection<int, SignalEvent>
     */
    private function recentDiscoveryEvents(int $days, int $limit): Collection
    {
        return OwnerContext::withOwner(null, function () use ($days, $limit): Collection {
            $property = $this->properties->resolve();

            if (! $property instanceof BrowserProperty) {
                return new Collection;
            }

            return SignalEvent::query()
                ->where('tracked_property_id', $property->id)
                ->whereNull('owner_type')
                ->whereNull('owner_id')
                ->whereIn('event_name', ['search.executed', 'listing.filtered'])
                ->where('occurred_at', '>=', now()->subDays($days))
                ->latest('occurred_at')
                ->orderByDesc('id')
                ->limit($limit)
                ->get();
        });
    }
}
