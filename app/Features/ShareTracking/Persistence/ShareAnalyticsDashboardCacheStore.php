<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Persistence;

use App\Features\ShareTracking\Services\Analytics\AdminShareAnalyticsService;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use Illuminate\Support\Facades\Cache;

/** @phpstan-import-type ShareAnalyticsDashboard from AdminShareAnalyticsService */
final readonly class ShareAnalyticsDashboardCacheStore
{
    /**
     * @return ShareAnalyticsDashboard
     */
    public function get(AdminShareAnalyticsService $analytics): array
    {
        /** @var ShareAnalyticsDashboard $dashboard */
        $dashboard = Cache::remember(
            'filament.share-analytics.dashboard:'.app()->getLocale().':'.(ShareTrackingMeasurement::reportingStart() ?? 'unconfigured').':'.ShareTrackingMeasurement::definitionVersion(),
            now()->addMinute(),
            fn (): array => $analytics->dashboard(),
        );

        return $dashboard;
    }
}
