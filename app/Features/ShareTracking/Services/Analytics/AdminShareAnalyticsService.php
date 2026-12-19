<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services\Analytics;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAffiliateActivityMetrics;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateFactScopeReader;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateReportingIdentity;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\MarkedShareAffiliateIds;
use App\Features\ShareTracking\Queries\ShareMetricReader;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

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

        $affiliateIds = app(MarkedShareAffiliateIds::class)->allMarkedAffiliateIds();

        return [
            'summary' => $this->summary($affiliateIds, $startedAt, $now),
            'provider_breakdown' => $this->providerBreakdown($affiliateIds, $startedAt, $now),
            'top_sharers' => $this->topSharers($affiliateIds, $startedAt, $now, $topSharersLimit),
            'top_links' => $this->topLinks($affiliateIds, $startedAt, $now, $topLinksLimit),
            'recent_visits' => $this->recentVisits($affiliateIds, $startedAt, $now, $recentVisitsLimit),
            'recent_outcomes' => $this->recentOutcomes($affiliateIds, $startedAt, $now, $recentOutcomesLimit),
        ];
    }

    /**
     * @param  list<string>  $ids
     * @return Collection<string, array{code: string, name: string, email: string|null}>
     */
    private function profilesForIds(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        /** @var array<string, AffiliateReportingIdentity> $profiles */
        $profiles = OwnerContext::withOwner(null, static fn (): array => app(ReadAffiliateIdentitiesByMetadata::class)
            ->globalReportingIdentities($ids, [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]));
        $ownerType = (new User)->getMorphClass();
        $ownerIds = [];

        foreach ($profiles as $profile) {
            if ($profile->reference->ownerType === $ownerType && $profile->reference->ownerId !== null) {
                $ownerIds[] = $profile->reference->ownerId;
            }
        }

        $users = User::query()->whereIn('id', array_unique($ownerIds))->get(['id', 'name', 'email'])->keyBy('id');

        return collect($profiles)->map(static function (AffiliateReportingIdentity $profile) use ($users, $ownerType): array {
            $user = $profile->reference->ownerType === $ownerType ? $users->get($profile->reference->ownerId) : null;

            return [
                'code' => $profile->code,
                'name' => $user instanceof User ? $user->name : $profile->name,
                'email' => $user instanceof User ? $user->email : $profile->contactEmail,
            ];
        });
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return ShareAnalyticsSummary
     */
    private function summary(
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
    ): array {
        $linkTable = (new AffiliateLink)->getTable();
        $links = $affiliateIds === [] ? 0 : (int) $this->scopedFacts($linkTable, $affiliateIds, false)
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
            'affiliates' => count($affiliateIds),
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

        $touchpoints = $this->scopedFacts($touchpointTable, $affiliateIds)
            ->whereBetween('touched_at', [$startedAt, $now])
            ->whereNotNull('channel')
            ->where('channel', '!=', '');
        $outbound = (clone $touchpoints)
            ->where('touchpoint_type', 'outbound_share')
            ->selectRaw("channel, 'outbound' AS kind, NULL::text AS outcome, NULL::text AS visitor");
        $visits = (clone $touchpoints)
            ->where('touchpoint_type', 'visit')
            ->selectRaw("channel, 'visit' AS kind, NULL::text AS outcome, NULLIF(visitor_key, '') AS visitor");
        $landings = $this->scopedFacts($attributionTable, $affiliateIds)
            ->where('attribution_type', 'landing')
            ->whereBetween('first_seen_at', [$startedAt, $now])
            ->whereNotNull('channel')
            ->where('channel', '!=', '')
            ->selectRaw("channel, 'landing' AS kind, NULL::text AS outcome, NULLIF(visitor_key, '') AS visitor");
        $conversions = $this->scopedFacts($conversionTable, $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->whereBetween('occurred_at', [$startedAt, $now])
            ->whereNotNull('channel')
            ->where('channel', '!=', '')
            ->selectRaw("channel, 'conversion' AS kind, conversion_type AS outcome, NULL::text AS visitor");

        $facts = $outbound->unionAll($visits)->unionAll($landings)->unionAll($conversions);
        $rows = (new AffiliateTouchpoint)->getConnection()->query()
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
     * @param  list<string>  $affiliateIds
     * @return list<ShareTopSharerRow>
     */
    private function topSharers(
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
        $conversionTable = (new AffiliateConversion)->getTable();

        $linksByAffiliate = $this->scopedFacts($linkTable, $affiliateIds, false)
            ->selectRaw('affiliate_id, COUNT(*) AS links, MAX(updated_at) AS latest_link')
            ->groupBy('affiliate_id');
        $visitsByAffiliate = $this->scopedFacts($touchpointTable, $affiliateIds)
            ->where('touchpoint_type', 'visit')
            ->whereBetween('touched_at', [$startedAt, $now])
            ->selectRaw('affiliate_id, COUNT(*) AS visits, MAX(touched_at) AS latest_visit')
            ->groupBy('affiliate_id');
        $outcomesByAffiliate = $this->scopedFacts($conversionTable, $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->whereBetween('occurred_at', [$startedAt, $now])
            ->selectRaw('affiliate_id, COUNT(*) AS outcomes, MAX(occurred_at) AS latest_outcome')
            ->selectRaw("COUNT(*) FILTER (WHERE conversion_type = 'signup') AS signups")
            ->selectRaw("COUNT(*) FILTER (WHERE conversion_type = 'event_registration') AS event_registrations")
            ->groupBy('affiliate_id');
        $profileTable = (new Affiliate)->getTable();

        $ranked = DB::table("$profileTable as p")
            ->whereIn('p.id', $affiliateIds)
            ->leftJoinSub($linksByAffiliate, 'l', 'l.affiliate_id', '=', 'p.id')
            ->leftJoinSub($visitsByAffiliate, 'v', 'v.affiliate_id', '=', 'p.id')
            ->leftJoinSub($outcomesByAffiliate, 'c', 'c.affiliate_id', '=', 'p.id')
            ->select('p.id')
            ->selectRaw('COALESCE(l.links, 0) AS links, COALESCE(v.visits, 0) AS visits, COALESCE(c.outcomes, 0) AS outcomes')
            ->selectRaw('COALESCE(c.signups, 0) AS signups, COALESCE(c.event_registrations, 0) AS event_registrations')
            ->selectRaw('GREATEST(l.latest_link, v.latest_visit, c.latest_outcome) AS latest_activity')
            ->orderByDesc('outcomes')
            ->orderByDesc('visits')
            ->orderByDesc('links')
            ->orderBy('p.id')
            ->limit($limit)
            ->get();

        $topIds = array_values($ranked->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all());
        if ($topIds === []) {
            return [];
        }

        $profiles = $this->profilesForIds($topIds);
        $browserCounts = OwnerContext::withOwner(null, static fn (): array => app(ReadAffiliateActivityMetrics::class)->distinctVisitorsByDimension($topIds, $startedAt, $now));

        $result = [];

        foreach ($ranked as $row) {
            $id = (string) $row->id;
            $affiliate = $profiles->get($id);

            if ($affiliate === null) {
                continue;
            }

            $result[] = [
                'affiliate_id' => $id,
                'affiliate_code' => $affiliate['code'],
                'user_name' => $affiliate['name'],
                'user_email' => $affiliate['email'],
                'links' => (int) $row->links,
                'visits' => (int) $row->visits,
                'distinct_browsers' => $browserCounts[$id] ?? 0,
                'outcomes' => (int) $row->outcomes,
                'signups' => (int) $row->signups,
                'event_registrations' => (int) $row->event_registrations,
                'last_activity_at' => $row->latest_activity === null ? null : CarbonImmutable::parse($row->latest_activity, 'UTC')->toDateTimeString(),
            ];
        }

        return $result;
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return list<ShareTopLinkRow>
     */
    private function topLinks(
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
        $conversionTable = (new AffiliateConversion)->getTable();

        $touchpoints = $this->scopedFacts($touchpointTable, $affiliateIds)
            ->whereBetween('touched_at', [$startedAt, $now])
            ->whereIn('touchpoint_type', ['visit', 'outbound_share'])
            ->select('affiliate_id', 'affiliate_link_id')
            ->selectRaw("COUNT(*) FILTER (WHERE touchpoint_type = 'visit') AS visits")
            ->selectRaw("COUNT(*) FILTER (WHERE touchpoint_type = 'outbound_share') AS outbound_shares")
            ->groupBy('affiliate_id', 'affiliate_link_id');
        $conversions = $this->scopedFacts($conversionTable, $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->whereBetween('occurred_at', [$startedAt, $now])
            ->select('affiliate_id', 'affiliate_link_id')
            ->selectRaw('COUNT(*) AS outcomes')
            ->groupBy('affiliate_id', 'affiliate_link_id');

        $links = $this->scopedFacts($linkTable, $affiliateIds, false, 'l')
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
        if ($linkIds === []) {
            return [];
        }

        $browserCounts = OwnerContext::withOwner(null, static fn (): array => app(ReadAffiliateActivityMetrics::class)->distinctVisitorsByDimension($affiliateIds, $startedAt, $now, $linkIds));
        $profileIds = array_values($links->pluck('affiliate_id')->map(static fn (mixed $id): string => (string) $id)->unique()->all());
        $affiliatesById = $this->profilesForIds($profileIds);

        return array_values($links
            ->map(function (stdClass $link) use ($affiliatesById, $browserCounts): array {
                $affiliate = $affiliatesById->get($link->affiliate_id);

                return [
                    'link_id' => (string) $link->id,
                    'title_snapshot' => $link->subject_title_snapshot,
                    'subject_type' => $link->subject_type ?: 'page',
                    'destination_url' => (string) $link->destination_url,
                    'affiliate_code' => $affiliate['code'] ?? null,
                    'sharer_name' => $affiliate['name'] ?? null,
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
     * @param  list<string>  $affiliateIds
     * @return list<ShareRecentVisitRow>
     */
    private function recentVisits(
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
        int $limit,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        $visits = $this->scopedFacts((new AffiliateTouchpoint)->getTable(), $affiliateIds)
            ->where('touchpoint_type', 'visit')
            ->whereBetween('touched_at', [$startedAt, $now])
            ->select('affiliate_id', 'subject_type', 'channel', 'touched_at')
            ->selectRaw("metadata->>'visit_kind' AS visit_kind")
            ->orderByDesc('touched_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $ids = array_values($visits->pluck('affiliate_id')->map(static fn (mixed $id): string => (string) $id)->unique()->all());
        $affiliates = $this->profilesForIds($ids);

        return array_values($visits->map(function (stdClass $visit) use ($affiliates): array {
            $affiliate = $affiliates->get($visit->affiliate_id);

            return [
                'subject' => str((string) ($visit->subject_type ?? 'page'))->headline()->toString(),
                'provider' => $this->providerLabel((string) ($visit->channel ?? 'direct')),
                'visit_kind' => str(is_string($visit->visit_kind) && $visit->visit_kind !== '' ? $visit->visit_kind : 'visit')->replace('_', ' ')->headline()->toString(),
                'channel' => is_string($visit->channel) && $visit->channel !== '' ? $visit->channel : null,
                'sharer_name' => $affiliate['name'] ?? null,
                'occurred_at' => $visit->touched_at === null ? null : CarbonImmutable::parse($visit->touched_at, 'UTC')->toDateTimeString(),
            ];
        })->all());
    }

    /**
     * @param  list<string>  $affiliateIds
     * @return list<ShareRecentOutcomeRow>
     */
    private function recentOutcomes(
        array $affiliateIds,
        CarbonImmutable $startedAt,
        CarbonImmutable $now,
        int $limit,
    ): array {
        if ($affiliateIds === []) {
            return [];
        }

        $outcomes = $this->scopedFacts((new AffiliateConversion)->getTable(), $affiliateIds)
            ->whereIn('status', ShareMetricReader::VALID_STATUSES)
            ->whereBetween('occurred_at', [$startedAt, $now])
            ->select('affiliate_id', 'conversion_type', 'subject_type', 'subject_title_snapshot', 'occurred_at')
            ->orderByDesc('occurred_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $ids = array_values($outcomes->pluck('affiliate_id')->map(static fn (mixed $id): string => (string) $id)->unique()->all());
        $affiliates = $this->profilesForIds($ids);

        return array_values($outcomes->map(function (stdClass $conversion) use ($affiliates): array {
            $affiliate = $affiliates->get($conversion->affiliate_id);

            return [
                'conversion_type' => str((string) $conversion->conversion_type)->replace('_', ' ')->headline()->toString(),
                'subject_type' => str((string) ($conversion->subject_type ?? 'page'))->headline()->toString(),
                'title_snapshot' => (string) ($conversion->subject_title_snapshot ?: config('app.name')),
                'sharer_name' => $affiliate['name'] ?? null,
                'occurred_at' => $conversion->occurred_at === null ? null : CarbonImmutable::parse($conversion->occurred_at, 'UTC')->toDateTimeString(),
            ];
        })->all());
    }

    /** @param  list<string>  $affiliateIds */
    private function scopedFacts(string $table, array $affiliateIds, bool $matchOwner = true, ?string $alias = null): Builder
    {
        $query = DB::table($alias === null ? $table : "$table as $alias");

        return OwnerContext::withOwner(null, static fn (): Builder => app(AffiliateFactScopeReader::class)
            ->restrict($query, $alias ?? $table, $affiliateIds, $matchOwner));
    }

    private function providerLabel(string $provider): string
    {
        return match ($provider) {
            'threads' => 'Threads',
            default => str($provider)->replace('_', ' ')->headline()->toString(),
        };
    }
}
