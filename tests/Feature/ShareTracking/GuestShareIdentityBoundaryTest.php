<?php

declare(strict_types=1);

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Identity\Actions\ClaimAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Actions\IssueOwnershipCapability;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScope;
use App\Features\Identity\Api\SignupAttributionContext;
use App\Features\Identity\Api\SignupAttributionSource;
use App\Features\Identity\Api\SignupAttributionSourceType;
use App\Features\Identity\Api\SignupAttributionWorkflow;
use App\Features\Identity\Models\SignupAttribution;
use App\Features\ShareTracking\Api\GuestClaims;
use App\Features\ShareTracking\Api\GuestShareClaims;
use App\Features\ShareTracking\Api\ShareGuestClaimResult;
use App\Features\ShareTracking\EntryPoints\Livewire\Pages\DakwahLinkShow;
use App\Features\ShareTracking\Services\AffiliatesShareTrackingService;
use App\Features\ShareTracking\Services\Analytics\AffiliatesShareTrackingAnalyticsService;
use App\Features\ShareTracking\Services\ShareProfileScope;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use App\Shared\ShareTracking\ShareRequestContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

it('excludes unrelated package claims from share history and cleanup', function (array $metadata, bool $owned, string $purpose): void {
    config(['affiliates.owner.enabled' => false]);
    $user = User::factory()->create();
    $affiliate = new Affiliate([
        'code' => 'COMMERCIAL-BOUNDARY',
        'name' => 'Commercial identity',
        'purpose' => $purpose,
        'status' => Active::class,
        'commission_type' => 'percentage',
        'commission_rate' => 1000,
        'currency' => 'MYR',
        'metadata' => $metadata,
    ]);

    if ($owned) {
        $affiliate->assignOwner($user);
    }

    $affiliate->save();
    $capability = IssueOwnershipCapability::run($affiliate);
    $claim = ClaimAffiliateIdentity::run($capability['plaintext_secret'], $user->getMorphClass(), $user->getKey(), true);
    $link = AffiliateLink::query()->create([
        'affiliate_id' => $affiliate->getKey(),
        'destination_url' => route('events.index'),
        'tracking_url' => route('events.index').'?aff=COMMERCIAL-BOUNDARY',
    ]);
    $analytics = app(AffiliatesShareTrackingAnalyticsService::class);

    expect(app(GuestClaims::class)->lockMarkedGuestAffiliate((string) $affiliate->getKey()))->toBeFalse()
        ->and(app(GuestClaims::class)->activeClaimantId((string) $affiliate->getKey(), true))->toBeNull()
        ->and(ShareProfileScope::affiliateIdsForUser($user))->toBeEmpty()
        ->and($analytics->linksForUser($user))->toBeEmpty()
        ->and($analytics->findLinkForUser($user, (string) $link->getKey()))->toBeNull();

    app(AffiliatesShareTrackingService::class)->deleteUserTracking($user);

    expect($claim->fresh()->isActive())->toBeTrue()
        ->and($link->fresh()->deactivated_at)->toBeNull()
        ->and($affiliate->fresh())->not->toBeNull();
})->with([
    'commercial identity' => [[], false, 'general'],
    'purpose without marker' => [[], false, ShareTrackingProfile::PURPOSE_SHARE_GUEST],
    'string marker' => [[ShareTrackingProfile::MARKER_KEY => 'true', ShareTrackingProfile::KIND_KEY => ShareTrackingProfile::KIND_GUEST], false, 'general'],
    'owned guest marker' => [ShareTrackingProfile::guestMetadata(), true, 'general'],
]);

