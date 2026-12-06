<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services\Analytics;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use App\Features\ShareTracking\Queries\ShareMetricReader;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-type ShareAnalyticsSummary array{
 *     affiliates: int,
 *     shared_links: int,
 *     outbound_shares: int,
 *     visits: int,
 *     distinct_browsers: int,
 *     signups: int,
 *     event_registrations: int,
 *     event_checkins: int,
 *     event_submissions: int,
 *     total_outcomes: int
 * }
 * @phpstan-type ShareProviderBreakdownRow array{
 *     provider: string,
 *     label: string,
 *     outbound_shares: int,
 *     visits: int,
 *     distinct_browsers: int,
 *     outcomes: int,
 *     signups: int
 * }
 * @phpstan-type ShareTopSharerRow array{
 *     affiliate_id: string,
 *     affiliate_code: string,
 *     user_name: string,
 *     user_email: string|null,
 *     links: int,
 *     visits: int,
 *     distinct_browsers: int,
 *     outcomes: int,
 *     signups: int,
 *     event_registrations: int,
 *     last_activity_at: string|null
 * }
 * @phpstan-type ShareTopLinkRow array{
 *     link_id: string,
 *     title_snapshot: string|null,
 *     subject_type: string,
 *     destination_url: string,
 *     affiliate_code: string|null,
 *     sharer_name: string|null,
 *     outbound_shares: int,
 *     visits: int,
 *     distinct_browsers: int,
 *     outcomes: int,
 *     last_shared_at: string|null
 * }
 * @phpstan-type ShareRecentVisitRow array{
 *     subject: string,
 *     provider: string,
 *     visit_kind: string,
 *     channel: string|null,
 *     sharer_name: string|null,
 *     occurred_at: string|null
 * }
 * @phpstan-type ShareRecentOutcomeRow array{
 *     conversion_type: string,
 *     subject_type: string,
 *     title_snapshot: string,
 *     sharer_name: string|null,
 *     occurred_at: string|null
 * }
 * @phpstan-type ShareAnalyticsDashboard array{
 *     summary: ShareAnalyticsSummary,
 *     provider_breakdown: list<ShareProviderBreakdownRow>,
 *     top_sharers: list<ShareTopSharerRow>,
 *     top_links: list<ShareTopLinkRow>,
 *     recent_visits: list<ShareRecentVisitRow>,
 *     recent_outcomes: list<ShareRecentOutcomeRow>
 * }
 */
