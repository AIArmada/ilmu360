<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateMetadataSelectionReader;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Queries\ShareMetricReader;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Canonical cohort authority: landing → signup → first COMMITTED
 * outbound share → accepted participation, with a fixed 30-day
 * per-signup maturation.
 *
 * Cohorts are UTC calendar weeks of user signup. Every funnel event is
 * bounded by the signup's own window [signup_at, signup_at + 30 days]
 * intersected with (-∞, asOf]: post-window and future events never
 * count, and a signup near the week end matures on its own clock. A
 * week is mature only once its last day matured (week_end + 30 days);
 * immature weeks report pending counts, never rates.
 *
 * - denominator: all signups in the week;
 * - attributed: signups with frozen attributed signup evidence
 *   (attributed signup conversion naming them as actor);
 * - first_shares: attributed-sample members with a first committed
 *   outbound_share touchpoint inside their window;
 * - participations: first-sharers with accepted (qualified/approved/
 *   paid) downstream conversions inside their window;
 * - fraud_excluded: members with CONFIRMED fraud signals on their own
 *   funnel facts — excluded from participations and listed, never
 *   silently dropped;
 * - reversed_excluded: members with reversed (corrected) conversions
 *   but no confirmed fraud — corrections are not fraud.
 *
 * Ownership is primary member facts (frozen sharer_user_id) plus
 * actively claimed guest history, matching ShareProfileScope. Until
 * the operator declares a canonical reporting start, cohorts are
 * withheld as not_configured. Reads are bounded PostgreSQL per-day aggregates; no subject-level rows leave.
 */
final class ShareCohortAuthority
{
    public const int MATURITY_DAYS = 30;