it('claims reads and revokes guest history with ownership enabled', function (bool $includeGlobal): void {
    config([
        'affiliates.owner.enabled' => true,
        'affiliates.owner.include_global' => $includeGlobal,
        'share-tracking.reporting.reporting_start' => '2026-10-01',
    ]);
    Model::clearBootedModels();
    $claimant = User::factory()->create();
    $unrelated = User::factory()->create();
    $signupBefore = User::factory()->create();
    $service = app(AffiliatesShareTrackingService::class);
    $identityService = app(AffiliatesShareTrackingService::class);
    $payload = $service->sharePayload(null, route('events.index'), 'Share', 'Page', 'web', ShareRequestContext::fromRequest(Request::create(route('events.index'))));
    $link = AffiliateLink::query()->forAffiliateOwner(null)->where('custom_slug', $payload['tracking_token'])->firstOrFail();
    $request = Request::create(route('share.claim.show'));
    $request->headers->set('X-Claim-Capability', $payload['guest_claim_capability']);
    $context = new SignupAttributionContext(
        affiliateSource: new SignupAttributionSource(
            SignupAttributionSourceType::ShareGuest,
            affiliateId: (string) $link->affiliate_id,
            affiliateLinkId: (string) $link->getKey(),
        )->toArray(),
    );
    $workflow = app(SignupAttributionWorkflow::class);
    $beforeAttribution = $workflow->recordForNewAccount((string) $signupBefore->getKey(), $context, true);
    expect($beforeAttribution->referrerAccountId)->toBeNull();

    OwnerContext::withOwner($unrelated, function () use ($claimant, $payload, $identityService, $request, $link, $unrelated): void {
        expect($identityService->claimPageState($claimant, $request)['state'])->toBe('available')
            ->and(app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), $payload['guest_claim_capability'], true))->toBe(ShareGuestClaimResult::Claimed)
            ->and(app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), $payload['guest_claim_capability'], true))->toBe(ShareGuestClaimResult::AlreadyClaimedByYou)
            ->and($identityService->claimPageState($claimant, $request)['state'])->toBe('claimed_by_you')
            ->and(ShareProfileScope::affiliateIdsForUser($claimant))->toContain((string) $link->affiliate_id);

        $analytics = app(AffiliatesShareTrackingAnalyticsService::class);
        expect($analytics->findLinkForUser($claimant, (string) $link->getKey()))->not->toBeNull()
            ->and($analytics->linksForUser($claimant))->toHaveCount(1)
            ->and($analytics->findLinkForUser($unrelated, (string) $link->getKey()))->toBeNull()
            ->and((string) OwnerContext::resolve()?->getKey())->toBe((string) $unrelated->getKey());

        $identityService->recordShareAction('copy_link', $claimant, (string) $payload['tracking_token']);

        expect(AffiliateTouchpoint::query()->globalOnly()
            ->where('affiliate_link_id', $link->getKey())
            ->where('touchpoint_type', 'outbound_share')
            ->exists())->toBeTrue()
            ->and((string) OwnerContext::resolve()?->getKey())->toBe((string) $unrelated->getKey());
    });

    expect((string) SignupAttribution::query()->findOrFail($beforeAttribution->id)->referrer_user_id)->toBe((string) $claimant->getKey());
    $signupAfter = User::factory()->create();
    $afterAttribution = OwnerContext::withOwner($unrelated, fn () => $workflow->recordForNewAccount((string) $signupAfter->getKey(), $context, true));
    expect((string) $afterAttribution->referrerAccountId)->toBe((string) $claimant->getKey());

    $claim = ShareProfileScope::guestClaims()->where('affiliate_id', $link->affiliate_id)->firstOrFail();
    $credential = AffiliateCredential::query()->withoutGlobalScope(OwnerScope::class)->where('affiliate_id', $link->affiliate_id)->firstOrFail();
    expect($credential->status)->toBe('revoked')
        ->and($claim->owner_id)->toBeNull();

    $analytics = app(AffiliatesShareTrackingAnalyticsService::class);
    $linkData = $analytics->findLinkForUser($claimant, (string) $link->getKey());
    expect($linkData)->not->toBeNull()
        ->and($analytics->linkDetailReport($claimant, $linkData, 14, 'UTC')->summary['outbound_shares'])->toBeGreaterThanOrEqual(1)
        ->and(fn () => $analytics->linkDetailReport($unrelated, $linkData, 14, 'UTC'))->toThrow(NotFoundHttpException::class);

    $page = Livewire::actingAs($claimant)->test(DakwahLinkShow::class, ['link' => (string) $link->getKey()]);
    $page->assertStatus(200);

    OwnerContext::withOwner($unrelated, fn () => $service->deleteUserTracking($claimant));

    $page->call('$refresh')->assertStatus(404);

    expect(fn () => $analytics->linkDetailReport($claimant, $linkData, 14, 'UTC'))->toThrow(NotFoundHttpException::class)
        ->and($claim->fresh()->status)->toBe('revoked')
        ->and($claim->fresh()->revoked_at)->not->toBeNull()
        ->and($link->fresh()->deactivated_at)->not->toBeNull()
        ->and(ShareProfileScope::affiliateIdsForUser($claimant))->toBeEmpty()
        ->and(app(GuestShareClaims::class)->claim((string) $claimant->getKey(), $claimant->getMorphClass(), $payload['guest_claim_capability'], true))->toBe(ShareGuestClaimResult::ClaimedByOther)
        ->and(AffiliateClaim::query()->withoutGlobalScope(OwnerScope::class)->where('affiliate_id', $link->affiliate_id)->count())->toBe(1);
})->with([
    'global records excluded from owner scope' => false,
    'global records included in owner scope' => true,
]);