final readonly class AdminShareAnalyticsService
{
    public function __construct(
        private AffiliatesShareTrackingService $shareTrackingService,
        private ShareMetricReader $metricReader,
    ) {}

    /**
     * Staff dashboard over marked share profiles only. The summary uses
     * the SAME bounded definitions as ShareMetricReader (frozen
     * outbound shares, frozen visitor_key browser union, valid-only
     * outcomes, canonical reporting start); detail sections are bounded
     * aggregates plus limit-bounded recent rows — never lifetime
     * collections. Commercial facts never enter this report.
     *
     * @return ShareAnalyticsDashboard
     */
    public function dashboard(
        User $actor,
        int $topSharersLimit = 8,
        int $topLinksLimit = 10,
        int $recentVisitsLimit = 10,
        int $recentOutcomesLimit = 10,
    ): array {
        abort_unless($actor->hasGlobalAdminAccess(), 403);

        if (! ShareTrackingMeasurement::isConfigured()) {
            return [
                'summary' => [
                    'affiliates' => 0,
                    'shared_links' => 0,
                    'outbound_shares' => 0,
                    'visits' => 0,
                    'distinct_browsers' => 0,
                    'signups' => 0,
                    'event_registrations' => 0,
                    'event_checkins' => 0,
                    'event_submissions' => 0,
                    'total_outcomes' => 0,
                ],
                'provider_breakdown' => [],
                'top_sharers' => [],
                'top_links' => [],
                'recent_visits' => [],
                'recent_outcomes' => [],
            ];
        }

        $startedAt = CarbonImmutable::parse((string) ShareTrackingMeasurement::reportingStart(), 'UTC');
        $now = CarbonImmutable::now('UTC');

        // Marker scope: share analytics reads only marked share profiles.
        // Commercial profiles and their facts never enter this report.
        $affiliates = Affiliate::query()->withoutOwnerScope()
            ->whereJsonContains('metadata->'.ShareTrackingProfile::MARKER_KEY, true)
            ->whereIn('metadata->'.ShareTrackingProfile::KIND_KEY, [ShareTrackingProfile::KIND_MEMBER, ShareTrackingProfile::KIND_GUEST])
            ->with('owner')->get()
            ->filter(fn (Affiliate $affiliate): bool => ShareTrackingProfile::isMarked($affiliate))
            ->values();
        $affiliateIds = array_values($affiliates->map(fn (Affiliate $affiliate): string => (string) $affiliate->id)->all());
        $users = $this->usersForAffiliates($affiliates);

        $summary = $this->summary($affiliates, $affiliateIds, $startedAt, $now);

        return [
            'summary' => $summary,
            'provider_breakdown' => $this->providerBreakdown($affiliateIds, $startedAt, $now),
            'top_sharers' => $this->topSharers($affiliates, $users, $affiliateIds, $startedAt, $now, $topSharersLimit),
            'top_links' => $this->topLinks($affiliates, $users, $affiliateIds, $startedAt, $now, $topLinksLimit),
            'recent_visits' => $this->recentVisits($affiliates, $users, $affiliateIds, $startedAt, $recentVisitsLimit),
            'recent_outcomes' => $this->recentOutcomes($affiliates, $users, $affiliateIds, $startedAt, $recentOutcomesLimit),
        ];
    }

    /**
     * @param  Collection<int, Affiliate>  $affiliates
     * @return Collection<string, User>
     */
    private function usersForAffiliates(Collection $affiliates): Collection
    {
        $userIds = $affiliates
            ->map(fn (Affiliate $affiliate): ?string => $this->userIdForAffiliate($affiliate))
            ->filter(fn (mixed $userId): bool => is_string($userId) && $userId !== '')
            ->unique()
            ->values();

        if ($userIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->whereIn('id', $userIds->all())
            ->get()
            ->keyBy('id');
    }

    /**
     * @param  Collection<int, Affiliate>  $affiliates
     * @param  list<string>  $affiliateIds
     * @return ShareAnalyticsSummary
     */
    private function summary(
        Collection $affiliates,
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
    ): array {
        $linkTable = (new AffiliateLink)->getTable();
        $links = $affiliateIds === [] ? 0 : (int) DB::table($linkTable)
            ->whereIn('affiliate_id', $affiliateIds)
            ->count();

        if ($affiliateIds === []) {
            $totals = ['recorded_shares' => 0, 'recorded_visits' => 0, 'distinct_sharing_browsers' => 0];
            $byOutcome = [];
            $valid = 0;
        } else {
            // The same definitions as every other read surface: global
            // marked scope over the full certified window, no daily
            // buckets at this scale.
            $report = $this->metricReader->summarize('UTC', $startedAt, $now, null, [], 36500, false);
            $totals = $report['totals'];
            $byOutcome = $report['by_outcome'];
            $valid = $report['by_category']['valid'];
        }

        return [
            'affiliates' => $affiliates->count(),
            'shared_links' => $links,
            'outbound_shares' => (int) $totals['recorded_shares'],
            'visits' => (int) $totals['recorded_visits'],
            'distinct_browsers' => (int) $totals['distinct_sharing_browsers'],
            'signups' => (int) ($byOutcome['signup'] ?? 0),
            'event_registrations' => (int) ($byOutcome['event_registration'] ?? 0),
            'event_checkins' => (int) ($byOutcome['event_checkin'] ?? 0),
            'event_submissions' => (int) ($byOutcome['event_submission'] ?? 0),
            'total_outcomes' => $valid,
        ];
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return list<ShareProviderBreakdownRow>
     */
    private function providerBreakdown(array $affiliateIds, CarbonImmutable $startedAt, CarbonImmutable $now): array
    {
        if ($affiliateIds === []) {
            return [];
        }

        $touchpointTable = (new AffiliateTouchpoint)->getTable();
        $attributionTable = (new AffiliateAttribution)->getTable();
        $conversionTable = (new AffiliateConversion)->getTable();

        $touchpoints = DB::table($touchpointTable)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereBetween('touched_at', [$startedAt, $now])
            ->whereNotNull('channel')
            ->where('channel', '!=', '');
        $outbound = (clone $touchpoints)
            ->where('touchpoint_type', 'outbound_share')
            ->selectRaw("channel, 'outbound' AS kind, NULL::text AS outcome, NULL::text AS visitor");
        $visits = (clone $touchpoints)
            ->where('touchpoint_type', 'visit')
            ->selectRaw("channel, 'visit' AS kind, NULL::text AS outcome, NULLIF(visitor_key, '') AS visitor");
        $landings = DB::table($attributionTable)
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('attribution_type', 'landing')
            ->whereBetween('first_seen_at', [$startedAt, $now])
            ->whereNotNull('channel')
            ->where('channel', '!=', '')
            ->selectRaw("channel, 'landing' AS kind, NULL::text AS outcome, NULLIF(visitor_key, '') AS visitor");
        $conversions = DB::table($conversionTable)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->whereBetween('occurred_at', [$startedAt, $now])
            ->whereNotNull('channel')
            ->where('channel', '!=', '')
            ->selectRaw("channel, 'conversion' AS kind, conversion_type AS outcome, NULL::text AS visitor");

        $facts = $outbound->unionAll($visits)->unionAll($landings)->unionAll($conversions);
        $rows = $facts->getConnection()->query()
            ->fromSub($facts, 'provider_facts')
            ->select('channel')
            ->selectRaw("COUNT(*) FILTER (WHERE kind = 'outbound') AS outbound_shares")
            ->selectRaw("COUNT(*) FILTER (WHERE kind = 'visit') AS visits")
            ->selectRaw('COUNT(DISTINCT visitor) AS distinct_browsers')
            ->selectRaw("COUNT(*) FILTER (WHERE kind = 'conversion') AS outcomes")
            ->selectRaw("COUNT(*) FILTER (WHERE outcome = 'signup') AS signups")
            ->groupBy('channel')
            ->orderBy('channel')
            ->get();

        $providers = [];

        foreach ($rows as $row) {
            if ((int) $row->outbound_shares === 0 && (int) $row->visits === 0 && (int) $row->outcomes === 0) {
                continue;
            }

            $providers[] = [
                'provider' => (string) $row->channel,
                'label' => $this->providerLabel((string) $row->channel),
                'outbound_shares' => (int) $row->outbound_shares,
                'visits' => (int) $row->visits,
                'distinct_browsers' => (int) $row->distinct_browsers,
                'outcomes' => (int) $row->outcomes,
                'signups' => (int) $row->signups,
            ];
        }

        $priority = array_flip($this->shareTrackingService->supportedProviders());
        usort($providers, static fn (array $left, array $right): int => [
            $right['outcomes'],
            $right['visits'],
            $right['outbound_shares'],
            $priority[$left['provider']] ?? PHP_INT_MAX,
            $left['provider'],
        ] <=> [
            $left['outcomes'],
            $left['visits'],
            $left['outbound_shares'],
            $priority[$right['provider']] ?? PHP_INT_MAX,
            $right['provider'],
        ]);

        return $providers;
    }

    /**
     * @param  Collection<int, Affiliate>  $affiliates
     * @param  Collection<string, User>  $users
     * @param  list<string>  $affiliateIds
     * @return list<ShareTopSharerRow>
     */
    private function topSharers(
        Collection $affiliates,
        Collection $users,
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
        int $limit,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        $linkTable = (new AffiliateLink)->getTable();
        $touchpointTable = (new AffiliateTouchpoint)->getTable();
        $attributionTable = (new AffiliateAttribution)->getTable();
        $conversionTable = (new AffiliateConversion)->getTable();

        $linksByAffiliate = DB::table($linkTable)
            ->selectRaw('affiliate_id, COUNT(*) as total')
            ->whereIn('affiliate_id', $affiliateIds)
            ->groupBy('affiliate_id')
            ->pluck('total', 'affiliate_id')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();

        $visitsByAffiliate = DB::table($touchpointTable)
            ->selectRaw('affiliate_id, COUNT(*) as total')
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('touchpoint_type', 'visit')
            ->where('touched_at', '>=', $startedAt)
            ->where('touched_at', '<=', $now)
            ->groupBy('affiliate_id')
            ->pluck('total', 'affiliate_id')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();

        $outcomesByAffiliate = DB::table($conversionTable)
            ->selectRaw('affiliate_id, COUNT(*) as total')
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->where('occurred_at', '>=', $startedAt)
            ->where('occurred_at', '<=', $now)
            ->groupBy('affiliate_id')
            ->pluck('total', 'affiliate_id')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();

        $ranked = $affiliates
            ->map(fn (Affiliate $affiliate): array => [
                'affiliate' => $affiliate,
                'outcomes' => (int) ($outcomesByAffiliate[(string) $affiliate->id] ?? 0),
                'visits' => (int) ($visitsByAffiliate[(string) $affiliate->id] ?? 0),
                'links' => (int) ($linksByAffiliate[(string) $affiliate->id] ?? 0),
            ])
            ->sort(fn (array $left, array $right): int => [
                $right['outcomes'],
                $right['visits'],
                $right['links'],
            ] <=> [
                $left['outcomes'],
                $left['visits'],
                $left['links'],
            ])
            ->take($limit)
            ->values();

        $topIds = array_values($ranked->map(fn (array $row): string => (string) $row['affiliate']->id)->all());

        $browserCounts = $this->distinctBrowsersByDimension($touchpointTable, $attributionTable, $topIds, $startedAt, $now);
        $signupsByAffiliate = $this->conversionTypeCounts($conversionTable, $topIds, 'signup', $startedAt, $now);
        $registrationsByAffiliate = $this->conversionTypeCounts($conversionTable, $topIds, 'event_registration', $startedAt, $now);

        $latestLinks = DB::table($linkTable)
            ->selectRaw('affiliate_id, MAX(updated_at) as latest')
            ->whereIn('affiliate_id', $topIds)
            ->groupBy('affiliate_id')
            ->pluck('latest', 'affiliate_id')
            ->all();
        $latestVisits = DB::table($touchpointTable)
            ->selectRaw('affiliate_id, MAX(touched_at) as latest')
            ->whereIn('affiliate_id', $topIds)
            ->where('touchpoint_type', 'visit')
            ->where('touched_at', '>=', $startedAt)
            ->groupBy('affiliate_id')
            ->pluck('latest', 'affiliate_id')
            ->all();
        $latestOutcomes = DB::table($conversionTable)
            ->selectRaw('affiliate_id, MAX(occurred_at) as latest')
            ->whereIn('affiliate_id', $topIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->where('occurred_at', '>=', $startedAt)
            ->groupBy('affiliate_id')
            ->pluck('latest', 'affiliate_id')
            ->all();

        return array_values($ranked
            ->map(function (array $row) use (
                $users, $signupsByAffiliate, $registrationsByAffiliate,
                $latestLinks, $latestVisits, $latestOutcomes,
                $browserCounts
            ): array {
                /** @var Affiliate $affiliate */
                $affiliate = $row['affiliate'];
                $id = (string) $affiliate->id;
                $user = $users->get($this->userIdForAffiliate($affiliate));

                $latest = collect([$latestLinks[$id] ?? null, $latestVisits[$id] ?? null, $latestOutcomes[$id] ?? null])
                    ->filter(fn (mixed $value): bool => $value !== null)
                    ->map(fn (mixed $value): CarbonInterface => CarbonImmutable::parse($value, 'UTC'))
                    ->sortByDesc(fn (CarbonInterface $value): int => $value->getTimestamp())
                    ->first();

                return [
                    'affiliate_id' => $affiliate->id,
                    'affiliate_code' => $affiliate->code,
                    'user_name' => $user instanceof User ? $user->name : $affiliate->name,
                    'user_email' => $user instanceof User ? $user->email : $affiliate->contact_email,
                    'links' => $row['links'],
                    'visits' => $row['visits'],
                    'distinct_browsers' => $browserCounts[$id] ?? 0,
                    'outcomes' => $row['outcomes'],
                    'signups' => (int) ($signupsByAffiliate[$id] ?? 0),
                    'event_registrations' => (int) ($registrationsByAffiliate[$id] ?? 0),
                    'last_activity_at' => $latest instanceof CarbonInterface ? $latest->toDateTimeString() : null,
                ];
            })
            ->all());
    }

    /**
     * @param  Collection<int, Affiliate>  $affiliates
     * @param  Collection<string, User>  $users
     * @param  list<string>  $affiliateIds
     * @return list<ShareTopLinkRow>
     */
    private function topLinks(
        Collection $affiliates,
        Collection $users,
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
        int $limit,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        $linkTable = (new AffiliateLink)->getTable();
        $touchpointTable = (new AffiliateTouchpoint)->getTable();
        $attributionTable = (new AffiliateAttribution)->getTable();
        $conversionTable = (new AffiliateConversion)->getTable();

        $touchpoints = DB::table($touchpointTable)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereBetween('touched_at', [$startedAt, $now])
            ->whereIn('touchpoint_type', ['visit', 'outbound_share'])
            ->select('affiliate_id', 'affiliate_link_id')
            ->selectRaw("COUNT(*) FILTER (WHERE touchpoint_type = 'visit') AS visits")
            ->selectRaw("COUNT(*) FILTER (WHERE touchpoint_type = 'outbound_share') AS outbound_shares")
            ->groupBy('affiliate_id', 'affiliate_link_id');
        $conversions = DB::table($conversionTable)
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->whereBetween('occurred_at', [$startedAt, $now])
            ->select('affiliate_id', 'affiliate_link_id')
            ->selectRaw('COUNT(*) AS outcomes')
            ->groupBy('affiliate_id', 'affiliate_link_id');

        $links = DB::table("$linkTable as l")
            ->whereIn('l.affiliate_id', $affiliateIds)
            ->leftJoinSub($touchpoints, 't', static function (JoinClause $join): void {
                $join->on('t.affiliate_link_id', '=', 'l.id')
                    ->on('t.affiliate_id', '=', 'l.affiliate_id');
            })
            ->leftJoinSub($conversions, 'c', static function (JoinClause $join): void {
                $join->on('c.affiliate_link_id', '=', 'l.id')
                    ->on('c.affiliate_id', '=', 'l.affiliate_id');
            })
            ->select('l.id', 'l.affiliate_id', 'l.subject_title_snapshot', 'l.subject_type', 'l.destination_url', 'l.updated_at')
            ->selectRaw('COALESCE(t.visits, 0) AS visits, COALESCE(t.outbound_shares, 0) AS outbound_shares, COALESCE(c.outcomes, 0) AS outcomes')
            ->orderByDesc('outcomes')
            ->orderByDesc('visits')
            ->orderByDesc('outbound_shares')
            ->orderByDesc('l.updated_at')
            ->orderBy('l.id')
            ->limit($limit)
            ->get();

        $linkIds = array_values($links->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
        $browserCounts = $this->distinctBrowsersByDimension($touchpointTable, $attributionTable, $affiliateIds, $startedAt, $now, $linkIds);
        $affiliatesById = $affiliates->keyBy('id');

        return array_values($links
            ->map(function (object $link) use ($affiliatesById, $users, $browserCounts): array {
                $affiliate = $affiliatesById->get($link->affiliate_id);
                $user = $affiliate instanceof Affiliate ? $users->get($this->userIdForAffiliate($affiliate)) : null;

                return [
                    'link_id' => (string) $link->id,
                    'title_snapshot' => $link->subject_title_snapshot,
                    'subject_type' => $link->subject_type ?: 'page',
                    'destination_url' => (string) $link->destination_url,
                    'affiliate_code' => $affiliate?->code,
                    'sharer_name' => $user instanceof User ? $user->name : $affiliate?->name,
                    'outbound_shares' => (int) $link->outbound_shares,
                    'visits' => (int) $link->visits,
                    'distinct_browsers' => $browserCounts[(string) $link->id] ?? 0,
                    'outcomes' => (int) $link->outcomes,
                    'last_shared_at' => $link->updated_at === null ? null : CarbonImmutable::parse($link->updated_at, 'UTC')->toDateTimeString(),
                ];
            })
            ->all());
    }

    /**
     * @param  Collection<int, Affiliate>  $affiliates
     * @param  Collection<string, User>  $users
     * @param  list<string>  $affiliateIds
     * @return list<ShareRecentVisitRow>
     */
    private function recentVisits(
        Collection $affiliates,
        Collection $users,
        array $affiliateIds,
        CarbonImmutable $startedAt,
        int $limit,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        $affiliatesById = $affiliates->keyBy('id');

        return array_values(AffiliateTouchpoint::query()
            ->withoutOwnerScope()
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('touchpoint_type', 'visit')
            ->where('touched_at', '>=', $startedAt)
            ->latest('touched_at')
            ->limit($limit)
            ->get()
            ->map(function (AffiliateTouchpoint $visit) use ($affiliatesById, $users): array {
                $affiliate = $affiliatesById->get($visit->affiliate_id);
                $user = $affiliate instanceof Affiliate ? $users->get($this->userIdForAffiliate($affiliate)) : null;

                $metadata = $visit->metadata;
                $visitKind = is_array($metadata) ? ($metadata['visit_kind'] ?? null) : null;

                return [
                    'subject' => str((string) ($visit->subject_type ?? 'page'))->headline()->toString(),
                    'provider' => $this->providerLabel((string) ($visit->channel ?? 'direct')),
                    'visit_kind' => str(is_string($visitKind) && $visitKind !== '' ? $visitKind : 'visit')->replace('_', ' ')->headline()->toString(),
                    'channel' => is_string($visit->channel) && $visit->channel !== '' ? $visit->channel : null,
                    'sharer_name' => $user instanceof User ? $user->name : $affiliate?->name,
                    'occurred_at' => $visit->touched_at?->toDateTimeString(),
                ];
            })
            ->all());
    }

    /**
     * @param  Collection<int, Affiliate>  $affiliates
     * @param  Collection<string, User>  $users
     * @param  list<string>  $affiliateIds
     * @return list<ShareRecentOutcomeRow>
     */
    private function recentOutcomes(
        Collection $affiliates,
        Collection $users,
        array $affiliateIds,
        CarbonImmutable $startedAt,
        int $limit,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        $affiliatesById = $affiliates->keyBy('id');

        return array_values(AffiliateConversion::query()
            ->withoutOwnerScope()
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->where('occurred_at', '>=', $startedAt)
            ->latest('occurred_at')
            ->limit($limit)
            ->get()
            ->map(function (AffiliateConversion $conversion) use ($affiliatesById, $users): array {
                $affiliate = $affiliatesById->get($conversion->affiliate_id);
                $user = $affiliate instanceof Affiliate ? $users->get($this->userIdForAffiliate($affiliate)) : null;

                return [
                    'conversion_type' => str((string) $conversion->conversion_type)->replace('_', ' ')->headline()->toString(),
                    'subject_type' => str((string) ($conversion->subject_type ?? 'page'))->headline()->toString(),
                    'title_snapshot' => (string) ($conversion->subject_title_snapshot ?: config('app.name')),
                    'sharer_name' => $user instanceof User ? $user->name : $affiliate?->name,
                    'occurred_at' => $conversion->occurred_at?->toDateTimeString(),
                ];
            })
            ->all());
    }

    /**
     * @param  list<string>  $affiliateIds
     * @param  list<string>|null  $linkIds
     * @return array<string, int>
     */
    private function distinctBrowsersByDimension(
        string $touchpointTable,
        string $attributionTable,
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
        ?array $linkIds = null,
    ): array {
        if ($affiliateIds === [] || $linkIds === []) {
            return [];
        }

        $dimension = $linkIds === null ? 'affiliate_id' : 'affiliate_link_id';
        $landingKeys = DB::table($attributionTable)
            ->select($dimension, 'visitor_key')
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('attribution_type', 'landing')
            ->whereBetween('first_seen_at', [$startedAt, $now])
            ->whereNotNull('visitor_key')
            ->where('visitor_key', '!=', '');
        $visitKeys = DB::table($touchpointTable)
            ->select($dimension, 'visitor_key')
            ->whereIn('affiliate_id', $affiliateIds)
            ->where('touchpoint_type', 'visit')
            ->whereBetween('touched_at', [$startedAt, $now])
            ->whereNotNull('visitor_key')
            ->where('visitor_key', '!=', '');

        if ($linkIds !== null) {
            $landingKeys->whereIn('affiliate_link_id', $linkIds);
            $visitKeys->whereIn('affiliate_link_id', $linkIds);
        }

        return DB::query()
            ->fromSub($landingKeys->union($visitKeys), 'browser_union')
            ->select($dimension)
            ->selectRaw('COUNT(*) AS total')
            ->groupBy($dimension)
            ->pluck('total', $dimension)
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return array<string, int>
     */
    private function conversionTypeCounts(
        string $conversionTable,
        array $affiliateIds,
        string $type,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        return DB::table($conversionTable)
            ->selectRaw('affiliate_id, COUNT(*) as total')
            ->whereIn('affiliate_id', $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->where('conversion_type', $type)
            ->where('occurred_at', '>=', $startedAt)
            ->where('occurred_at', '<=', $now)
            ->groupBy('affiliate_id')
            ->pluck('total', 'affiliate_id')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();
    }

    private function userIdForAffiliate(Affiliate $affiliate): ?string
    {
        $owner = $affiliate->owner;

        return $owner instanceof User ? (string) $owner->getAuthIdentifier() : null;
    }

    private function providerLabel(string $provider): string
    {
        return match ($provider) {
            'threads' => 'Threads',
            default => str($provider)->replace('_', ' ')->headline()->toString(),
        };
    }
}