    /**
     * @return array{
     *   status: string,
     *   definition_version: string,
     *   reporting_start: ?string,
     *   maturity_days: int,
     *   freshness: array{read_at: string},
     *   cohorts: list<array{
     *     cohort_week: string,
     *     mature: bool,
     *     denominator: int,
     *     attributed_signups: int,
     *     unknown: int,
     *     pending: int,
     *     first_shares: ?int,
     *     first_share_rate: ?float,
     *     participations: ?int,
     *     participation_rate: ?float,
     *     fraud_excluded: int,
     *     reversed_excluded: int,
     *   }>,
     * }
     */
    public function summarize(CarbonImmutable $asOf, int $weeks = 12): array
    {
        if ($weeks < 1 || $weeks > 52) {
            throw new InvalidArgumentException('Cohort window must be 1..52 weeks.');
        }

        $definitionVersion = ShareTrackingMeasurement::definitionVersion();
        $reportingStart = ShareTrackingMeasurement::reportingStart();
        $startedAt = $reportingStart === null ? null : CarbonImmutable::parse($reportingStart, 'UTC');

        if (! $startedAt instanceof CarbonImmutable) {
            return [
                'status' => ShareTrackingMeasurement::STATUS_NOT_CONFIGURED,
                'definition_version' => $definitionVersion,
                'reporting_start' => null,
                'maturity_days' => self::MATURITY_DAYS,
                'freshness' => ['read_at' => CarbonImmutable::now('UTC')->toIso8601String()],
                'cohorts' => [],
            ];
        }

        $asOf = $asOf->setTimezone('UTC');
        $anchor = $asOf->startOfWeek()->subWeeks($weeks - 1)->startOfDay();

        $tables = [
            'users' => (new User)->getTable(),
            'touchpoints' => (new AffiliateTouchpoint)->getTable(),
            'attributions' => (new AffiliateAttribution)->getTable(),
            'conversions' => (new AffiliateConversion)->getTable(),
            'claims' => (new AffiliateClaim)->getTable(),
            'fraud' => (new AffiliateFraudSignal)->getTable(),
        ];

        $windowEnd = "(u.created_at + INTERVAL '30 days')";
        $asOfString = $asOf->format('Y-m-d H:i:s');
        $startString = $startedAt->format('Y-m-d H:i:s');
        $anchorString = $anchor->format('Y-m-d H:i:s');

        $denominators = $this->countsBySignupDay($tables, $anchorString, $asOfString, static function (Builder $query): void {});
        $attributed = $this->countsBySignupDay($tables, $anchorString, $asOfString, function (Builder $query) use ($tables, $windowEnd, $startString, $asOfString): void {
            $this->whereHasAttributedSignup($query, $tables, $windowEnd, $startString, $asOfString);
        });

        $firstShares = $this->countsBySignupDay($tables, $anchorString, $asOfString, function (Builder $query) use ($tables, $windowEnd, $startString, $asOfString): void {
            $this->whereHasAttributedSignup($query, $tables, $windowEnd, $startString, $asOfString);
            $this->whereHasFirstShare($query, $tables, $windowEnd, $startString, $asOfString);
        });

        $participations = $this->countsBySignupDay($tables, $anchorString, $asOfString, function (Builder $query) use ($tables, $windowEnd, $startString, $asOfString): void {
            $this->whereHasAttributedSignup($query, $tables, $windowEnd, $startString, $asOfString);
            $this->whereHasAcceptedParticipation($query, $tables, $windowEnd, $startString, $asOfString);
            $this->whereHasConfirmedFraud($query, $tables, $windowEnd, $startString, $asOfString, not: true);
        });

        $fraud = $this->countsBySignupDay($tables, $anchorString, $asOfString, function (Builder $query) use ($tables, $windowEnd, $startString, $asOfString): void {
            $this->whereHasAttributedSignup($query, $tables, $windowEnd, $startString, $asOfString);
            $this->whereHasConfirmedFraud($query, $tables, $windowEnd, $startString, $asOfString);
        });

        $reversed = $this->countsBySignupDay($tables, $anchorString, $asOfString, function (Builder $query) use ($tables, $windowEnd, $startString, $asOfString): void {
            $this->whereHasAttributedSignup($query, $tables, $windowEnd, $startString, $asOfString);
            $this->whereHasReversedConversion($query, $tables, $windowEnd, $startString, $asOfString);
            $this->whereHasConfirmedFraud($query, $tables, $windowEnd, $startString, $asOfString, not: true);
        });

        $cohorts = [];
        $cursor = $anchor;

        for ($i = 0; $i < $weeks; $i++) {
            $weekStart = $cursor->toDateString();
            $weekEnd = $cursor->addDays(6);
            $mature = $weekEnd->endOfDay()->addDays(self::MATURITY_DAYS)->lessThanOrEqualTo($asOf);

            $denominator = 0;
            $attributedCount = 0;
            $first = 0;
            $participated = 0;
            $fraudCount = 0;
            $reversedCount = 0;

            for ($d = 0; $d < 7; $d++) {
                $day = $cursor->addDays($d)->toDateString();
                $denominator += $denominators[$day] ?? 0;
                $attributedCount += $attributed[$day] ?? 0;
                $first += $firstShares[$day] ?? 0;
                $participated += $participations[$day] ?? 0;
                $fraudCount += $fraud[$day] ?? 0;
                $reversedCount += $reversed[$day] ?? 0;
            }

            $cohorts[] = [
                'cohort_week' => $weekStart,
                'mature' => $mature,
                'denominator' => $denominator,
                'attributed_signups' => $attributedCount,
                'unknown' => max(0, $denominator - $attributedCount),
                'pending' => $mature ? 0 : $denominator,
                'first_shares' => $mature ? $first : null,
                'first_share_rate' => $mature && $denominator > 0 ? round($first / $denominator, 4) : null,
                'participations' => $mature ? $participated : null,
                'participation_rate' => $mature && $denominator > 0 ? round($participated / $denominator, 4) : null,
                'fraud_excluded' => $fraudCount,
                'reversed_excluded' => $reversedCount,
            ];

            $cursor = $cursor->addWeek();
        }

        return [
            'status' => ShareTrackingMeasurement::STATUS_ACTIVE,
            'definition_version' => $definitionVersion,
            'reporting_start' => $startedAt->toIso8601String(),
            'maturity_days' => self::MATURITY_DAYS,
            'freshness' => ['read_at' => CarbonImmutable::now('UTC')->toIso8601String()],
            'cohorts' => $cohorts,
        ];
    }

    /**
     * Claimant morph discriminator for package identity claims. Host
     * claimants are always users; the package itself stays polymorphic.
     */
    private static function hostClaimantType(): string
    {
        return (new User)->getMorphClass();
    }

    /**
     * Claimant identity match that survives strict databases: the package
     * stores the claimant id as text while users.id is a native uuid, so
     * PostgreSQL requires an explicit cast.
     */
    private static function whereClaimantMatches(Builder $query, string $alias): void
    {
        $claimIds = OwnerContext::withOwner(null, static fn (): Builder => app(ReadAffiliateIdentitiesByMetadata::class)
            ->activeGlobalClaimIdsForType(self::hostClaimantType(), ShareTrackingProfile::guestMetadata()));

        $query->whereIn("{$alias}.id", $claimIds)
            ->where("{$alias}.claimant_id", '=', DB::raw('"u"."id"::text'));
    }

    /**
     * @param  list<array<string, mixed>>  $selections
     */
    private static function restrictMarkedFact(Builder $query, string $alias, array $selections): void
    {
        $ids = OwnerContext::withOwner(null, static fn (): Builder => app(AffiliateMetadataSelectionReader::class)
            ->globalMatchingIdsQuery($selections, spl_object_id($query->getConnection()), $alias));

        $query->whereIn($alias.'.affiliate_id', $ids);
    }

