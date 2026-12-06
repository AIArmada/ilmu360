<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Queries;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\GuestClaims;
use App\Features\ShareTracking\Api\GuestClaimSnapshot;
use App\Features\ShareTracking\Services\ShareProfileScope;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use App\Shared\Auth\UserMorphType;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Support\Str;

final readonly class GuestClaimLookup implements GuestClaims
{
    public function __construct(private UserMorphType $userMorphType) {}

    public function activeClaimantId(string $affiliateId, bool $lockAffiliate = false): ?string
    {
        if (! Str::isUuid($affiliateId)) {
            return null;
        }

        if ($lockAffiliate) {
            if (! $this->lockMarkedGuestAffiliate($affiliateId)) {
                return null;
            }
        }

        $claim = ShareProfileScope::guestClaims()
            ->where('affiliate_id', $affiliateId)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->first();

        if (! $claim instanceof AffiliateClaim
            || $claim->claimant_type !== $this->userMorphType->morphClass()
            || ! Str::isUuid($claim->claimant_id)
            || ! User::query()->whereKey($claim->claimant_id)->exists()) {
            return null;
        }

        return (string) $claim->claimant_id;
    }

    public function lockClaim(string $claimId): ?GuestClaimSnapshot
    {
        if (! Str::isUuid($claimId)) {
            return null;
        }

        $claim = ShareProfileScope::guestClaims()
            ->whereKey($claimId)
            ->lockForUpdate()
            ->first();

        return $claim instanceof AffiliateClaim ? $this->snapshot($claim) : null;
    }

    public function lockClaimant(string $claimantId): bool
    {
        if (! Str::isUuid($claimantId)) {
            return false;
        }

        return User::query()->whereKey($claimantId)->lockForUpdate()->first() instanceof User;
    }

    public function lockMarkedGuestAffiliate(string $affiliateId): bool
    {
        if (! Str::isUuid($affiliateId)) {
            return false;
        }

        $affiliate = OwnerContext::withOwner(null, static fn (): ?Affiliate => Affiliate::query()
            ->globalOnly()
            ->whereKey($affiliateId)
            ->whereJsonContains('metadata->'.ShareTrackingProfile::MARKER_KEY, true)
            ->where('metadata->'.ShareTrackingProfile::KIND_KEY, ShareTrackingProfile::KIND_GUEST)
            ->lockForUpdate()
            ->first());

        return ShareTrackingProfile::isMarkedGuest($affiliate);
    }

    public function claimForAffiliate(string $affiliateId, bool $lock = false): ?GuestClaimSnapshot
    {
        if (! Str::isUuid($affiliateId)) {
            return null;
        }

        $query = ShareProfileScope::guestClaims()
            ->where('affiliate_id', $affiliateId);

        if ($lock) {
            $query->lockForUpdate();
        }

        $claim = $query->first();

        return $claim instanceof AffiliateClaim ? $this->snapshot($claim) : null;
    }

    public function findClaimByVerifier(string $verifier): ?GuestClaimSnapshot
    {
        $claim = ShareProfileScope::guestClaims()
            ->where('capability_verifier_hash', $verifier)
            ->first();

        return $claim instanceof AffiliateClaim ? $this->snapshot($claim) : null;
    }

    private function snapshot(AffiliateClaim $claim): GuestClaimSnapshot
    {
        $createdAt = $claim->getAttribute('created_at');

        return new GuestClaimSnapshot(
            claimId: (string) $claim->getKey(),
            affiliateId: (string) $claim->affiliate_id,
            claimantType: (string) $claim->claimant_type,
            claimantId: (string) $claim->claimant_id,
            active: $claim->isActive(),
            createdAt: $createdAt instanceof DateTimeInterface
                ? DateTimeImmutable::createFromInterface($createdAt)
                : new DateTimeImmutable,
        );
    }
}
