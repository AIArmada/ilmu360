<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services\Analytics;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAffiliateActivityMetrics;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\Queries\ReadAffiliateConversionMetrics;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScopeReader;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\Data\ShareTrackingLinkData;
use App\Features\ShareTracking\Api\Data\ShareTrackingOutcomeData;
use App\Features\ShareTracking\Api\Data\ShareTrackingVisitData;
use App\Features\ShareTracking\Queries\ShareMetricReader;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\ShareProfileScope;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use stdClass;

final readonly class AffiliatesShareTrackingAnalyticsService
{
    public function __construct(
        private AffiliatesShareTrackingService $shareTrackingService,
    ) {}

    /**
     * @return array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int,
     *     total_outcomes: int
     * }
     */
    public function summaryForUser(User $user): array
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return $this->emptySummary();
        }

        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return $this->emptySummary();
        }

        $start = $this->reportingStart();

        if (! $start instanceof CarbonInterface) {
            return $this->emptySummary();
        }

        $now = now()->utc();
        $activity = app(ReadAffiliateActivityMetrics::class);
        $conversions = app(ReadAffiliateConversionMetrics::class);
        [$touchpoints, $browsers, $conversionCounts] = OwnerContext::withOwner(
            $user,
            static fn (): array => [
                $activity->touchpointCounts($affiliateIds, $start, $now),
                $activity->distinctVisitors($affiliateIds, $start, $now),
                $conversions->counts($affiliateIds, $start, $now),
            ],
        );

        $counts = [];

        foreach ($conversionCounts as $count) {
            if (in_array($count['status'], ShareMetricReader::VALID_STATUSES, true)) {
                $counts[$count['type']] = ($counts[$count['type']] ?? 0) + $count['count'];
            }
        }

        return [
            'outbound_shares' => $touchpoints['outbound_share'] ?? 0,
            'visits' => $touchpoints['visit'] ?? 0,
            'distinct_browsers' => $browsers,
            'signups' => $counts['signup'] ?? 0,
            'event_registrations' => $counts['event_registration'] ?? 0,
            'event_checkins' => $counts['event_checkin'] ?? 0,
            'event_submissions' => $counts['event_submission'] ?? 0,
            'total_outcomes' => array_sum($counts),
        ];
    }

    /**
     * @return Collection<int, array{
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
     * }>
     */
    public function providerBreakdownForUser(User $user): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return collect();
        }

        $outboundShares = $this->outboundSharesQuery($user, $affiliateIds);
        $visits = $this->visitTouchpointsQuery($user, $affiliateIds);
        $conversions = $this->conversionsQuery($user, $affiliateIds);
        $attributions = $this->landingAttributionsQuery($user, $affiliateIds);

        return $this->providerBreakdown($outboundShares, $visits, $conversions, $attributions);
    }

    /**
     * @return Collection<int, ShareTrackingLinkData>
     */
    public function linksForUser(
        User $user,
        string $sort = 'recent',
        ?string $subjectType = null,
        string $status = 'all',
        string $outcomeType = 'all',
        ?int $limit = null,
    ): Collection {
        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return collect();
        }

        $query = $this->orderedLinks($user, $affiliateIds, $sort, $subjectType, $status, $outcomeType);

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get()->map($this->mapLinkRow(...));
    }

    /** @return LengthAwarePaginator<int, ShareTrackingLinkData> */
    public function paginateLinksForUser(User $user, string $sort, ?string $subjectType, string $status, string $outcomeType, int $page, int $perPage, string $pageName, string $path): LengthAwarePaginator
    {
        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return new LengthAwarePaginator(collect(), 0, $perPage, $page, ['pageName' => $pageName, 'path' => $path]);
        }

        $query = $this->orderedLinks($user, $affiliateIds, $sort, $subjectType, $status, $outcomeType);
        $total = (clone $query)->reorder()->count();
        $items = $query->forPage($page, $perPage)->get()->map($this->mapLinkRow(...));

        return new LengthAwarePaginator($items, $total, $perPage, $page, ['pageName' => $pageName, 'path' => $path]);
    }

    /** @return Collection<int, stdClass> */
    public function subjectMetricsForUser(User $user, ?int $limit = null): Collection
    {
        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return collect();
        }

        $query = $this->linkMetricsQuery($user, $affiliateIds, 'all')
            ->selectRaw('COUNT(*) AS links, SUM(visits_count) AS visits, SUM(signups_count) AS signups, SUM(registrations_count) AS event_registrations, SUM(checkins_count) AS event_checkins, SUM(submissions_count) AS event_submissions, SUM(outcomes_count) AS total_outcomes');

        if ($limit === null) {
            return $query->addSelect('subject_type')->groupBy('subject_type')->orderByDesc('visits')->orderBy('subject_type')->get();
        }

        return $query->addSelect('subject_key')
            ->selectRaw('(array_agg(subject_type ORDER BY latest_activity_at DESC NULLS LAST, id))[1] AS subject_type, (array_agg(title_snapshot ORDER BY latest_activity_at DESC NULLS LAST, id))[1] AS title_snapshot')
            ->groupBy('subject_key')
            ->orderByDesc('total_outcomes')
            ->orderByDesc('visits')
            ->orderByDesc('event_checkins')
            ->orderByDesc('event_registrations')
            ->orderBy('subject_key')
            ->limit($limit)
            ->get();
    }

    /** @param  list<string>  $affiliateIds */
    private function orderedLinks(User $user, array $affiliateIds, string $sort, ?string $subjectType, string $status, string $outcomeType): QueryBuilder
    {
        $query = $this->linkMetricsQuery($user, $affiliateIds, $outcomeType);

        if (filled($subjectType) && $subjectType !== 'all') {
            $query->where('subject_type', $subjectType);
        }

        if (filled($outcomeType) && $outcomeType !== 'all') {
            $query->where('matching_outcomes', '>', 0);
        }

        $cutoff = now()->subDays((int) config('share-tracking.ttl_days', 30));

        if ($status === 'active') {
            $query->where('latest_activity_at', '>=', $cutoff);
        } elseif ($status !== 'all') {
            $query->where(fn (QueryBuilder $filter) => $filter->whereNull('latest_activity_at')->orWhere('latest_activity_at', '<', $cutoff));
        }

        $column = match ($sort) {
            'visits' => 'visits_count',
            'signups' => 'signups_count',
            'registrations' => 'registrations_count',
            'checkins' => 'checkins_count',
            'submissions' => 'submissions_count',
            default => null,
        };

        if ($column !== null) {
            $query->orderByDesc($column);
        }

        return $query->orderByRaw('latest_activity_at DESC NULLS LAST')->orderBy('id');
    }

    /** @param  list<string>  $affiliateIds */
    private function linkMetricsQuery(User $user, array $affiliateIds, string $outcomeType): QueryBuilder
    {
        $model = new AffiliateLink;
        $links = $this->authorizedLinks($user, $affiliateIds)
            ->toBase()
            ->select(['id', 'affiliate_id', 'subject_id', 'destination_url'])
            ->selectRaw("COALESCE(NULLIF(subject_type, ''), 'page') AS subject_type, COALESCE(NULLIF(subject_key, ''), 'page:unknown') AS subject_key, COALESCE(NULLIF(subject_title_snapshot, ''), ?) AS title_snapshot", [(string) config('app.name')]);
        $connection = $model->getConnection();
        $query = $connection->query()->fromSub($links, 'l')->select('l.*');

        if (! ShareTrackingMeasurement::isConfigured()) {
            $query->selectRaw('0 AS outbound_shares, 0 AS visits_count, 0 AS outcomes_count, 0 AS signups_count, 0 AS registrations_count, 0 AS checkins_count, 0 AS submissions_count, 0 AS matching_outcomes, NULL::timestamptz AS last_shared_at, NULL::timestamptz AS latest_visit_at, NULL::timestamptz AS latest_outcome_at, NULL::timestamptz AS latest_activity_at');
        } else {
            $outbound = $this->outboundSharesQuery($user, $affiliateIds)->toBase()
                ->whereNotNull('affiliate_link_id')
                ->select('affiliate_id', 'affiliate_link_id')
                ->selectRaw('COUNT(*) AS total, MAX(touched_at) AS latest_at')
                ->groupBy('affiliate_id', 'affiliate_link_id');
            $visits = $this->visitTouchpointsQuery($user, $affiliateIds)->toBase()
                ->whereNotNull('affiliate_link_id')
                ->select('affiliate_id', 'affiliate_link_id')
                ->selectRaw('COUNT(*) AS total, MAX(touched_at) AS latest_at')
                ->groupBy('affiliate_id', 'affiliate_link_id');
            $outcomes = $this->conversionsQuery($user, $affiliateIds)->toBase()
                ->whereNotNull('affiliate_link_id')
                ->select('affiliate_id', 'affiliate_link_id')
                ->selectRaw("COUNT(*) AS total, COUNT(*) FILTER (WHERE conversion_type = 'signup') AS signups, COUNT(*) FILTER (WHERE conversion_type = 'event_registration') AS registrations, COUNT(*) FILTER (WHERE conversion_type = 'event_checkin') AS checkins, COUNT(*) FILTER (WHERE conversion_type = 'event_submission') AS submissions, COUNT(*) FILTER (WHERE conversion_type = ?) AS matching, MAX(occurred_at) AS latest_at", [$outcomeType])
                ->groupBy('affiliate_id', 'affiliate_link_id');

            $query->leftJoinSub($outbound, 's', static fn (JoinClause $join) => $join->on('s.affiliate_link_id', '=', 'l.id')->on('s.affiliate_id', '=', 'l.affiliate_id'))
                ->leftJoinSub($visits, 'v', static fn (JoinClause $join) => $join->on('v.affiliate_link_id', '=', 'l.id')->on('v.affiliate_id', '=', 'l.affiliate_id'))
                ->leftJoinSub($outcomes, 'c', static fn (JoinClause $join) => $join->on('c.affiliate_link_id', '=', 'l.id')->on('c.affiliate_id', '=', 'l.affiliate_id'))
                ->selectRaw('COALESCE(s.total, 0) AS outbound_shares, COALESCE(v.total, 0) AS visits_count, COALESCE(c.total, 0) AS outcomes_count, COALESCE(c.signups, 0) AS signups_count, COALESCE(c.registrations, 0) AS registrations_count, COALESCE(c.checkins, 0) AS checkins_count, COALESCE(c.submissions, 0) AS submissions_count, COALESCE(c.matching, 0) AS matching_outcomes, s.latest_at AS last_shared_at, v.latest_at AS latest_visit_at, c.latest_at AS latest_outcome_at, GREATEST(s.latest_at, v.latest_at, c.latest_at) AS latest_activity_at');
        }

        return $connection->query()->fromSub($query, 'link_metrics');
    }

    private function mapLinkRow(stdClass $row): ShareTrackingLinkData
    {
        return new ShareTrackingLinkData(
            id: (string) $row->id,
            backend: 'affiliates',
            subjectType: (string) $row->subject_type,
            subjectId: $this->nullableString($row->subject_id),
            subjectKey: (string) $row->subject_key,
            destinationUrl: (string) $row->destination_url,
            canonicalUrl: (string) $row->destination_url,
            titleSnapshot: (string) $row->title_snapshot,
            lastSharedAt: $this->asCarbon($row->last_shared_at),
            outboundShares: (int) $row->outbound_shares,
            visitsCount: (int) $row->visits_count,
            outcomesCount: (int) $row->outcomes_count,
            signupsCount: (int) $row->signups_count,
            eventRegistrationsCount: (int) $row->registrations_count,
            eventCheckinsCount: (int) $row->checkins_count,
            eventSubmissionsCount: (int) $row->submissions_count,
            latestVisitAt: $this->asCarbon($row->latest_visit_at),
            latestOutcomeAt: $this->asCarbon($row->latest_outcome_at),
        );
    }

    /**
     * @return Collection<int, ShareTrackingOutcomeData>
     */
    public function recentOutcomesForUser(User $user, int $limit = 12): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return collect();
        }

        return $this->conversionsQuery($user, $affiliateIds)
            ->latest('occurred_at')
            ->limit($limit)
            ->get()
            ->map(fn (AffiliateConversion $conversion): ShareTrackingOutcomeData => $this->mapOutcome($conversion));
    }

    public function findLinkForUser(User $user, string $linkId): ?ShareTrackingLinkData
    {
        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return null;
        }

        $link = $this->authorizedLinks($user, $affiliateIds)
            ->whereKey($linkId)
            ->first();

        if (! $link instanceof AffiliateLink) {
            return null;
        }

        return $this->buildLinkData($user, $link, $affiliateIds, ! ShareTrackingMeasurement::isConfigured());
    }

    public function trackedUrlForUser(User $user, string $linkId): ?string
    {
        $affiliateIds = $this->affiliateIdsForUser($user);

        if ($affiliateIds === []) {
            return null;
        }

        $link = $this->authorizedLinks($user, $affiliateIds)
            ->whereKey($linkId)
            ->first();

        if (! $link instanceof AffiliateLink) {
            return null;
        }

        $owner = (string) $link->affiliate_id === ShareProfileScope::primaryAffiliateId($user) ? $user : null;
        $link->setRelation('trackedLink', OwnerContext::withOwner($owner, fn () => $link->trackedLink()->first()));

        return $this->shareTrackingService->shortUrlForLink($link);
    }

    public function linkDetailReport(User $user, ShareTrackingLinkData $link, int $days = 14, ?string $timezone = null, int $limit = 20): ShareTrackingLinkReport
    {
        $affiliateIds = $this->assertLinkAccess($user, $link);

        $dailyPerformance = $this->dailyPerformanceForLinkWithAccess($user, $link, $affiliateIds, $days, $timezone);

        return new ShareTrackingLinkReport(
            summary: $this->summaryForLinkWithAccess($user, $link, $affiliateIds),
            providerBreakdown: $this->providerBreakdownForLinkWithAccess($user, $link, $affiliateIds),
            dailyPerformance: $dailyPerformance,
            outcomeBreakdown: $this->outcomeBreakdownForLinkWithAccess($user, $link, $affiliateIds),
            recentVisits: $this->recentVisitsForLinkWithAccess($user, $link, $affiliateIds, $limit),
            recentOutcomes: $this->recentOutcomesForLinkWithAccess($user, $link, $affiliateIds, $limit),
            activityWindow: $this->activityWindowForLinkWithAccess($user, $link, $affiliateIds),
        );
    }

    /**
     * @return array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }
     */
    public function summaryForLink(User $user, ShareTrackingLinkData $link): array
    {
        return $this->summaryForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link));
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     outcomes: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int
     * }
     */
    private function summaryForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds): array
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return [
                'outbound_shares' => 0,
                'visits' => 0,
                'distinct_browsers' => 0,
                'outcomes' => 0,
                'signups' => 0,
                'event_registrations' => 0,
                'event_checkins' => 0,
                'event_submissions' => 0,
            ];
        }

        return [
            'outbound_shares' => $link->outboundShares,
            'visits' => $link->visitsCount,
            'distinct_browsers' => $this->distinctBrowsersForLink($user, $link->id, $affiliateIds),
            'outcomes' => $link->outcomesCount,
            'signups' => $link->signupsCount,
            'event_registrations' => $link->eventRegistrationsCount,
            'event_checkins' => $link->eventCheckinsCount,
            'event_submissions' => $link->eventSubmissionsCount,
        ];
    }

    /**
     * @return Collection<int, array{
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
     * }>
     */
    public function providerBreakdownForLink(User $user, ShareTrackingLinkData $link): Collection
    {
        return $this->providerBreakdownForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link));
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Collection<int, array{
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
     * }>
     */
    private function providerBreakdownForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        $outboundShares = $this->outboundSharesQueryForLink($user, $link->id, $affiliateIds);
        $visits = $this->visitTouchpointsQueryForLink($user, $link->id, $affiliateIds);
        $conversions = $this->conversionsQueryForLink($user, $link->id, $affiliateIds);
        $attributions = $this->landingAttributionsQueryForLink($user, $link->id, $affiliateIds);

        return $this->providerBreakdown($outboundShares, $visits, $conversions, $attributions);
    }

    /**
     * @return Collection<int, array{date: string, visits: int, outcomes: int, signups: int, event_registrations: int, event_checkins: int, event_submissions: int}>
     */
    public function dailyPerformanceForLink(User $user, ShareTrackingLinkData $link, int $days = 14, ?string $timezone = null): Collection
    {
        return $this->dailyPerformanceForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link), $days, $timezone);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Collection<int, array{date: string, visits: int, outcomes: int, signups: int, event_registrations: int, event_checkins: int, event_submissions: int}>
     */
    private function dailyPerformanceForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds, int $days = 14, ?string $timezone = null): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        $timezone ??= (string) config('app.timezone', 'UTC');

        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Viewer timezone must be a valid identifier.');
        }

        $today = Carbon::now($tz)->startOfDay();
        $fromDate = $today->copy()->subDays(max($days - 1, 0));
        $fromUtc = $fromDate->copy()->setTimezone('UTC');

        $visits = $this->visitTouchpointsQueryForLink($user, $link->id, $affiliateIds)
            ->where('touched_at', '>=', $fromUtc)
            ->toBase()
            ->selectRaw("timezone(?, touched_at)::date AS local_day, 'visit' AS kind, NULL::text AS conversion_type, COUNT(*) AS total", [$tz->getName()])
            ->groupBy('local_day');

        $outcomes = $this->conversionsQueryForLink($user, $link->id, $affiliateIds)
            ->where('occurred_at', '>=', $fromUtc)
            ->toBase()
            ->selectRaw("timezone(?, occurred_at)::date AS local_day, 'conversion' AS kind, conversion_type, COUNT(*) AS total", [$tz->getName()])
            ->groupBy('local_day', 'conversion_type');

        $dailyRows = $visits->unionAll($outcomes)->get()->groupBy('local_day');

        return collect(range(0, max($days - 1, 0)))
            ->map(function (int $offset) use ($fromDate, $dailyRows): array {
                $date = $fromDate->copy()->addDays($offset)->toDateString();
                $rows = $dailyRows->get($date, collect());
                $dailyOutcomes = $rows->where('kind', 'conversion')->pluck('total', 'conversion_type');

                return [
                    'date' => $date,
                    'visits' => (int) $rows->where('kind', 'visit')->sum('total'),
                    'outcomes' => (int) $dailyOutcomes->sum(),
                    'signups' => (int) $dailyOutcomes->get('signup', 0),
                    'event_registrations' => (int) $dailyOutcomes->get('event_registration', 0),
                    'event_checkins' => (int) $dailyOutcomes->get('event_checkin', 0),
                    'event_submissions' => (int) $dailyOutcomes->get('event_submission', 0),
                ];
            });
    }

    /**
     * @return Collection<int, array{outcome_type: string, label: string, count: int}>
     */
    public function outcomeBreakdownForLink(User $user, ShareTrackingLinkData $link): Collection
    {
        return $this->outcomeBreakdownForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link));
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Collection<int, array{outcome_type: string, label: string, count: int}>
     */
    private function outcomeBreakdownForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        return $this->conversionsQueryForLink($user, $link->id, $affiliateIds)
            ->toBase()
            ->selectRaw('conversion_type, COUNT(*) as total')
            ->groupBy('conversion_type')
            ->pluck('total', 'conversion_type')
            ->map(fn (mixed $total, string $type): array => [
                'outcome_type' => $type,
                'label' => $this->outcomeTypeLabel($type),
                'count' => (int) $total,
            ])
            ->sortByDesc('count')
            ->values();
    }

    /**
     * @return Collection<int, ShareTrackingVisitData>
     */
    public function recentVisitsForLink(User $user, ShareTrackingLinkData $link, int $limit = 20): Collection
    {
        return $this->recentVisitsForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link), $limit);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Collection<int, ShareTrackingVisitData>
     */
    private function recentVisitsForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds, int $limit = 20): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        return $this->visitTouchpointsQueryForLink($user, $link->id, $affiliateIds)
            ->latest('touched_at')
            ->limit($limit)
            ->get()
            ->map(fn (AffiliateTouchpoint $touchpoint): ShareTrackingVisitData => $this->mapVisit($touchpoint));
    }

    /**
     * @return Collection<int, ShareTrackingOutcomeData>
     */
    public function recentOutcomesForLink(User $user, ShareTrackingLinkData $link, int $limit = 20): Collection
    {
        return $this->recentOutcomesForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link), $limit);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Collection<int, ShareTrackingOutcomeData>
     */
    private function recentOutcomesForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds, int $limit = 20): Collection
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return collect();
        }

        return $this->conversionsQueryForLink($user, $link->id, $affiliateIds)
            ->latest('occurred_at')
            ->limit($limit)
            ->get()
            ->map(fn (AffiliateConversion $conversion): ShareTrackingOutcomeData => $this->mapOutcome($conversion));
    }

    /**
     * @return array{
     *     first_seen_at: CarbonInterface|null,
     *     last_visit_at: CarbonInterface|null,
     *     last_outcome_at: CarbonInterface|null,
     *     latest_activity_at: CarbonInterface|null
     * }
     */
    public function activityWindowForLink(User $user, ShareTrackingLinkData $link): array
    {
        return $this->activityWindowForLinkWithAccess($user, $link, $this->assertLinkAccess($user, $link));
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array{
     *     first_seen_at: CarbonInterface|null,
     *     last_visit_at: CarbonInterface|null,
     *     last_outcome_at: CarbonInterface|null,
     *     latest_activity_at: CarbonInterface|null
     * }
     */
    private function activityWindowForLinkWithAccess(User $user, ShareTrackingLinkData $link, array $affiliateIds): array
    {
        if (! ShareTrackingMeasurement::isConfigured()) {
            return [
                'first_seen_at' => null,
                'last_visit_at' => null,
                'last_outcome_at' => null,
                'latest_activity_at' => null,
            ];
        }

        $window = (new AffiliateTouchpoint)->getConnection()->query()
            ->selectSub(
                $this->landingAttributionsQueryForLink($user, $link->id, $affiliateIds)->toBase()->selectRaw('MIN(first_seen_at)'),
                'first_seen_at',
            )
            ->selectSub(
                $this->visitTouchpointsQueryForLink($user, $link->id, $affiliateIds)->toBase()->selectRaw('MAX(touched_at)'),
                'last_visit_at',
            )
            ->selectSub(
                $this->conversionsQueryForLink($user, $link->id, $affiliateIds)->toBase()->selectRaw('MAX(occurred_at)'),
                'last_outcome_at',
            )
            ->first();

        $firstSeen = $window->first_seen_at ?? null;
        $lastVisit = $window->last_visit_at ?? null;
        $lastOutcome = $window->last_outcome_at ?? null;
        $latestActivity = collect([
            $this->asCarbon($firstSeen),
            $this->asCarbon($lastVisit),
            $this->asCarbon($lastOutcome),
            $link->lastSharedAt,
        ])->filter()->sortByDesc(fn (CarbonInterface $value): int => $value->getTimestamp())->first();

        return [
            'first_seen_at' => $this->asCarbon($firstSeen),
            'last_visit_at' => $this->asCarbon($lastVisit),
            'last_outcome_at' => $this->asCarbon($lastOutcome),
            'latest_activity_at' => $latestActivity,
        ];
    }

    /**
     * Read scope for a user: their primary member profile plus every
     * guest profile they actively claimed. Revoked claims (deleted
     * history) are excluded: detached history is never readable.
     *
     * @return list<string>
     */
    private function affiliateIdsForUser(User $user): array
    {
        return ShareProfileScope::affiliateIdsForUser($user);
    }

    /** @return list<string> */
    private function assertLinkAccess(User $user, ShareTrackingLinkData $link): array
    {
        $affiliateIds = $this->affiliateIdsForUser($user);

        abort_unless($this->authorizedLinks($user, $affiliateIds)
            ->whereKey($link->id)
            ->exists(), 404);

        return $affiliateIds;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateLink>
     */
    private function authorizedLinks(User $user, array $affiliateIds): Builder
    {
        $query = AffiliateLink::query()
            ->forAffiliateOwner($user, includeGlobal: true)
            ->whereIn('affiliate_id', $affiliateIds);

        OwnerContext::withOwner($user, static fn () => app(AffiliateFactScopeReader::class)
            ->restrict($query->getQuery(), $query->getModel()->getTable(), $affiliateIds, matchFactOwner: false));

        return $query;
    }

    private function reportingStart(): ?CarbonInterface
    {
        $raw = ShareTrackingMeasurement::reportingStart();

        if ($raw === null) {
            return null;
        }

        try {
            return Carbon::parse($raw, 'UTC');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<string>  $affiliateIds
     * @param  Collection<int, stdClass>|null  $outboundShares
     * @param  Collection<int, stdClass>|null  $visits
     * @param  Collection<int, stdClass>|null  $conversions
     */
    private function buildLinkData(
        User $user,
        AffiliateLink $link,
        array $affiliateIds,
        bool $withholdMeasurements = false,
        ?Collection $outboundShares = null,
        ?Collection $visits = null,
        ?Collection $conversions = null,
    ): ShareTrackingLinkData {
        if ($withholdMeasurements) {
            return new ShareTrackingLinkData(
                id: (string) $link->id,
                backend: 'affiliates',
                subjectType: (string) ($link->subject_type ?: 'page'),
                subjectId: $this->nullableString($link->subject_id),
                subjectKey: (string) ($link->subject_key ?: 'page:unknown'),
                destinationUrl: (string) $link->destination_url,
                canonicalUrl: (string) $link->destination_url,
                titleSnapshot: (string) ($link->subject_title_snapshot ?: config('app.name')),
                lastSharedAt: null,
                outboundShares: 0,
                visitsCount: 0,
                outcomesCount: 0,
                signupsCount: 0,
                eventRegistrationsCount: 0,
                eventCheckinsCount: 0,
                eventSubmissionsCount: 0,
            );
        }

        $outboundShares ??= $this->touchpointLinkTotals($this->outboundSharesQueryForLink($user, $link->id, $affiliateIds));
        $visits ??= $this->touchpointLinkTotals($this->visitTouchpointsQueryForLink($user, $link->id, $affiliateIds));
        $conversions ??= $this->conversionLinkTotals($this->conversionsQueryForLink($user, $link->id, $affiliateIds));

        return new ShareTrackingLinkData(
            id: (string) $link->id,
            backend: 'affiliates',
            subjectType: (string) ($link->subject_type ?: 'page'),
            subjectId: $this->nullableString($link->subject_id),
            subjectKey: (string) ($link->subject_key ?: 'page:unknown'),
            destinationUrl: (string) $link->destination_url,
            canonicalUrl: (string) $link->destination_url,
            titleSnapshot: (string) ($link->subject_title_snapshot ?: config('app.name')),
            lastSharedAt: $this->asCarbon($outboundShares->max('latest_at')),
            outboundShares: (int) $outboundShares->sum('total'),
            visitsCount: (int) $visits->sum('total'),
            outcomesCount: (int) $conversions->sum('total'),
            signupsCount: (int) $conversions->where('conversion_type', 'signup')->sum('total'),
            eventRegistrationsCount: (int) $conversions->where('conversion_type', 'event_registration')->sum('total'),
            eventCheckinsCount: (int) $conversions->where('conversion_type', 'event_checkin')->sum('total'),
            eventSubmissionsCount: (int) $conversions->where('conversion_type', 'event_submission')->sum('total'),
            latestVisitAt: $this->asCarbon($visits->max('latest_at')),
            latestOutcomeAt: $this->asCarbon($conversions->max('latest_at')),
        );
    }

    /**
     * @param  Builder<AffiliateTouchpoint>  $query
     * @return Collection<int, stdClass>
     */
    private function touchpointLinkTotals(Builder $query): Collection
    {
        return $query->toBase()
            ->select('affiliate_link_id')
            ->selectRaw('COUNT(*) AS total, MAX(touched_at) AS latest_at')
            ->groupBy('affiliate_link_id')
            ->get();
    }

    /**
     * @param  Builder<AffiliateConversion>  $query
     * @return Collection<int, stdClass>
     */
    private function conversionLinkTotals(Builder $query): Collection
    {
        return $query->toBase()
            ->select('affiliate_link_id', 'conversion_type')
            ->selectRaw('COUNT(*) AS total, MAX(occurred_at) AS latest_at')
            ->groupBy('affiliate_link_id', 'conversion_type')
            ->get();
    }

    /** @param  list<string>  $affiliateIds */
    private function distinctBrowsersForLink(User $user, string $linkId, array $affiliateIds): int
    {
        $start = $this->reportingStart();

        if (! $start instanceof CarbonInterface) {
            return 0;
        }

        $now = now()->utc();

        return OwnerContext::withOwner($user, static fn (): int => app(ReadAffiliateActivityMetrics::class)
            ->distinctVisitorsByDimension($affiliateIds, $start, $now, [$linkId])[$linkId] ?? 0);
    }

    /**
     * @param  Builder<AffiliateTouchpoint>  $outboundShares
     * @param  Builder<AffiliateTouchpoint>  $visits
     * @param  Builder<AffiliateConversion>  $conversions
     * @param  Builder<AffiliateAttribution>  $attributions
     * @return Collection<int, array{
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
     * }>
     */
    private function providerBreakdown(Builder $outboundShares, Builder $visits, Builder $conversions, Builder $attributions): Collection
    {
        $provider = "COALESCE(NULLIF(channel, ''), 'direct') AS provider";
        $outboundRows = $outboundShares->toBase()
            ->selectRaw("$provider, 'outbound' AS kind, NULL::text AS outcome, NULL::text AS visitor");
        $visitRows = $visits->toBase()
            ->selectRaw("$provider, 'visit' AS kind, NULL::text AS outcome, NULLIF(visitor_key, '') AS visitor");
        $conversionRows = $conversions->toBase()
            ->selectRaw("$provider, 'conversion' AS kind, conversion_type AS outcome, NULL::text AS visitor");
        $landingRows = $attributions->toBase()
            ->selectRaw("$provider, 'landing' AS kind, NULL::text AS outcome, NULLIF(visitor_key, '') AS visitor");

        $facts = $outboundRows->unionAll($visitRows)->unionAll($conversionRows)->unionAll($landingRows);

        $rows = (new AffiliateTouchpoint)->getConnection()->query()
            ->fromSub($facts, 'provider_facts')
            ->select('provider')
            ->selectRaw("COUNT(*) FILTER (WHERE kind = 'outbound') AS outbound_shares")
            ->selectRaw("COUNT(*) FILTER (WHERE kind = 'visit') AS visits")
            ->selectRaw('COUNT(DISTINCT visitor) AS distinct_browsers')
            ->selectRaw("COUNT(*) FILTER (WHERE kind = 'conversion') AS outcomes")
            ->selectRaw("COUNT(*) FILTER (WHERE outcome = 'signup') AS signups")
            ->selectRaw("COUNT(*) FILTER (WHERE outcome = 'event_registration') AS event_registrations")
            ->selectRaw("COUNT(*) FILTER (WHERE outcome = 'event_checkin') AS event_checkins")
            ->selectRaw("COUNT(*) FILTER (WHERE outcome = 'event_submission') AS event_submissions")
            ->groupBy('provider')
            ->orderBy('provider')
            ->get();

        $priority = array_flip($this->shareTrackingService->supportedProviders());

        return $rows
            ->sortBy(fn (stdClass $row): int => $priority[(string) $row->provider] ?? PHP_INT_MAX)
            ->map(function (stdClass $row): array {
                $provider = (string) $row->provider;

                return [
                    'provider' => $provider,
                    'label' => $this->providerLabel($provider),
                    'outbound_shares' => (int) $row->outbound_shares,
                    'visits' => (int) $row->visits,
                    'distinct_browsers' => (int) $row->distinct_browsers,
                    'outcomes' => (int) $row->outcomes,
                    'signups' => (int) $row->signups,
                    'event_registrations' => (int) $row->event_registrations,
                    'event_checkins' => (int) $row->event_checkins,
                    'event_submissions' => (int) $row->event_submissions,
                ];
            })
            ->filter(fn (array $provider): bool => $provider['outbound_shares'] > 0 || $provider['visits'] > 0 || $provider['outcomes'] > 0 || $provider['distinct_browsers'] > 0)
            ->sort(fn (array $left, array $right): int => [
                $right['outcomes'],
                $right['visits'],
                $right['outbound_shares'],
            ] <=> [
                $left['outcomes'],
                $left['visits'],
                $left['outbound_shares'],
            ])
            ->values();
    }

    private function providerLabel(string $provider): string
    {
        return match ($provider) {
            'direct' => __('Direct / unknown'),
            'threads' => 'Threads',
            default => str($provider)->replace('_', ' ')->headline()->toString(),
        };
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateTouchpoint>
     */
    private function outboundSharesQuery(User $user, array $affiliateIds): Builder
    {
        $query = AffiliateTouchpoint::query()
            ->forOwner($user, includeGlobal: true)
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('touchpoint_type', 'outbound_share');

        $query->where('touched_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('touched_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query, $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateTouchpoint>
     */
    private function visitTouchpointsQuery(User $user, array $affiliateIds): Builder
    {
        $query = AffiliateTouchpoint::query()
            ->forOwner($user, includeGlobal: true)
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('touchpoint_type', 'visit');

        $query->where('touched_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('touched_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query, $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateConversion>
     */
    private function conversionsQuery(User $user, array $affiliateIds): Builder
    {
        $query = AffiliateConversion::query()
            ->forOwner($user, includeGlobal: true)
            ->whereIn('affiliate_id', $affiliateIds);

        $query->where('occurred_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('occurred_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query->whereIn('status', ShareMetricReader::VALID_STATUSES), $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateAttribution>
     */
    private function landingAttributionsQuery(User $user, array $affiliateIds): Builder
    {
        $query = AffiliateAttribution::query()
            ->forOwner($user, includeGlobal: true)
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('attribution_type', 'landing');

        $query->where('first_seen_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('first_seen_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query, $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateTouchpoint>
     */
    private function outboundSharesQueryForLink(User $user, string $linkId, array $affiliateIds): Builder
    {
        $query = AffiliateTouchpoint::query()
            ->forOwner($user, includeGlobal: true)
            ->where('touchpoint_type', 'outbound_share')
            ->where('affiliate_link_id', $linkId)
            ->whereIn('affiliate_id', AffiliateLink::query()
                ->forAffiliateOwner($user, includeGlobal: true)
                ->whereKey($linkId)
                ->whereIn('affiliate_id', $affiliateIds)
                ->select('affiliate_id'));

        $query->where('touched_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('touched_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query, $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateTouchpoint>
     */
    private function visitTouchpointsQueryForLink(User $user, string $linkId, array $affiliateIds): Builder
    {
        $query = AffiliateTouchpoint::query()
            ->forOwner($user, includeGlobal: true)
            ->where('touchpoint_type', 'visit')
            ->where('affiliate_link_id', $linkId)
            ->whereIn('affiliate_id', AffiliateLink::query()
                ->forAffiliateOwner($user, includeGlobal: true)
                ->whereKey($linkId)
                ->whereIn('affiliate_id', $affiliateIds)
                ->select('affiliate_id'));

        $query->where('touched_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('touched_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query, $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateConversion>
     */
    private function conversionsQueryForLink(User $user, string $linkId, array $affiliateIds): Builder
    {
        $query = AffiliateConversion::query()
            ->forOwner($user, includeGlobal: true)
            ->where('affiliate_link_id', $linkId)
            ->whereIn('affiliate_id', AffiliateLink::query()
                ->forAffiliateOwner($user, includeGlobal: true)
                ->whereKey($linkId)
                ->whereIn('affiliate_id', $affiliateIds)
                ->select('affiliate_id'));

        $query->where('occurred_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('occurred_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query->whereIn('status', ShareMetricReader::VALID_STATUSES), $user, $affiliateIds);
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return Builder<AffiliateAttribution>
     */
    private function landingAttributionsQueryForLink(User $user, string $linkId, array $affiliateIds): Builder
    {
        $query = AffiliateAttribution::query()
            ->forOwner($user, includeGlobal: true)
            ->where('attribution_type', 'landing')
            ->where('affiliate_link_id', $linkId)
            ->whereIn('affiliate_id', AffiliateLink::query()
                ->forAffiliateOwner($user, includeGlobal: true)
                ->whereKey($linkId)
                ->whereIn('affiliate_id', $affiliateIds)
                ->select('affiliate_id'));

        $query->where('first_seen_at', '<=', now()->utc());

        if ($this->reportingStart() instanceof CarbonInterface) {
            $query->where('first_seen_at', '>=', $this->reportingStart());
        }

        return $this->restrictFacts($query, $user, $affiliateIds);
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $affiliateIds
     * @return Builder<T>
     */
    private function restrictFacts(Builder $query, User $user, array $affiliateIds): Builder
    {
        OwnerContext::withOwner($user, static fn () => app(AffiliateFactScopeReader::class)
            ->restrict($query->getQuery(), $query->getModel()->getTable(), $affiliateIds));

        return $query;
    }

    private function mapOutcome(AffiliateConversion $conversion): ShareTrackingOutcomeData
    {
        return new ShareTrackingOutcomeData(
            id: (string) $conversion->id,
            backend: 'affiliates',
            linkId: $this->nullableString($conversion->affiliate_link_id) ?? '',
            outcomeType: (string) ($conversion->conversion_type ?: 'unknown'),
            subjectType: $conversion->subject_type,
            subjectId: $this->nullableString($conversion->subject_id) ?? $this->nullableString($conversion->subject_key),
            subjectKey: $conversion->subject_key,
            linkTitleSnapshot: $this->nullableString($conversion->subject_title_snapshot),
            occurredAt: $conversion->occurred_at,
        );
    }

    private function mapVisit(AffiliateTouchpoint $touchpoint): ShareTrackingVisitData
    {
        return new ShareTrackingVisitData(
            id: (string) $touchpoint->id,
            backend: 'affiliates',
            linkId: $this->nullableString($touchpoint->affiliate_link_id) ?? '',
            subjectType: $touchpoint->subject_type,
            subjectId: $this->nullableString($touchpoint->subject_id) ?? $this->nullableString($touchpoint->subject_key),
            subjectKey: $touchpoint->subject_key,
            visitKind: $this->nullableString($touchpoint->metadata['visit_kind'] ?? null) ?? 'navigated',
            channel: $this->nullableString($touchpoint->channel),
            occurredAt: $touchpoint->touched_at,
        );
    }

    /** @return non-empty-string|null */
    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function asCarbon(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        if (is_string($value) && $value !== '') {
            return Carbon::parse($value);
        }

        return null;
    }

    /**
     * @return array{
     *     outbound_shares: int,
     *     visits: int,
     *     distinct_browsers: int,
     *     signups: int,
     *     event_registrations: int,
     *     event_checkins: int,
     *     event_submissions: int,
     *     total_outcomes: int
     * }
     */
    private function emptySummary(): array
    {
        return [
            'outbound_shares' => 0,
            'visits' => 0,
            'distinct_browsers' => 0,
            'signups' => 0,
            'event_registrations' => 0,
            'event_checkins' => 0,
            'event_submissions' => 0,
            'total_outcomes' => 0,
        ];
    }

    private function outcomeTypeLabel(string $outcomeType): string
    {
        return match ($outcomeType) {
            'signup' => __('Signups'),
            'event_registration' => __('Event registrations'),
            'event_checkin' => __('Event check-ins'),
            'event_submission' => __('Event submissions'),
            'event_save' => __('Event saves'),
            'event_going' => __('Going responses'),
            'institution_follow' => __('Institution follows'),
            'person_follow' => __('Speaker follows'),
            'series_follow' => __('Series follows'),
            'reference_follow' => __('Reference follows'),
            'saved_search_created' => __('Saved searches created'),
            default => str($outcomeType)->replace('_', ' ')->headline()->toString(),
        };
    }
}