    /** @param  literal-string  $factAlias */
    private static function whereCohortFactOwner(Builder $query, string $factAlias, string $sharerAlias, string $claims): void
    {
        $query->where(static function (Builder $owner) use ($factAlias, $sharerAlias, $claims): void {
            $owner->where(static function (Builder $member) use ($factAlias, $sharerAlias): void {
                self::restrictMarkedFact($member, $factAlias, [ShareTrackingProfile::memberMetadata()]);
                $member->whereColumn($sharerAlias.'.sharer_user_id', 'u.id')
                    ->where($factAlias.'.owner_type', self::hostClaimantType())
                    ->whereRaw($factAlias.'.owner_id::text = u.id::text');
            })->orWhere(static function (Builder $guest) use ($factAlias, $claims): void {
                $guest->whereNull($factAlias.'.owner_type')
                    ->whereNull($factAlias.'.owner_id')
                    ->whereExists(static function (Builder $claim) use ($factAlias, $claims): void {
                        $claim->selectRaw('1')
                            ->from($claims.' as cohort_claim')
                            ->whereColumn('cohort_claim.affiliate_id', $factAlias.'.affiliate_id');
                        self::whereClaimantMatches($claim, 'cohort_claim');
                    });
            });
        });
    }

    /**
     * @param  literal-string  $factAlias
     * @param  literal-string  $attributionAlias
     */
    private static function matchAttribution(Builder $query, string $factAlias, string $attributionAlias): void
    {
        $query->whereColumn($factAlias.'.affiliate_id', $attributionAlias.'.affiliate_id')
            ->whereRaw($factAlias.'.owner_type IS NOT DISTINCT FROM '.$attributionAlias.'.owner_type')
            ->whereRaw($factAlias.'.owner_id IS NOT DISTINCT FROM '.$attributionAlias.'.owner_id');
    }

    /**
     * @param  array<string, string>  $tables
     * @param  callable(Builder): void  $scope
     * @return array<string, int>
     */
    private function countsBySignupDay(array $tables, string $anchorString, string $asOfString, callable $scope): array
    {
        $query = DB::table("{$tables['users']} as u")
            ->selectRaw('DATE(u.created_at) as signup_day, COUNT(DISTINCT u.id) as total')
            ->where('u.created_at', '>=', $anchorString)
            ->where('u.created_at', '<=', $asOfString);

        $scope($query);

        return $query
            ->groupBy(DB::raw('DATE(u.created_at)'))
            ->pluck('total', 'signup_day')
            ->map(static fn (mixed $total): int => (int) $total)
            ->all();
    }

    /**
     * @param  array<string, string>  $tables
     * @param  literal-string  $windowEnd
     */
    private function whereHasAttributedSignup(Builder $query, array $tables, string $windowEnd, string $startString, string $asOfString): void
    {
        $conversions = $tables['conversions'];
        $attributions = $tables['attributions'];

        $query->whereExists(static function (Builder $exists) use ($conversions, $attributions, $windowEnd, $startString, $asOfString): void {
            $exists->selectRaw('1')
                ->from("{$conversions} as c")
                ->join("{$attributions} as signup_attribution", 'signup_attribution.id', '=', 'c.affiliate_attribution_id')
                ->whereColumn('c.actor_user_id', 'u.id')
                ->where('c.conversion_type', 'signup')
                ->where('c.status', '!=', 'rejected');
            self::matchAttribution($exists, 'c', 'signup_attribution');
            self::restrictMarkedFact($exists, 'c', [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]);
            self::withinWindow($exists, 'c.occurred_at', $windowEnd, $startString, $asOfString);
        });
    }

    /** @param  literal-string  $windowEnd */
    private static function withinWindow(Builder $query, string $column, string $windowEnd, string $startString, string $asOfString): void
    {
        $query->whereColumn($column, '>=', 'u.created_at')
            ->where($column, '<=', DB::raw($windowEnd))
            ->where($column, '>=', $startString)
            ->where($column, '<=', $asOfString);
    }

    /**
     * @param  array<string, string>  $tables
     * @param  literal-string  $windowEnd
     */
    private function whereHasFirstShare(
        Builder $query,
        array $tables,
        string $windowEnd,
        string $startString,
        string $asOfString,
        ?string $beforeColumn = null,
    ): void {
        $touchpoints = $tables['touchpoints'];
        $attributions = $tables['attributions'];
        $claims = $tables['claims'];

        $query->whereExists(static function (Builder $exists) use (
            $touchpoints, $attributions, $claims, $windowEnd, $startString, $asOfString, $beforeColumn
        ): void {
            $exists->select(DB::raw('1'))
                ->from("{$touchpoints} as t")
                ->join("{$attributions} as a", 'a.id', '=', 't.affiliate_attribution_id')
                ->where('t.touchpoint_type', 'outbound_share');
            self::matchAttribution($exists, 't', 'a');
            self::whereCohortFactOwner($exists, 't', 'a', $claims);
            self::withinWindow($exists, 't.touched_at', $windowEnd, $startString, $asOfString);

            if ($beforeColumn !== null) {
                $exists->whereColumn('t.touched_at', '<=', $beforeColumn);
            }
        });
    }

