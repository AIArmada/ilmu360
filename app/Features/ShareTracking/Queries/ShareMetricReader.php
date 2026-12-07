<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Queries;

use AIArmada\Affiliates\Features\Attribution\Queries\ReadAffiliateActivityMetrics;
use AIArmada\Affiliates\Features\Conversions\Queries\ReadAffiliateConversionMetrics;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\MarkedShareAffiliateIds;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Services\ShareProfileScope;
use App\Features\ShareTracking\Support\CommittedShareSignal;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Models\User;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Bounded aggregate reader over committed share facts.
 *
 * Every count comes from a frozen authority, never a mutable pointer:
 *
 * - recorded shares: committed outbound_share touchpoints;
 * - browsers: the historical union of frozen visitor_key values over
 *   landing attributions and visit touchpoints — a browser's later
 *   landing can never rewrite an earlier count;
 * - outcomes: conversions in member/global affiliate scope, split into
 *   current-valid versus historical (reversed/rejected) versus unknown
 *   (pending/unrecognized) categories;
 * - unattributed outcomes: frozen receipts with no attribution, reported
 *   only in global scope because they belong to no sharer.
 *
 * Member scope counts the sharer's primary member profile plus every
 * guest profile they actively claimed (ShareProfileScope). Global scope
 * counts every marked share profile and never commercial facts. Until
 * the operator declares a canonical reporting start, measurements are
 * withheld as not_configured. Periods are viewer-local: day buckets are
 * resolved per viewer-local day in UTC bounds, so a timezone boundary
 * never misplaces a fact. Reads are database aggregates with explicit
 * bounds — never lifetime collections. No actor ids, raw URLs, or
 * precise sensitive counterpart activity ever leave this reader. The
 * caller proves authorization; null (global) scope is staff-only.
 */
final class ShareMetricReader
{
    /**
     * Stored conversion statuses are short state names (pending,
     * qualified, approved, rejected, reversed, paid).
     *
     * @var list<string>
     */
    public const array VALID_STATUSES = CommittedShareSignal::VALID_CONVERSION_STATUSES;

