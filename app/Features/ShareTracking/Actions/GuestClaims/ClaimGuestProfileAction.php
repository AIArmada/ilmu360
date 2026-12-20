<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\GuestClaims;

use AIArmada\Affiliates\Exceptions\SealedIdentityException;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Identity\Actions\ClaimAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use App\Features\Identity\Api\SignupAttributionWorkflow;
use App\Features\ShareTracking\Api\GuestClaims;
use App\Features\ShareTracking\Api\GuestClaimSnapshot;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\ShareGuestClaimResult;
use App\Features\ShareTracking\Contracts\ClaimRecipients;
use App\Features\ShareTracking\Support\ShareTrackingModel;
use App\Shared\Auth\UserMorphType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class ClaimGuestProfileAction implements GuestShareClaims
{
    public function __construct(
        private GuestClaims $guestClaims,
        private ClaimRecipients $claimRecipients,
        private SignupAttributionWorkflow $signupAttribution,
        private ClaimAffiliateIdentity $affiliateClaims,
        private UserMorphType $userMorphType,
    ) {}

    public function claim(
        string $claimantId,
        string $claimantMorphType,
        string $presentedCapability,
        bool $confirmedConsent,
    ): ShareGuestClaimResult {
        if (! $confirmedConsent) {
            throw new InvalidArgumentException('Linking past anonymous shares needs your explicit confirmation.');
        }

        if ($claimantMorphType !== $this->userMorphType->morphClass() || ! Str::isUuid($claimantId)) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        $capability = trim($presentedCapability);

        if (preg_match('/^[0-9a-f]{64}$/', $capability) !== 1) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        $verifier = hash('sha256', $capability);

        $result = OwnerContext::withOwner(
            null,
            fn (): ShareGuestClaimResult => DB::transaction(
                fn (): ShareGuestClaimResult => $this->attemptClaim(
                    $claimantId,
                    $claimantMorphType,
                    $capability,
                    $verifier,
                ),
                3
            )
        );

        if ($result === ShareGuestClaimResult::Claimed || $result === ShareGuestClaimResult::AlreadyClaimedByYou) {
            $this->dispatchClaimedHistoryEvaluation($verifier);
        }

        return $result;
    }

    private function attemptClaim(
        string $claimantId,
        string $claimantMorphType,
        string $presentedCapability,
        string $verifier,
    ): ShareGuestClaimResult {
        if (! $this->guestClaims->lockClaimant($claimantId)) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        $capability = AffiliateOwnershipCapability::query()
            ->globalOnly()
            ->where('verifier_hash', $verifier)
            ->first();

        if (! $capability instanceof AffiliateOwnershipCapability) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        $guestAffiliateId = (string) $capability->affiliate_id;

        if (! $this->guestClaims->lockMarkedGuestAffiliate($guestAffiliateId)) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        $capability = AffiliateOwnershipCapability::query()
            ->globalOnly()
            ->whereKey($capability->getKey())
            ->where('affiliate_id', $guestAffiliateId)
            ->where('verifier_hash', $verifier)
            ->lockForUpdate()
            ->first();

        if (! $capability instanceof AffiliateOwnershipCapability) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        $existingClaim = $this->guestClaims->claimForAffiliate($guestAffiliateId, true);

        if ($existingClaim instanceof GuestClaimSnapshot) {
            $proofClaim = $this->guestClaims->findClaimByVerifier($verifier);

            if ($existingClaim->active
                && $existingClaim->claimantType === $claimantMorphType
                && $existingClaim->claimantId === $claimantId
                && $proofClaim?->claimId === $existingClaim->claimId) {
                return ShareGuestClaimResult::AlreadyClaimedByYou;
            }

            return ShareGuestClaimResult::ClaimedByOther;
        }

        if (! $capability->isUsableAt(now())) {
            return ShareGuestClaimResult::ExpiredOrInvalid;
        }

        try {
            $recipient = $this->claimRecipients->ensureForClaimant($claimantId);
        } catch (InvalidArgumentException) {
            return ShareGuestClaimResult::RecipientIneligible;
        }

        if ($recipient->affiliateId === $guestAffiliateId) {
            throw new RuntimeException('Claim recipient must be distinct from the guest source profile.');
        }

        try {
            $claim = $this->affiliateClaims->run(
                $presentedCapability,
                $claimantMorphType,
                $claimantId,
                true,
            );
        } catch (SealedIdentityException) {
            $winner = $this->guestClaims->findClaimByVerifier($verifier);

            if ($winner instanceof GuestClaimSnapshot
                && $winner->affiliateId === $guestAffiliateId
                && $winner->active
                && $winner->claimantType === $claimantMorphType
                && $winner->claimantId === $claimantId) {
                return ShareGuestClaimResult::AlreadyClaimedByYou;
            }

            return ShareGuestClaimResult::ClaimedByOther;
        }

        $this->signupAttribution->linkGuestReferralsForClaim(
            (string) $claim->getKey(),
            (string) $claim->affiliate_id,
            (string) $claim->claimant_type,
            (string) $claim->claimant_id,
        );

        return ShareGuestClaimResult::Claimed;
    }

    private function dispatchClaimedHistoryEvaluation(string $verifier): void
    {
        $claim = $this->guestClaims->findClaimByVerifier($verifier);

        if (! $claim instanceof GuestClaimSnapshot || ! $claim->active) {
            return;
        }

        $attributionIds = AffiliateAttribution::query()
            ->globalOnly()
            ->where('affiliate_id', $claim->affiliateId)
            ->select('id');

        $keys = ShareTrackingModel::query('share_source_attribution_receipt')
            ->whereIn('attribution_id', $attributionIds)
            ->orderBy('occurred_at')
            ->orderBy('business_key')
            ->limit(500)
            ->pluck('business_key');

        foreach ($keys as $key) {
            EvaluateRewardEntitlementJob::dispatch((string) $key)->afterCommit();
        }
    }
}
