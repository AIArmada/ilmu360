<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Integrations\Auth;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionLookup;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributions;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use App\Features\Identity\Api\SignupAttributionSource;
use App\Features\Identity\Api\SignupAttributionSourceResolver;
use App\Features\Identity\Api\SignupAttributionSourceType;
use App\Features\ShareTracking\Api\Data\ShareTrackingAttributionData;
use App\Features\ShareTracking\Models\ShareBrowserSelection;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\ShareProfileScope;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use InvalidArgumentException;

final readonly class AffiliateSignupAttributionSourceResolver implements SignupAttributionSourceResolver
{
    public function __construct(
        private AffiliatesShareTrackingService $shareTrackingService,
        private AttributionLookup $attributions,
    ) {}

    public function resolve(): ?SignupAttributionSource
    {
        $request = request();

        $share = $this->resolveShare($request);
        $commercial = $this->resolveCommercialAffiliate($request);

        if ($share === null) {
            return $commercial['source'] ?? null;
        }

        if ($commercial === null) {
            return $share['source'];
        }

        return $commercial['referred_at']->greaterThan($share['referred_at'])
            ? $commercial['source']
            : $share['source'];
    }

    /** @return array{source: SignupAttributionSource, referred_at: CarbonInterface}|null */
    private function resolveShare(Request $request): ?array
    {
        $selection = $this->shareTrackingService->resolveActiveAttribution(\App\Shared\ShareTracking\ShareRequestContext::fromRequest($request));

        if (! $selection instanceof ShareTrackingAttributionData) {
            return null;
        }

        $attribution = OwnerContext::withOwner(null, static fn (): ?AffiliateAttribution => app(ReadAttributions::class)->findSelectedLanding(
            $selection->id,
            $selection->linkId,
            [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()],
        ));

        if (! $attribution instanceof AffiliateAttribution
            || $attribution->attribution_type !== 'landing'
            || (string) $attribution->affiliate_link_id !== $selection->linkId) {
            return null;
        }

        $affiliate = $this->affiliateFor($attribution);
        $link = $this->linkFor($attribution);

        if (! $affiliate instanceof Affiliate
            || ! ShareTrackingProfile::isEligibleForNewCredit($affiliate)
            || ! $link instanceof AffiliateLink
            || $attribution->expires_at?->isPast()) {
            return null;
        }

        $browserSelection = ShareBrowserSelection::query()
            ->where('browser_key', $attribution->visitor_key)
            ->where('current_attribution_id', $attribution->getKey())
            ->first();
        $referredAt = $browserSelection?->getAttribute('accepted_at');

        if (! $referredAt instanceof CarbonInterface) {
            return null;
        }

        $isGuest = ShareTrackingProfile::isMarkedGuest($affiliate);
        $owner = $affiliate->owner;
        $referrerId = $isGuest
            ? $this->activeGuestClaimantId((string) $affiliate->getKey())
            : ($owner instanceof User ? (string) $owner->getKey() : null);

        return [
            'source' => new SignupAttributionSource(
                type: $isGuest ? SignupAttributionSourceType::ShareGuest : SignupAttributionSourceType::ShareMember,
                referrerUserId: $referrerId,
                affiliateId: (string) $affiliate->getKey(),
                affiliateLinkId: (string) $link->getKey(),
                affiliateAttributionId: (string) $attribution->getKey(),
            ),
            'referred_at' => $referredAt,
        ];
    }

    /** @return array{source: SignupAttributionSource, referred_at: CarbonInterface}|null */
    private function resolveCommercialAffiliate(Request $request): ?array
    {
        if (! $this->canReadCommercialCookie($request)) {
            return null;
        }

        $cookie = $request->cookie((string) config('affiliates.cookies.name', 'affiliate_session'));

        if (! is_string($cookie) || $cookie === '' || mb_strlen($cookie) > 120 || str_contains($cookie, "\0")) {
            return null;
        }

        // The private browser cookie identifies a source across account owner scopes.
        // Re-enter its verified owner before the package applies its normal lookup policy.
        $candidate = OwnerContext::withOwner(null, static fn (): ?AffiliateAttribution => app(ReadAttributions::class)->findGlobalActiveCookie($cookie));

        if (! $candidate instanceof AffiliateAttribution) {
            return null;
        }

        $affiliate = $this->affiliateFor($candidate);

        if (! $affiliate instanceof Affiliate
            || ShareTrackingProfile::isMarked($affiliate)
            || ! in_array($affiliate->purpose, [null, 'general'], true)
            || ! $affiliate->canBeAttributed()
            || $affiliate->deactivated_at !== null
            || $affiliate->paused_at !== null) {
            return null;
        }

        try {
            $owner = OwnerTupleParser::fromRow($affiliate, OwnerTupleColumns::forModelClass(Affiliate::class))->toOwnerModelOrFail();
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return null;
        }

        $resolvedAffiliateId = OwnerContext::withOwner(
            $owner,
            fn (): ?string => $this->attributions->affiliateIdForCookie($cookie),
        );

        if ($resolvedAffiliateId === null
            || (string) $candidate->affiliate_id !== $resolvedAffiliateId
            || (string) $affiliate->getKey() !== $resolvedAffiliateId) {
            return null;
        }

        $referredAt = $candidate->last_referred_at;

        if (! $referredAt instanceof CarbonInterface) {
            return null;
        }

        $link = $this->linkFor($candidate);

        if ($candidate->affiliate_link_id !== null && ! $link instanceof AffiliateLink) {
            return null;
        }

        return [
            'source' => new SignupAttributionSource(
                type: SignupAttributionSourceType::CommercialAffiliate,
                referrerUserId: $owner instanceof User ? (string) $owner->getKey() : null,
                affiliateId: (string) $affiliate->getKey(),
                affiliateLinkId: $link instanceof AffiliateLink ? (string) $link->getKey() : null,
                affiliateAttributionId: (string) $candidate->getKey(),
            ),
            'referred_at' => $referredAt,
        ];
    }

    private function affiliateFor(AffiliateAttribution $attribution): ?Affiliate
    {
        try {
            $owner = OwnerTupleParser::fromRow($attribution, OwnerTupleColumns::forModelClass(AffiliateAttribution::class))->toOwnerModelOrFail();
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return null;
        }

        $affiliate = Affiliate::query()->forOwner($owner)
            ->whereKey($attribution->affiliate_id)->first();

        if (! $affiliate instanceof Affiliate) {
            return null;
        }

        $affiliateOwner = OwnerTupleParser::fromRow($affiliate, OwnerTupleColumns::forModelClass(Affiliate::class), allowMalformed: true);
        $attributionOwner = OwnerTupleParser::fromRow($attribution, OwnerTupleColumns::forModelClass(AffiliateAttribution::class), allowMalformed: true);

        if ($affiliateOwner->isUnresolved()
            || $attributionOwner->isUnresolved()
            || $affiliateOwner->owner_type !== $attributionOwner->owner_type
            || (string) $affiliateOwner->owner_id !== (string) $attributionOwner->owner_id) {
            return null;
        }

        return $affiliate;
    }

    private function linkFor(AffiliateAttribution $attribution): ?AffiliateLink
    {
        if ($attribution->affiliate_link_id === null) {
            return null;
        }

        try {
            $owner = OwnerTupleParser::fromRow($attribution, OwnerTupleColumns::forModelClass(AffiliateAttribution::class))->toOwnerModelOrFail();
        } catch (InvalidArgumentException|ModelNotFoundException) {
            return null;
        }

        $link = OwnerContext::withOwner($owner, fn (): ?AffiliateLink => AffiliateLink::query()
            ->whereKey($attribution->affiliate_link_id)
            ->where('affiliate_id', $attribution->affiliate_id)
            ->first());

        return $link instanceof AffiliateLink && $link->isEnabled() ? $link : null;
    }

    private function activeGuestClaimantId(string $affiliateId): ?string
    {
        $claim = ShareProfileScope::guestClaims()
            ->where('affiliate_id', $affiliateId)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->first();

        $claimant = $claim instanceof AffiliateClaim
            && $claim->claimant_type === (new User)->getMorphClass()
            ? User::query()->whereKey($claim->claimant_id)->first()
            : null;

        return $claimant instanceof User ? (string) $claimant->getKey() : null;
    }

    private function canReadCommercialCookie(Request $request): bool
    {
        if (! (bool) config('affiliates.cookies.enabled', true)
            || ((bool) config('affiliates.cookies.respect_dnt', false) && $request->header('DNT') === '1')) {
            return false;
        }

        return ! (bool) config('affiliates.cookies.require_consent', false)
            || $request->boolean('affiliate_consent')
            || (bool) $request->cookie((string) config('affiliates.cookies.consent_cookie', 'affiliate_consent'));
    }
}