    /**
     * @param  array<int, string>  $outcomes  Optional conversion_type filter; scopes by_outcome/by_category only.
     * @return array{
     *   status: string,
     *   definition_version: string,
     *   reporting_start: ?string,
     *   scope: string,
     *   period_start: string,
     *   period_end: string,
     *   timezone: string,
     *   freshness: array{newest_fact_at: ?string, read_at: string},
     *   totals: array{submitted_shares: int, recorded_shares: int, recorded_visits: int, distinct_sharing_browsers: int, share_intensity: float, accepted_participations: int, verified_participations: int},
     *   by_outcome: array<string, int>,
     *   by_category: array{valid: int, pending_unknown: int, reversed: int, rejected: int, unattributed_observed: ?int},
     *   by_day: array<string, int>,
     * }
     */
    public function summarize(
        string $timezone,
        CarbonImmutable $fromLocal,
        CarbonImmutable $toLocal,
        User|string|null $sharer = null,
        array $outcomes = [],
        int $maxDays = 92,
        bool $withDaily = true,
    ): array {
        try {
            $tz = new \DateTimeZone($timezone);
        } catch (\Throwable) {
            throw new InvalidArgumentException('Viewer timezone must be a valid identifier.');
        }

        $fromUtc = $fromLocal->setTimezone($tz)->startOfDay()->setTimezone('UTC');
        $toUtc = $toLocal->setTimezone($tz)->endOfDay()->setTimezone('UTC');

        if (! $toUtc->greaterThan($fromUtc)) {
            throw new InvalidArgumentException('Period end must be after period start.');
        }

        if ($fromUtc->diffInDays($toUtc) > $maxDays) {
            throw new InvalidArgumentException("Period exceeds the {$maxDays}-day bound.");
        }

        $definitionVersion = ShareTrackingMeasurement::definitionVersion();
        $reportingStart = ShareTrackingMeasurement::reportingStart();
        $startedAt = $reportingStart === null ? null : CarbonImmutable::parse($reportingStart, 'UTC');

        if (! $startedAt instanceof CarbonImmutable) {
            return $this->blank($definitionVersion, null, $sharer === null ? 'global' : 'member', $fromUtc, $toUtc, $tz->getName());
        }

        $windowStart = $fromUtc->greaterThan($startedAt) ? $fromUtc : $startedAt;
        $windowEnd = $toUtc;

        $owner = $sharer === null ? null : $this->memberUser($sharer);
        $affiliateIds = $sharer === null
            ? app(MarkedShareAffiliateIds::class)->allMarkedAffiliateIds()
            : ($owner instanceof User ? ShareProfileScope::affiliateIdsForUser($owner) : []);

        if ($affiliateIds === [] || $windowStart->greaterThan($windowEnd)) {
            return $this->blank($definitionVersion, $startedAt, $sharer === null ? 'global' : 'member', $windowStart, $windowEnd, $tz->getName());
        }

        $activity = app(ReadAffiliateActivityMetrics::class);
        $conversions = app(ReadAffiliateConversionMetrics::class);

        [$submitted, $touchpointCounts, $browsers, $conversionCounts, $dailyCounts, $activityLatest, $conversionLatest] = OwnerContext::withOwner(
            $owner,
            static fn (): array => [
                $activity->countLinks($affiliateIds, $windowStart, $windowEnd),
                $activity->touchpointCounts($affiliateIds, $windowStart, $windowEnd),
                $activity->distinctVisitors($affiliateIds, $windowStart, $windowEnd),
                $conversions->counts($affiliateIds, $windowStart, $windowEnd, array_values($outcomes)),
                $withDaily ? $activity->touchpointsByDay($affiliateIds, 'outbound_share', $windowStart, $windowEnd, $tz) : [],
                $activity->latestFactAt($affiliateIds),
                $conversions->latestFactAt($affiliateIds),
            ],
        );

        $recorded = $touchpointCounts['outbound_share'] ?? 0;
        $visits = $touchpointCounts['visit'] ?? 0;
        $statusCounts = [];
        $byOutcome = [];

        foreach ($conversionCounts as $count) {
            $statusCounts[$count['status']] = ($statusCounts[$count['status']] ?? 0) + $count['count'];

            if (in_array($count['status'], self::VALID_STATUSES, true)) {
                $byOutcome[$count['type']] = ($byOutcome[$count['type']] ?? 0) + $count['count'];
            }
        }

        ksort($byOutcome);

        $valid = 0;
        $reversed = 0;
        $rejected = 0;

        foreach ($statusCounts as $status => $total) {
            if (in_array($status, self::VALID_STATUSES, true)) {
                $valid += $total;
            } elseif ($status === 'reversed') {
                $reversed += $total;
            } elseif ($status === 'rejected') {
                $rejected += $total;
            }
        }

        $conversionTotal = array_sum($statusCounts);
        $unknown = max(0, $conversionTotal - $valid - $reversed - $rejected);

        $verified = (int) ($statusCounts['paid'] ?? 0);

        $unattributed = $sharer === null
            ? ShareSourceAttributionReceipt::query()
                ->whereNull('attribution_id')
                ->where('occurred_at', '>=', $windowStart)
                ->where('occurred_at', '<=', $windowEnd)
                ->count()
            : null;

        $byDay = $withDaily
            ? $this->dailyShares($tz, $fromLocal, $toLocal, $dailyCounts)
            : [];

        $newest = $activityLatest === null || ($conversionLatest !== null && $conversionLatest->greaterThan($activityLatest))
            ? $conversionLatest
            : $activityLatest;

        return [
            'status' => ShareTrackingMeasurement::STATUS_ACTIVE,
            'definition_version' => $definitionVersion,
            'reporting_start' => $startedAt->toIso8601String(),
            'scope' => $sharer === null ? 'global' : 'member',
            'period_start' => $windowStart->toIso8601String(),
            'period_end' => $windowEnd->toIso8601String(),
            'timezone' => $tz->getName(),
            'freshness' => [
                'newest_fact_at' => $newest?->toIso8601String(),
                'read_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ],
            'totals' => [
                'submitted_shares' => (int) $submitted,
                'recorded_shares' => (int) $recorded,
                'recorded_visits' => (int) $visits,
                'distinct_sharing_browsers' => $browsers,
                'share_intensity' => $browsers > 0 ? round($recorded / $browsers, 3) : 0.0,
                'accepted_participations' => $valid,
                'verified_participations' => $verified,
            ],
            'by_outcome' => $byOutcome,
            'by_category' => [
                'valid' => $valid,
                'pending_unknown' => $unknown,
                'reversed' => $reversed,
                'rejected' => $rejected,
                'unattributed_observed' => $unattributed,
            ],
            'by_day' => $byDay,
        ];
    }

    private function memberUser(User|string $sharer): ?User
    {
        $user = $sharer instanceof User
            ? $sharer
            : User::query()->whereKey($sharer)->first();

        return $user instanceof User && $user->exists ? $user : null;
    }

    /**
     * @param  array<string, int>  $counts
     * @return array<string, int>
     */
    private function dailyShares(
        \DateTimeZone $tz,
        CarbonImmutable $fromLocal,
        CarbonImmutable $toLocal,
        array $counts,
    ): array {
        $cursor = $fromLocal->setTimezone($tz)->startOfDay();
        $lastDay = $toLocal->setTimezone($tz)->startOfDay();
        $byDay = [];

        while (! $cursor->greaterThan($lastDay)) {
            $day = $cursor->toDateString();
            $byDay[$day] = $counts[$day] ?? 0;
            $cursor = $cursor->addDay();
        }

        return $byDay;
    }

    /**
     * @return array{
     *   status: string,
     *   definition_version: string,
     *   reporting_start: ?string,
     *   scope: string,
     *   period_start: string,
     *   period_end: string,
     *   timezone: string,
     *   freshness: array{newest_fact_at: ?string, read_at: string},
     *   totals: array{submitted_shares: int, recorded_shares: int, recorded_visits: int, distinct_sharing_browsers: int, share_intensity: float, accepted_participations: int, verified_participations: int},
     *   by_outcome: array<string, int>,
     *   by_category: array{valid: int, pending_unknown: int, reversed: int, rejected: int, unattributed_observed: ?int},
     *   by_day: array<string, int>,
     * }
     */
    private function blank(
        string $definitionVersion,
        ?CarbonImmutable $reportingStart,
        string $scope,
        CarbonImmutable $periodStart,
        CarbonImmutable $periodEnd,
        string $timezone,
    ): array {
        return [
            'status' => $reportingStart instanceof CarbonImmutable ? ShareTrackingMeasurement::STATUS_ACTIVE : ShareTrackingMeasurement::STATUS_NOT_CONFIGURED,
            'definition_version' => $definitionVersion,
            'reporting_start' => $reportingStart?->toIso8601String(),
            'scope' => $scope,
            'period_start' => $periodStart->toIso8601String(),
            'period_end' => $periodEnd->toIso8601String(),
            'timezone' => $timezone,
            'freshness' => [
                'newest_fact_at' => null,
                'read_at' => CarbonImmutable::now('UTC')->toIso8601String(),
            ],
            'totals' => [
                'submitted_shares' => 0,
                'recorded_shares' => 0,
                'recorded_visits' => 0,
                'distinct_sharing_browsers' => 0,
                'share_intensity' => 0.0,
                'accepted_participations' => 0,
                'verified_participations' => 0,
            ],
            'by_outcome' => [],
            'by_category' => [
                'valid' => 0,
                'pending_unknown' => 0,
                'reversed' => 0,
                'rejected' => 0,
                'unattributed_observed' => null,
            ],
            'by_day' => [],
        ];
    }
}
