<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\GuestProfiles;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateBalance;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\GuestProfilePruner;
use App\Features\ShareTracking\Api\TrackedShareLinkDetacher;
use App\Features\ShareTracking\Queries\AffiliateFinancialObligationReader;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

final readonly class PruneAbandonedGuestProfilesAction implements GuestProfilePruner
{
    public function __construct(
        private AffiliateFinancialObligationReader $financialObligations,
        private TrackedShareLinkDetacher $detachTrackedShareLink,
    ) {}

    /**
     * @return array{scanned: int, pruned: int, skipped: int}
     */
    public function prune(int $retentionDays, int $limit = 1000, bool $dryRun = false): array
    {
        if ($retentionDays < 1) {
            throw new InvalidArgumentException('Guest profile retention must be at least one day.');
        }

        if ($limit < 1) {
            throw new InvalidArgumentException('Guest profile pruning limit must be positive.');
        }

        $cutoff = now()->subDays($retentionDays);

        $candidates = OwnerContext::withOwner(null, fn () => $this->eligibleCandidates(Affiliate::query()
            ->globalOnly()
            ->where('purpose', ShareTrackingProfile::PURPOSE_SHARE_GUEST)
            ->where('created_at', '<=', $cutoff))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck((new Affiliate)->getQualifiedKeyName()));

        $pruned = 0;
        $skipped = 0;

        foreach ($candidates as $candidate) {
            $deletable = OwnerContext::withOwner(null, fn (): ?Affiliate => DB::transaction(function () use ($candidate, $cutoff, $dryRun): ?Affiliate {
                $affiliate = Affiliate::query()
                    ->withoutOwnerScope()
                    ->whereKey($candidate)
                    ->lockForUpdate()
                    ->first();

                if (! $affiliate instanceof Affiliate
                    || ! ShareTrackingProfile::isMarkedGuest($affiliate)
                    || $affiliate->created_at === null
                    || $affiliate->created_at->greaterThan($cutoff)
                    || ! $this->isAbandonedGuestProfile($affiliate)) {
                    return null;
                }

                if (! $dryRun) {
                    $this->deleteAbandonedGuestProfile($affiliate);
                }

                return $affiliate;
            }, 3));

            $deletable instanceof Affiliate ? $pruned++ : $skipped++;
        }

        return [
            'scanned' => $candidates->count(),
            'pruned' => $pruned,
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  Builder<Affiliate>  $query
     * @return Builder<Affiliate>
     */
    private function eligibleCandidates(Builder $query): Builder
    {
        $affiliateKey = $query->getModel()->getQualifiedKeyName();
        $claims = AffiliateClaim::query();
        $conversions = AffiliateConversion::query()->withoutOwnerScope();
        $fraudSignals = AffiliateFraudSignal::query();

        return $this->financialObligations->withoutNonConversionFinancialRecords($query)
            ->whereNotExists($claims->selectRaw('1')->whereColumn($claims->getModel()->qualifyColumn('affiliate_id'), $affiliateKey)->toBase())
            ->whereNotExists($conversions->selectRaw('1')->whereColumn($conversions->getModel()->qualifyColumn('affiliate_id'), $affiliateKey)->toBase())
            ->whereNotExists($fraudSignals->selectRaw('1')->whereColumn($fraudSignals->getModel()->qualifyColumn('affiliate_id'), $affiliateKey)->toBase());
    }

    private function isAbandonedGuestProfile(Affiliate $affiliate): bool
    {
        return $this->eligibleCandidates(Affiliate::query()->withoutOwnerScope()->whereKey($affiliate->getKey()))->exists();
    }

    private function deleteAbandonedGuestProfile(Affiliate $affiliate): void
    {
        AffiliateCredential::query()->where('affiliate_id', $affiliate->getKey())->delete();
        AffiliateOwnershipCapability::query()->where('affiliate_id', $affiliate->getKey())->delete();

        AffiliateLink::query()
            ->where('affiliate_id', $affiliate->getKey())
            ->eachById(function (AffiliateLink $link): void {
                $this->detachTrackedShareLink->detachTrackedShareLink((string) $link->getKey());
                if ($link->delete() !== true) {
                    throw new RuntimeException('Guest profile link deletion failed.');
                }
            });

        AffiliateAttribution::query()
            ->where('affiliate_id', $affiliate->getKey())
            ->eachById(static function (AffiliateAttribution $attribution): void {
                if ($attribution->delete() !== true) {
                    throw new RuntimeException('Guest profile attribution deletion failed.');
                }
            });

        AffiliateTouchpoint::query()->where('affiliate_id', $affiliate->getKey())->delete();
        AffiliateBalance::query()->where('affiliate_id', $affiliate->getKey())->delete();
        if ($affiliate->delete() !== true) {
            throw new RuntimeException('Guest profile affiliate deletion failed.');
        }
    }
}
