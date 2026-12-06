<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services\Analytics;

use App\Features\ShareTracking\Api\Data\ShareTrackingOutcomeData;
use App\Features\ShareTracking\Api\Data\ShareTrackingVisitData;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final readonly class ShareTrackingLinkReport
{
    /**
     * @param  array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }  $summary
     * @param  Collection<int, array{
     *     provider: string,
     *     label: string,
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }>  $providerBreakdown
     * @param  Collection<int, array{date: string, visits: int, outcomes: int, signups: int, event_registrations: int, event_checkins: int, event_submissions: int}>  $dailyPerformance
     * @param  Collection<int, array{outcome_type: string, label: string, count: int}>  $outcomeBreakdown
     * @param  Collection<int, ShareTrackingVisitData>  $recentVisits
     * @param  Collection<int, ShareTrackingOutcomeData>  $recentOutcomes
     * @param  array{
     *     first_seen_at: CarbonInterface|null,
     *     last_visit_at: CarbonInterface|null,
     *     last_outcome_at: CarbonInterface|null,
     *     latest_activity_at: CarbonInterface|null
     * }  $activityWindow
     */
    public function __construct(
        public array $summary,
        public Collection $providerBreakdown,
        public Collection $dailyPerformance,
        public Collection $outcomeBreakdown,
        public Collection $recentVisits,
        public Collection $recentOutcomes,
        public array $activityWindow,
    ) {}
}