    /**
     * @param  array<string, string>  $tables
     * @param  literal-string  $windowEnd
     */
    private function whereHasAcceptedParticipation(
        Builder $query,
        array $tables,
        string $windowEnd,
        string $startString,
        string $asOfString,
    ): void {
        $conversions = $tables['conversions'];
        $claims = $tables['claims'];

        $query->whereExists(function (Builder $exists) use (
            $tables, $conversions, $claims, $windowEnd, $startString, $asOfString
        ): void {
            $exists->select(DB::raw('1'))
                ->from("{$conversions} as c2")
                ->whereIn('c2.status', ShareMetricReader::VALID_STATUSES);
            self::whereCohortFactOwner($exists, 'c2', 'c2', $claims);
            self::withinWindow($exists, 'c2.occurred_at', $windowEnd, $startString, $asOfString);
            $this->whereHasFirstShare($exists, $tables, $windowEnd, $startString, $asOfString, 'c2.occurred_at');
        });
    }

    /**
     * @param  array<string, string>  $tables
     * @param  literal-string  $windowEnd
     */
    private function whereHasConfirmedFraud(Builder $query, array $tables, string $windowEnd, string $startString, string $asOfString, bool $not = false): void
    {
        $fraud = $tables['fraud'];
        $conversions = $tables['conversions'];
        $touchpoints = $tables['touchpoints'];
        $attributions = $tables['attributions'];
        $claims = $tables['claims'];

        $query->whereExists(static function (Builder $exists) use (
            $fraud, $conversions, $touchpoints, $attributions, $claims, $windowEnd, $startString, $asOfString
        ): void {
            $exists->select(DB::raw('1'))
                ->from("{$fraud} as f")
                ->where('f.status', FraudSignalStatus::Confirmed->value)
                ->where(static function (Builder $evidence) use (
                    $conversions, $touchpoints, $attributions, $claims, $windowEnd, $startString, $asOfString
                ): void {
                    $evidence->whereExists(static function (Builder $conversion) use ($conversions, $claims, $windowEnd, $startString, $asOfString): void {
                        $conversion->select(DB::raw('1'))
                            ->from("{$conversions} as cf")
                            ->whereColumn('cf.id', 'f.conversion_id')
                            ->whereColumn('cf.affiliate_id', 'f.affiliate_id');
                        self::whereCohortFactOwner($conversion, 'cf', 'cf', $claims);
                        self::withinWindow($conversion, 'cf.occurred_at', $windowEnd, $startString, $asOfString);
                    })->orWhereExists(static function (Builder $touchpoint) use (
                        $touchpoints, $attributions, $claims, $windowEnd, $startString, $asOfString
                    ): void {
                        $touchpoint->select(DB::raw('1'))
                            ->from("{$touchpoints} as tf")
                            ->join("{$attributions} as af", 'af.id', '=', 'tf.affiliate_attribution_id')
                            ->whereColumn('tf.id', 'f.touchpoint_id')
                            ->whereColumn('tf.affiliate_id', 'f.affiliate_id')
                            ->where('tf.touchpoint_type', 'outbound_share');
                        self::matchAttribution($touchpoint, 'tf', 'af');
                        self::whereCohortFactOwner($touchpoint, 'tf', 'af', $claims);
                        self::withinWindow($touchpoint, 'tf.touched_at', $windowEnd, $startString, $asOfString);
                    });
                });
        }, not: $not);
    }

    /**
     * @param  array<string, string>  $tables
     * @param  literal-string  $windowEnd
     */
    private function whereHasReversedConversion(Builder $query, array $tables, string $windowEnd, string $startString, string $asOfString): void
    {
        $conversions = $tables['conversions'];
        $claims = $tables['claims'];

        $query->whereExists(static function (Builder $exists) use ($conversions, $claims, $windowEnd, $startString, $asOfString): void {
            $exists->select(DB::raw('1'))
                ->from("{$conversions} as cr")
                ->where('cr.status', 'reversed');
            self::whereCohortFactOwner($exists, 'cr', 'cr', $claims);
            self::withinWindow($exists, 'cr.occurred_at', $windowEnd, $startString, $asOfString);
        });
    }
}
