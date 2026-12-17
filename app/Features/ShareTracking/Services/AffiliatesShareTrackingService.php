<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use AIArmada\Affiliates\Data\AffiliateConversionData;
use AIArmada\Affiliates\Data\AffiliateOutcomeDisposition;
use AIArmada\Affiliates\Exceptions\SealedIdentityException as PackageSealedIdentityException;
use AIArmada\Affiliates\Features\Attribution\Actions\CreateTrackingLink;
use AIArmada\Affiliates\Features\Attribution\Actions\DeleteAttributions;
use AIArmada\Affiliates\Features\Attribution\Actions\DisarmAffiliateTracking;
use AIArmada\Affiliates\Features\Attribution\Actions\UpdateTrackingLink;
use AIArmada\Affiliates\Features\Attribution\Api\CustomerAssignmentRemovalGuard;
use AIArmada\Affiliates\Features\Attribution\Api\TrackingLinkAdministration;
use AIArmada\Affiliates\Features\Attribution\Data\TrackingLinkSubjectData;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateAttribution;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadAttributions;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadTrackingLinks;
use AIArmada\Affiliates\Features\Conversions\Actions\RemoveNonfinancialConversions;
use AIArmada\Affiliates\Features\Conversions\Api\OutcomePosting;
use AIArmada\Affiliates\Features\Conversions\Models\AffiliateConversion;
use AIArmada\Affiliates\Features\Conversions\States\ApprovedConversion;
use AIArmada\Affiliates\Features\Conversions\States\ConversionStatus;
use AIArmada\Affiliates\Features\Fraud\Api\FraudSignalStatus;
use AIArmada\Affiliates\Features\Fraud\Models\AffiliateFraudSignal;
use AIArmada\Affiliates\Features\Identity\Actions\CreateGlobalAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Actions\RevalidateIdentitySeal;
use AIArmada\Affiliates\Features\Identity\Actions\RevokeAffiliateActivityCredentials;
use AIArmada\Affiliates\Features\Identity\Actions\RevokeAffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Actions\TouchActivityCredential;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateLifecycleReference;
use AIArmada\Affiliates\Features\Identity\Api\AffiliateRemoval;
use AIArmada\Affiliates\Features\Identity\Api\ConversionBeneficiaryReader;
use AIArmada\Affiliates\Features\Identity\Api\GlobalAffiliateIdentityData;
use AIArmada\Affiliates\Features\Identity\Api\IssuedGlobalAffiliateIdentity;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateCredential;
use AIArmada\Affiliates\Features\Identity\Models\AffiliateOwnershipCapability;
use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use AIArmada\Affiliates\Support\IpHasher;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleColumns;
use AIArmada\CommerceSupport\Support\OwnerTuple\OwnerTupleParser;
use AIArmada\Links\Models\Link;
use AIArmada\Rewards\Features\Entitlements\EntryPoints\Jobs\EvaluateRewardEntitlementJob;
use App\Features\Referrals\Api\ReferralOutcomeWorkflow;
use App\Features\ShareTracking\Api\ActivityRewardBusinessKey;
use App\Features\ShareTracking\Api\BrowserSelectionWriter;
use App\Features\ShareTracking\Api\CreateLandingAttributionData;
use App\Features\ShareTracking\Api\CreateOutboundShareAttributionData;
use App\Features\ShareTracking\Api\Data\ShareSubject;
use App\Features\ShareTracking\Api\Data\ShareTrackingAttributionData;
use App\Features\ShareTracking\Api\Data\ShareTrackingLinkData;
use App\Features\ShareTracking\Api\Data\ShareTrackingOutcomeData;
use App\Features\ShareTracking\Api\EffectReceipts;
use App\Features\ShareTracking\Api\EffectReceiptSnapshot;
use App\Features\ShareTracking\Api\FinancialObligationReader;
use App\Features\ShareTracking\Api\LandingAttributionReceipt;
use App\Features\ShareTracking\Api\LandingAttributionWriter;
use App\Features\ShareTracking\Api\MemberAffiliateProfileWriter;
use App\Features\ShareTracking\Api\OutboundShareAttributionWriter;
use App\Features\ShareTracking\Api\OutboundShareTouchpointData;
use App\Features\ShareTracking\Api\OutboundShareTouchpointWriter;
use App\Features\ShareTracking\Api\PassiveNavigationAttributionWriter;
use App\Features\ShareTracking\Api\ShareOutcomeBusinessKey;
use App\Features\ShareTracking\Api\ShareOutcomeType;
use App\Features\ShareTracking\Api\ShareTrackingContract;
use App\Features\ShareTracking\Api\SourceAttributionReceipts;
use App\Features\ShareTracking\Api\VisitTouchpointData;
use App\Features\ShareTracking\Api\VisitTouchpointWriter;
use App\Features\ShareTracking\Exceptions\SealedGuestIdentityException;
use App\Features\ShareTracking\Exceptions\ShareProfileNotEligibleException;
use App\Features\ShareTracking\Models\ShareBrowserSelection;
use App\Features\ShareTracking\Models\ShareOutcomeCorrection;
use App\Features\ShareTracking\Models\ShareSourceAttributionReceipt;
use App\Features\ShareTracking\Persistence\CommittedVisitLookup;
use App\Features\ShareTracking\Support\ShareTrackingFinance;
use App\Features\ShareTracking\Support\ShareTrackingMeasurement;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use App\Shared\Auth\AccountActor;
use App\Shared\ShareTracking\ShareRequestContext;
use Carbon\CarbonInterface;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Throwable;

final readonly class AffiliatesShareTrackingService implements ShareTrackingContract
{
    private const int SHARE_TOKEN_LENGTH = 16;

    /**
     * Issued identity secrets are package-generated 64-char lowercase hex
     * strings; only their SHA-256 verifiers are stored.
     */
    private const string IDENTITY_SECRET_PATTERN = '/^[0-9a-f]{64}$/';

    public function __construct(
        private ShareTrackingUrlService $shareTrackingUrlService,
        private CreateTrackingLink $createTrackingLink,
        private UpdateTrackingLink $updateTrackingLink,
        private TrackingLinkAdministration $trackingLinks,
        private OutcomePosting $recordAffiliateOutcome,
        private FinancialObligationReader $financialObligations,
        private BrowserSelectionWriter $browserSelections,
        private EffectReceipts $effectReceipts,
        private SourceAttributionReceipts $sourceReceipts,
        private LandingAttributionWriter $landingAttributions,
        private MemberAffiliateProfileWriter $memberAffiliateProfiles,
        private OutboundShareAttributionWriter $outboundShareAttributions,
        private OutboundShareTouchpointWriter $outboundShareTouchpoints,
        private PassiveNavigationAttributionWriter $passiveNavigationAttributions,
        private VisitTouchpointWriter $visitTouchpoints,
        private CreateGlobalAffiliateIdentity $createGlobalAffiliateIdentity,
        private TouchActivityCredential $touchActivityCredential,
        private RevokeAffiliateActivityCredentials $revokeActivityCredentials,
        private DisarmAffiliateTracking $disarmAffiliateTracking,
        private RemoveNonfinancialConversions $removeNonfinancialConversions,
        private DeleteAttributions $deleteAttributions,
        private AffiliateRemoval $affiliateRemoval,
        private CustomerAssignmentRemovalGuard $customerAssignmentGuard,
    ) {}

    /**
     * @return list<string>
     */
    public function supportedProviders(): array
    {
        return $this->shareTrackingUrlService->supportedProviders();
    }

    /**
     * @return list<string>
     */
    public function supportedChannels(): array
    {
        return $this->shareTrackingUrlService->trackedChannels();
    }

    /**
     * @return list<string>
     */
    public function supportedOrigins(): array
    {
        return $this->shareTrackingUrlService->supportedOrigins();
    }

    /**
     * @return array<string, mixed>
     */
    public function sharePayload(?AccountActor $user, string $url, string $shareText, ?string $fallbackTitle = null, ?string $origin = null, ?ShareRequestContext $request = null): array
    {
        $httpRequest = $request?->toRequest();
        $user = $user instanceof AccountActor ? $this->resolveActorUser($user) : null;
        $resolvedOrigin = $this->resolveShareOrigin($origin);

        if ($user instanceof User) {
            return OwnerContext::withOwner($user, fn (): array => $this->buildTrackedSharePayload(
                $this->createOrReuseAffiliateLinkForAffiliate(
                    $this->ensureAffiliateForUser($user),
                    $url,
                    $fallbackTitle,
                    $resolvedOrigin,
                ),
                $shareText,
                $fallbackTitle,
            ));
        }

        if ($httpRequest instanceof Request) {
            return OwnerContext::withOwner(null, function () use ($httpRequest, $url, $fallbackTitle, $resolvedOrigin, $shareText): array {
                [$link, $issuedCredential, $issuedClaimCapability] = $this->createOrReuseGuestAffiliateLink(
                    $httpRequest,
                    $url,
                    $fallbackTitle,
                    $resolvedOrigin,
                );

                return $this->buildTrackedSharePayload($link, $shareText, $fallbackTitle, $issuedCredential, $issuedClaimCapability);
            });
        }

        $shareUrl = $this->shareTrackingUrlService->normalizeAbsoluteInternalUrl($url);
        $channelUrls = $this->shareTrackingUrlService->channelUrls($shareUrl);

        return [
            'url' => $shareUrl,
            'platform_links' => $this->shareTrackingUrlService->platformLinks($shareUrl, $shareText),
            'channel_urls' => $channelUrls,
            'copy_link' => [
                'url' => $channelUrls['copy_link'] ?? $shareUrl,
            ],
            'native_share' => $this->nativeSharePayload(
                $channelUrls['native_share'] ?? $shareUrl,
                $shareText,
                $fallbackTitle,
            ),
            'origin' => $resolvedOrigin,
            'supported_channels' => $this->supportedChannels(),
            'supported_origins' => $this->supportedOrigins(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function redirectLinks(string $url, string $shareText, ?string $fallbackTitle = null): array
    {
        $normalizedUrl = $this->shareTrackingUrlService->normalizeAbsoluteInternalUrl($url);
        $query = [
            'url' => $normalizedUrl,
            'text' => $shareText,
        ];

        if (filled($fallbackTitle)) {
            $query['title'] = $fallbackTitle;
        }

        return collect($this->supportedProviders())
            ->mapWithKeys(fn (string $provider): array => [
                $provider => route('share.redirect', ['provider' => $provider] + $query),
            ])
            ->all();
    }

    public function redirectUrl(
        string $provider,
        ?AccountActor $user,
        string $url,
        string $shareText,
        ?string $fallbackTitle = null,
        ?string $origin = null,
        ?ShareRequestContext $request = null,
    ): string {
        $httpRequest = $request?->toRequest();
        $user = $user instanceof AccountActor ? $this->resolveActorUser($user) : null;

        if ($user instanceof User) {
            try {
                return OwnerContext::withOwner($user, function () use ($provider, $user, $url, $shareText, $fallbackTitle, $origin, $httpRequest): string {
                    $link = $this->createOrReuseAffiliateLinkForAffiliate(
                        $this->ensureAffiliateForUser($user),
                        $url,
                        $fallbackTitle,
                        $origin,
                    );

                    DB::transaction(function () use ($link, $user, $provider, $httpRequest): void {
                        $lockedLink = $this->lockedEligibleShareLink($link);

                        if (! $lockedLink instanceof AffiliateLink) {
                            throw new InvalidArgumentException('This share link has been disabled. Ask an administrator to review it before sharing again.');
                        }

                        $this->recordOutboundShare($lockedLink, $user, $provider, $httpRequest);
                    });

                    return $this->shareTrackingUrlService->platformLinks($this->shortUrlForLink($link), $shareText)[$provider] ?? $url;
                });
            } catch (ShareProfileNotEligibleException) {
                $shareTarget = $this->shareTrackingUrlService->classifyShareTarget($url, $fallbackTitle);
                $shareUrl = $shareTarget['destination_url'];

                return $this->shareTrackingUrlService->platformLinks($shareUrl, $shareText)[$provider] ?? $shareUrl;
            }
        }

        if ($httpRequest instanceof Request) {
            return OwnerContext::withOwner(null, function () use ($provider, $url, $shareText, $fallbackTitle, $origin, $httpRequest): string {
                [$link] = $this->createOrReuseGuestAffiliateLink($httpRequest, $url, $fallbackTitle, $origin);

                DB::transaction(function () use ($link, $provider, $httpRequest): void {
                    $lockedLink = $this->lockedEligibleShareLink($link);

                    if (! $lockedLink instanceof AffiliateLink) {
                        throw new InvalidArgumentException('This share link has been disabled. Ask an administrator to review it before sharing again.');
                    }

                    $this->recordOutboundShare($lockedLink, null, $provider, $httpRequest);
                });

                return $this->shareTrackingUrlService->platformLinks($this->shortUrlForLink($link), $shareText)[$provider] ?? $url;
            });
        }

        $shareUrl = $this->shareTrackingUrlService->normalizeAbsoluteInternalUrl($url);

        return $this->shareTrackingUrlService->platformLinks($shareUrl, $shareText)[$provider] ?? $shareUrl;
    }

    public function attributedUrl(AccountActor $user, string $url, ?string $fallbackTitle = null, ?string $origin = null): string
    {
        $user = $this->resolveActorUser($user);

        return OwnerContext::withOwner($user, fn (): string => $this->shortUrlForLink($this->createOrReuseAffiliateLink($user, $url, $fallbackTitle, $origin)));
    }

    public function recordShareAction(
        string $provider,
        ?AccountActor $user,
        string $trackingToken,
        ?ShareRequestContext $request = null,
    ): void {
        $httpRequest = $request?->toRequest();
        $user = $user instanceof AccountActor ? $this->resolveOptionalActorUser($user) : null;
        $link = $this->resolveLinkFromTrackingToken($trackingToken, $user, $httpRequest);

        if (! $link instanceof AffiliateLink) {
            throw new InvalidArgumentException('The share tracking token is invalid. Refresh the page and try sharing again.');
        }

        $owner = $this->ownerForAffiliateLink($link);

        DB::transaction(fn (): mixed => OwnerContext::withOwner($owner, function () use ($link, $user, $provider, $httpRequest): void {
            $lockedLink = $this->lockedEligibleShareLink($link);

            if (! $lockedLink instanceof AffiliateLink) {
                throw new InvalidArgumentException('The share tracking token is invalid. Refresh the page and try sharing again.');
            }

            $this->recordOutboundShare($lockedLink, $user, $provider, $httpRequest);
        }));
    }

    public function captureRequest(ShareRequestContext $request): ?string
    {
        $httpRequest = $request->toRequest();
        $cookieState = $this->readCookieState($httpRequest);

        if (! $httpRequest->isMethod('GET') || $httpRequest->expectsJson() || $httpRequest->ajax() || $this->isBotRequest($httpRequest)) {
            return $cookieState['encoded'] ?? null;
        }

        if (! $this->shareTrackingUrlService->isPublicTrackableNavigation($httpRequest)) {
            return $cookieState['encoded'] ?? null;
        }

        $parameter = (string) config('share-tracking.query_parameter', 'share');
        $shareToken = $httpRequest->query($parameter);
        $incomingBrowserKey = $cookieState['visitor_key'] ?? null;
        $browserKey = is_string($incomingBrowserKey) && $incomingBrowserKey !== '' && mb_strlen($incomingBrowserKey) <= 160
            ? $incomingBrowserKey
            : (string) Str::ulid();
        $shareProvider = $this->shareProviderFromRequest($httpRequest);

        if (is_string($shareToken) && $shareToken !== '') {
            $link = $this->resolveLinkFromShareToken($shareToken);

            if (! $link instanceof AffiliateLink) {
                return DB::transaction(function () use ($browserKey): string {
                    $selectionId = $this->browserSelections->lockExisting($browserKey);

                    if ($selectionId !== null) {
                        $this->browserSelections->clear($selectionId, $browserKey);
                    }

                    return $this->encodeCookieState($browserKey, '');
                }, 3);
            }

            return DB::transaction(fn (): string => OwnerContext::withOwner($this->ownerForAffiliateLink($link), function () use ($link, $httpRequest, $browserKey, $shareProvider): string {
                $selectionId = $this->browserSelections->lockOrCreate($browserKey);
                $lockedLink = $this->lockedEligibleShareLink($link);

                if (! $lockedLink instanceof AffiliateLink) {
                    $this->browserSelections->clear($selectionId, $browserKey);

                    return $this->encodeCookieState($browserKey, '');
                }

                $current = $this->lockedBrowserWinner($selectionId, $browserKey);
                $safeUrl = $this->minimalPersistedUrl($httpRequest->fullUrl());
                $deduped = $this->dedupeVisitExists($browserKey, (string) $lockedLink->getKey(), $safeUrl);

                if ($deduped) {
                    if ($current instanceof AffiliateAttribution
                        && $this->isSameExplicitLanding($current, $lockedLink, $shareProvider)) {
                        return $this->encodeCookieState($browserKey, (string) $current->cookie_value);
                    }

                    $attribution = $this->createLandingAttribution($lockedLink, $httpRequest, $browserKey, $shareProvider);

                    $this->browserSelections->accept($selectionId, $attribution->attributionId, $attribution->acceptedAt);

                    return $this->encodeCookieState($browserKey, $attribution->cookieValue);
                }

                $attribution = $this->createLandingAttribution($lockedLink, $httpRequest, $browserKey, $shareProvider);

                $this->browserSelections->accept($selectionId, $attribution->attributionId, $attribution->acceptedAt);

                $this->recordVisitTouchpoint($attribution, $httpRequest, 'landing', $safeUrl);

                return $this->encodeCookieState($browserKey, $attribution->cookieValue);
            }), 3);
        }

        $navigationBrowserKey = $this->browserKeyFromRequest($httpRequest);

        if ($navigationBrowserKey === null) {
            return $cookieState['encoded'] ?? null;
        }

        $committedWinner = $this->resolveActiveAffiliateAttribution($httpRequest);

        if ($committedWinner instanceof AffiliateAttribution) {
            $linkId = (string) $committedWinner->affiliate_link_id;
            $safeUrl = $this->minimalPersistedUrl($httpRequest->fullUrl());

            $alreadyVisited = $linkId !== '' && OwnerContext::withOwner(
                $this->ownerForAffiliateAttribution($committedWinner),
                fn (): bool => $this->dedupeVisitExists($navigationBrowserKey, $linkId, $safeUrl),
            );

            if ($alreadyVisited) {
                return $this->encodeCookieState($navigationBrowserKey, (string) $committedWinner->cookie_value);
            }
        }

        return DB::transaction(function () use ($httpRequest, $navigationBrowserKey): string {
            $selectionId = $this->browserSelections->lockExisting($navigationBrowserKey);

            if ($selectionId === null) {
                return $this->encodeCookieState($navigationBrowserKey, '');
            }

            $winner = $this->lockedBrowserWinner($selectionId, $navigationBrowserKey);

            if (! $winner instanceof AffiliateAttribution) {
                $this->browserSelections->clear($selectionId, $navigationBrowserKey);

                return $this->encodeCookieState($navigationBrowserKey, '');
            }

            return OwnerContext::withOwner($this->ownerForAffiliateAttribution($winner), function () use ($winner, $httpRequest, $navigationBrowserKey): string {
                $safeUrl = $this->minimalPersistedUrl($httpRequest->fullUrl());
                $linkId = (string) $winner->affiliate_link_id;

                if ($linkId !== '' && $this->dedupeVisitExists($navigationBrowserKey, $linkId, $safeUrl)) {
                    return $this->encodeCookieState($navigationBrowserKey, (string) $winner->cookie_value);
                }

                $this->passiveNavigationAttributions->touchPassiveNavigation((string) $winner->getKey());

                $kind = $safeUrl === (string) $winner->landing_url ? 'return' : 'navigated';
                $this->recordVisitTouchpoint($winner, $httpRequest, $kind, $safeUrl);

                return $this->encodeCookieState($navigationBrowserKey, (string) $winner->cookie_value);
            });
        }, 3);
    }

    public function resolveActiveAttribution(?ShareRequestContext $request = null): ?ShareTrackingAttributionData
    {
        $attribution = $this->resolveActiveAffiliateAttribution($request?->toRequest());

        return $attribution instanceof AffiliateAttribution ? $this->mapAttribution($attribution) : null;
    }

    public function recordSignup(AccountActor $user, ?ShareRequestContext $requestContext = null): ?ShareTrackingOutcomeData
    {
        $user = $this->resolveActorUser($user);

        return $this->recordOutcome(
            type: ShareOutcomeType::Signup,
            businessKey: ShareOutcomeBusinessKey::signup((string) $user->getKey()),
            actor: $user,
            request: $requestContext,
            metadata: [
                'signed_up_user_id' => $user->getKey(),
            ],
            occurredAt: $user->created_at ?? now(),
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function recordOutcome(
        ShareOutcomeType $type,
        string $businessKey,
        ?ShareSubject $subject = null,
        ?AccountActor $actor = null,
        ?ShareRequestContext $request = null,
        array $metadata = [],
        ?CarbonInterface $occurredAt = null,
    ): ?ShareTrackingOutcomeData {
        $httpRequest = $request?->toRequest();
        $parsed = ShareOutcomeBusinessKey::parse($businessKey, $type);
        $businessKey = $parsed['namespace'].':'.$parsed['outcome_type'].':'.$parsed['source_transition_id'];
        $sourceTransitionId = $parsed['source_transition_id'];
        $occurredAt ??= now();

        $receipt = ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->first();

        if ($receipt instanceof ShareSourceAttributionReceipt) {
            $this->dispatchReferralQualification($type, $businessKey);
            $this->dispatchActivityRewardIfUnattributed($type, $sourceTransitionId, $businessKey);

            return $this->mapReceiptReplay($receipt, $businessKey);
        }

        $browserKey = $this->browserKeyFromRequest($httpRequest);

        $outcome = DB::transaction(function () use ($browserKey, $type, $businessKey, $sourceTransitionId, $subject, $metadata, $actor, $occurredAt): ?ShareTrackingOutcomeData {
            $selectionId = is_string($browserKey) ? $this->browserSelections->lockExisting($browserKey) : null;
            $winner = $selectionId !== null
                ? $this->lockedBrowserWinner($selectionId, $browserKey)
                : null;

            if ($selectionId !== null && ! $winner instanceof AffiliateAttribution && $this->browserSelections->currentAttributionId($selectionId) !== null) {
                $this->browserSelections->clear($selectionId, $browserKey);
            }

            $owner = $winner instanceof AffiliateAttribution
                ? $this->ownerForAffiliateAttribution($winner)
                : null;

            return OwnerContext::withOwner($owner, function () use ($winner, $type, $businessKey, $sourceTransitionId, $subject, $metadata, $actor, $occurredAt): ?ShareTrackingOutcomeData {
                $existingReceipt = ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->lockForUpdate()->first();

                if ($existingReceipt instanceof ShareSourceAttributionReceipt) {
                    return $this->mapReceiptReplay($existingReceipt, $businessKey);
                }

                $existingConversion = AffiliateConversion::query()
                    ->where('idempotency_key', hash('sha256', $businessKey))
                    ->lockForUpdate()
                    ->first();

                if ($existingConversion instanceof AffiliateConversion) {
                    $storedAttribution = $existingConversion->affiliate_attribution_id !== null
                        ? AffiliateAttribution::query()->where('affiliate_id', $existingConversion->affiliate_id)->whereKey($existingConversion->affiliate_attribution_id)->first()
                        : null;

                    if ($storedAttribution instanceof AffiliateAttribution) {
                        $this->sourceReceipts->freezeAttributed(
                            type: $type,
                            businessKey: $businessKey,
                            sourceTransitionId: $sourceTransitionId,
                            attributionId: (string) $storedAttribution->getKey(),
                            provenance: ShareSourceAttributionReceipt::PROVENANCE_SYSTEM,
                            definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                            occurredAt: $occurredAt,
                        );
                    } else {
                        $this->sourceReceipts->freezeUnattributed(
                            type: $type,
                            businessKey: $businessKey,
                            sourceTransitionId: $sourceTransitionId,
                            provenance: ShareSourceAttributionReceipt::PROVENANCE_SYSTEM,
                            definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                            occurredAt: $occurredAt,
                        );
                    }

                    if ($this->isInvalidConversion($existingConversion)) {
                        return null;
                    }

                    return $this->mapOutcome($existingConversion);
                }

                if (! $winner instanceof AffiliateAttribution) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_COOKIE,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                $lockedLink = $this->lockedEligibleShareLink($winner->affiliate_link_id);

                if (! $lockedLink instanceof AffiliateLink
                    || (string) $winner->affiliate_id !== (string) $lockedLink->affiliate_id) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_COOKIE,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                /** @var Affiliate $lockedAffiliate */
                $lockedAffiliate = $this->affiliateForLink($lockedLink);

                if ($this->isProvenSelfCredit($lockedAffiliate, $winner, $actor)) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_COOKIE,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                $frozen = $this->sourceReceipts->freezeAttributed(
                    type: $type,
                    businessKey: $businessKey,
                    sourceTransitionId: $sourceTransitionId,
                    attributionId: (string) $winner->getKey(),
                    provenance: ShareSourceAttributionReceipt::PROVENANCE_COOKIE,
                    definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                    occurredAt: $occurredAt,
                );

                if (! $frozen->isAttributed() || $frozen->attributionId !== (string) $winner->getKey()) {
                    return $this->mapReceiptReplayAttribution($frozen->attributionId, $businessKey);
                }

                $linkId = $this->nullableString($winner->affiliate_link_id) ?? '';
                $sharerUserId = $this->nullableString($winner->sharer_user_id);
                $link = $linkId !== '' ? AffiliateLink::query()->find($linkId) : null;
                $subjectData = $this->resolveOutcomeSubjectData($subject, $winner, $link);

                $result = $this->recordAffiliateOutcome->post(
                    attributionId: (string) $winner->getKey(),
                    conversionType: $type->value,
                    businessKey: $businessKey,
                    payload: [
                        'subject_type' => $subjectData['subject_type'],
                        'subject_key' => $subjectData['subject_key'],
                        'subject_id' => $subjectData['subject_id'],
                        'subject_instance' => 'default',
                        'subject_title_snapshot' => Str::limit($subjectData['title_snapshot'], 200, ''),
                        'commission_currency' => (string) config('affiliates.currency.default', 'MYR'),
                        'status' => ApprovedConversion::class,
                        'channel' => $winner->channel,
                        'origin' => $winner->origin,
                        'affiliate_link_id' => $winner->affiliate_link_id,
                        'sharer_user_id' => $sharerUserId ?: null,
                        'actor_user_id' => $actor?->actorId(),
                        'occurred_at' => $occurredAt,
                        'approved_at' => $occurredAt,
                        'dispatch_event' => false,
                        'metadata' => $metadata,
                    ],
                );

                if ($result->disposition === AffiliateOutcomeDisposition::NoAffiliate) {
                    return null;
                }

                if ($result->disposition === AffiliateOutcomeDisposition::Replayed) {
                    $stored = $result->conversion instanceof AffiliateConversionData
                        ? AffiliateConversion::query()->whereKey($result->conversion->id)->first()
                        : null;

                    if (! $stored instanceof AffiliateConversion || $this->isInvalidConversion($stored)) {
                        return null;
                    }

                    return $this->mapOutcome($stored);
                }

                if ($result->disposition === AffiliateOutcomeDisposition::Rejected) {
                    return null;
                }

                $conversion = $result->conversion instanceof AffiliateConversionData
                    ? AffiliateConversion::query()->whereKey($result->conversion->id)->firstOrFail()
                    : AffiliateConversion::query()->where('idempotency_key', hash('sha256', $businessKey))->firstOrFail();

                $this->freezeEffectReceipt($businessKey, $conversion, $linkId);

                return $this->mapOutcome($conversion);
            });
            // Concurrent same-key inserts deadlock on gap locks under
            // InnoDB; the retry replays the committed winner decision.
        }, 3);

        $this->dispatchReferralQualification($type, $businessKey);
        $this->dispatchActivityRewardIfUnattributed($type, $sourceTransitionId, $businessKey);

        return $outcome;
    }

    private function dispatchActivityRewardIfUnattributed(
        ShareOutcomeType $type,
        string $sourceTransitionId,
        string $shareBusinessKey,
    ): void {
        $receipt = ShareSourceAttributionReceipt::query()
            ->where('business_key', $shareBusinessKey)
            ->first();

        if (! $receipt instanceof ShareSourceAttributionReceipt || $receipt->isAttributed()) {
            return;
        }

        $activityBusinessKey = ActivityRewardBusinessKey::for($type, $sourceTransitionId);

        EvaluateRewardEntitlementJob::dispatch($activityBusinessKey)->afterCommit();
    }

    private function dispatchReferralQualification(ShareOutcomeType $type, string $businessKey): void
    {
        if (! in_array($type, [ShareOutcomeType::EventRegistration, ShareOutcomeType::EventCheckin], true)) {
            return;
        }

        try {
            app(ReferralOutcomeWorkflow::class)->scheduleQualification($businessKey);
        } catch (Throwable $exception) {
            Log::warning('Referral qualification dispatch failed after a committed share outcome.', [
                'business_key' => $businessKey,
                'exception' => $exception,
            ]);
        }
    }

    private function mapReceiptReplay(ShareSourceAttributionReceipt $receipt, string $businessKey): ?ShareTrackingOutcomeData
    {
        return $this->mapReceiptReplayAttribution($receipt->attribution_id, $businessKey);
    }

    private function mapReceiptReplayAttribution(?string $attributionId, string $businessKey): ?ShareTrackingOutcomeData
    {
        if ($attributionId === null) {
            return null;
        }

        $conversion = AffiliateConversion::query()->where('idempotency_key', hash('sha256', $businessKey))->first();

        if (! $conversion instanceof AffiliateConversion || $this->isInvalidConversion($conversion)) {
            return null;
        }

        return $this->mapOutcome($conversion);
    }

    private function isAlignedInheritedLineage(AffiliateConversion $childConversion, string $sourceBusinessKey): bool
    {
        if ($childConversion->affiliate_attribution_id === null) {
            return false;
        }

        $sourceConversion = AffiliateConversion::query()
            ->where('idempotency_key', hash('sha256', $sourceBusinessKey))
            ->first();

        if (! $sourceConversion instanceof AffiliateConversion || $sourceConversion->affiliate_attribution_id === null) {
            return false;
        }

        if ((string) $childConversion->affiliate_id !== (string) $sourceConversion->affiliate_id
            || (string) $childConversion->affiliate_attribution_id !== (string) $sourceConversion->affiliate_attribution_id
            || $childConversion->affiliate_link_id !== $sourceConversion->affiliate_link_id
            || $childConversion->affiliate_program_id !== $sourceConversion->affiliate_program_id
            || $childConversion->owner_type !== $sourceConversion->owner_type
            || (string) $childConversion->owner_id !== (string) $sourceConversion->owner_id) {
            return false;
        }

        $metadata = is_array($childConversion->metadata) ? $childConversion->metadata : [];
        $hasSourceBusinessKeyStamp = array_key_exists('inherited_source_business_key', $metadata);
        $hasSourceConversionStamp = array_key_exists('inherited_source_conversion_id', $metadata);

        if (! $hasSourceBusinessKeyStamp || ! $hasSourceConversionStamp) {
            return false;
        }

        return $metadata['inherited_source_business_key'] === $sourceBusinessKey
            && $metadata['inherited_source_conversion_id'] === (string) $sourceConversion->getKey();
    }

    private function alignedInheritedReplayConversion(string $businessKey, string $sourceBusinessKey, ?string $receiptAttributionId, ?string $expectedAttributionId = null): ?AffiliateConversion
    {
        $childConversion = AffiliateConversion::query()->where('idempotency_key', hash('sha256', $businessKey))->first();

        if (! $childConversion instanceof AffiliateConversion) {
            return null;
        }

        if ($receiptAttributionId !== null && (string) $childConversion->affiliate_attribution_id !== $receiptAttributionId) {
            return null;
        }

        if ($expectedAttributionId !== null && (string) $childConversion->affiliate_attribution_id !== $expectedAttributionId) {
            return null;
        }

        return $this->isAlignedInheritedLineage($childConversion, $sourceBusinessKey) ? $childConversion : null;
    }

    private function isInvalidConversion(AffiliateConversion $conversion): bool
    {
        $status = $conversion->getAttribute('status');

        $value = $status instanceof ConversionStatus
            ? $status->getValue()
            : (string) $status;

        return in_array($value, ['rejected', 'reversed'], true);
    }

    private function freezeEffectReceipt(string $businessKey, AffiliateConversion $conversion, string $linkId): EffectReceiptSnapshot
    {
        return $this->effectReceipts->ensureProjection(
            businessKey: $businessKey,
            conversionId: (string) $conversion->getKey(),
            affiliateId: (string) $conversion->affiliate_id,
            linkId: $linkId,
        );
    }

    /**
     * Record an outcome inheriting frozen source provenance, never the
     * current browser cookie. Used for registration-linked attendance
     * (self or staff-assisted), including attendance later than 30 days.
     * Current link disablement cannot erase accrued provenance.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordInheritedOutcome(
        ShareOutcomeType $type,
        string $businessKey,
        string $sourceBusinessKey,
        ?ShareSubject $subject = null,
        ?AccountActor $actor = null,
        array $metadata = [],
        ?CarbonInterface $occurredAt = null,
    ): ?ShareTrackingOutcomeData {
        $parsed = ShareOutcomeBusinessKey::parse($businessKey, $type);
        $businessKey = $parsed['namespace'].':'.$parsed['outcome_type'].':'.$parsed['source_transition_id'];
        $sourceTransitionId = $parsed['source_transition_id'];
        $occurredAt ??= now();

        $sourceBusinessKey = trim($sourceBusinessKey);

        if ($sourceBusinessKey === '' || mb_strlen($sourceBusinessKey) > 191) {
            throw new InvalidArgumentException('Source business key must be a non-empty bounded identity.');
        }

        $this->assertValidInheritancePairing($type, $sourceBusinessKey);

        $receipt = ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->first();

        if ($receipt instanceof ShareSourceAttributionReceipt) {
            if ($receipt->isAttributed()) {
                $childConversion = $this->alignedInheritedReplayConversion($businessKey, $sourceBusinessKey, (string) $receipt->attribution_id);

                if (! $childConversion instanceof AffiliateConversion) {
                    return null;
                }

                $this->dispatchReferralQualification($type, $businessKey);
                $this->dispatchActivityRewardIfUnattributed($type, $sourceTransitionId, $businessKey);

                return $this->isInvalidConversion($childConversion) ? null : $this->mapOutcome($childConversion);
            }

            $this->dispatchReferralQualification($type, $businessKey);
            $this->dispatchActivityRewardIfUnattributed($type, $sourceTransitionId, $businessKey);

            return null;
        }

        $replayRejected = false;
        $outcome = DB::transaction(function () use ($type, $businessKey, $sourceTransitionId, $sourceBusinessKey, $subject, $metadata, $actor, $occurredAt, &$replayRejected): ?ShareTrackingOutcomeData {
            $replayRejected = false;
            $sourceAttribution = $this->lockedValidInheritanceSource($sourceBusinessKey);

            $owner = $sourceAttribution instanceof AffiliateAttribution
                ? $this->ownerForAffiliateAttribution($sourceAttribution)
                : null;

            return OwnerContext::withOwner($owner, function () use ($sourceAttribution, $sourceBusinessKey, $type, $businessKey, $sourceTransitionId, $subject, $metadata, $actor, $occurredAt, &$replayRejected): ?ShareTrackingOutcomeData {
                $existingReceipt = ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->lockForUpdate()->first();

                if ($existingReceipt instanceof ShareSourceAttributionReceipt) {
                    if (! $existingReceipt->isAttributed()) {
                        return null;
                    }

                    $childConversion = $this->alignedInheritedReplayConversion(
                        $businessKey,
                        $sourceBusinessKey,
                        (string) $existingReceipt->attribution_id,
                        $sourceAttribution instanceof AffiliateAttribution ? (string) $sourceAttribution->getKey() : null,
                    );

                    if (! $childConversion instanceof AffiliateConversion) {
                        $replayRejected = true;

                        return null;
                    }

                    return $this->isInvalidConversion($childConversion) ? null : $this->mapOutcome($childConversion);
                }

                $existingConversion = AffiliateConversion::query()
                    ->where('idempotency_key', hash('sha256', $businessKey))
                    ->first();

                if ($existingConversion instanceof AffiliateConversion) {
                    if ($existingConversion->affiliate_attribution_id !== null
                        && ! $this->isAlignedInheritedLineage($existingConversion, $sourceBusinessKey)) {
                        $replayRejected = true;

                        return null;
                    }
                    $storedAttribution = $existingConversion->affiliate_attribution_id !== null
                        ? AffiliateAttribution::query()->where('affiliate_id', $existingConversion->affiliate_id)->whereKey($existingConversion->affiliate_attribution_id)->first()
                        : null;

                    if ($storedAttribution instanceof AffiliateAttribution) {
                        $this->sourceReceipts->freezeAttributed(
                            type: $type,
                            businessKey: $businessKey,
                            sourceTransitionId: $sourceTransitionId,
                            attributionId: (string) $storedAttribution->getKey(),
                            provenance: ShareSourceAttributionReceipt::PROVENANCE_SYSTEM,
                            definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                            occurredAt: $occurredAt,
                        );
                    } else {
                        $this->sourceReceipts->freezeUnattributed(
                            type: $type,
                            businessKey: $businessKey,
                            sourceTransitionId: $sourceTransitionId,
                            provenance: ShareSourceAttributionReceipt::PROVENANCE_SYSTEM,
                            definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                            occurredAt: $occurredAt,
                        );
                    }

                    if ($this->isInvalidConversion($existingConversion)) {
                        return null;
                    }

                    return $this->mapOutcome($existingConversion);
                }

                if (! $sourceAttribution instanceof AffiliateAttribution) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_REGISTRATION,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                $attribution = $sourceAttribution;

                $affiliate = $this->affiliateForAttribution($attribution);

                if ($affiliate instanceof Affiliate && $this->isProvenSelfCredit($affiliate, $attribution, $actor)) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_REGISTRATION,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                $frozen = $this->sourceReceipts->freezeAttributed(
                    type: $type,
                    businessKey: $businessKey,
                    sourceTransitionId: $sourceTransitionId,
                    attributionId: (string) $attribution->getKey(),
                    provenance: ShareSourceAttributionReceipt::PROVENANCE_REGISTRATION,
                    definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                    occurredAt: $occurredAt,
                );

                if (! $frozen->isAttributed() || $frozen->attributionId !== (string) $attribution->getKey()) {
                    if (! $frozen->isAttributed()) {
                        return null;
                    }

                    $childConversion = $this->alignedInheritedReplayConversion(
                        $businessKey,
                        $sourceBusinessKey,
                        (string) $frozen->attributionId,
                        (string) $attribution->getKey(),
                    );

                    if (! $childConversion instanceof AffiliateConversion) {
                        $replayRejected = true;

                        return null;
                    }

                    return $this->isInvalidConversion($childConversion) ? null : $this->mapOutcome($childConversion);
                }

                $linkId = $this->nullableString($attribution->affiliate_link_id) ?? '';
                $sharerUserId = $this->nullableString($attribution->sharer_user_id);
                $link = $linkId !== '' ? AffiliateLink::query()->find($linkId) : null;
                $subjectData = $this->resolveOutcomeSubjectData($subject, $attribution, $link);

                $result = $this->recordAffiliateOutcome->postInherited(
                    sourceBusinessKey: $sourceBusinessKey,
                    conversionType: $type->value,
                    businessKey: $businessKey,
                    payload: [
                        'subject_type' => $subjectData['subject_type'],
                        'subject_key' => $subjectData['subject_key'],
                        'subject_id' => $subjectData['subject_id'],
                        'subject_instance' => 'default',
                        'subject_title_snapshot' => Str::limit($subjectData['title_snapshot'], 200, ''),
                        'commission_currency' => (string) config('affiliates.currency.default', 'MYR'),
                        'status' => ApprovedConversion::class,
                        'channel' => $attribution->channel,
                        'origin' => $attribution->origin,
                        'affiliate_link_id' => $attribution->affiliate_link_id,
                        'sharer_user_id' => $sharerUserId ?: null,
                        'actor_user_id' => $actor?->actorId(),
                        'occurred_at' => $occurredAt,
                        'approved_at' => $occurredAt,
                        'dispatch_event' => false,
                        'metadata' => $metadata,
                    ],
                );

                if ($result->disposition === AffiliateOutcomeDisposition::NoAffiliate) {
                    return null;
                }

                if ($result->disposition === AffiliateOutcomeDisposition::Replayed) {
                    $stored = $result->conversion instanceof AffiliateConversionData
                        ? AffiliateConversion::query()->whereKey($result->conversion->id)->first()
                        : null;

                    if (! $stored instanceof AffiliateConversion || $this->isInvalidConversion($stored)) {
                        return null;
                    }

                    return $this->mapOutcome($stored);
                }

                if ($result->disposition === AffiliateOutcomeDisposition::Rejected) {
                    return null;
                }

                $conversion = $result->conversion instanceof AffiliateConversionData
                    ? AffiliateConversion::query()->whereKey($result->conversion->id)->firstOrFail()
                    : AffiliateConversion::query()->where('idempotency_key', hash('sha256', $businessKey))->firstOrFail();

                $this->freezeEffectReceipt($businessKey, $conversion, $linkId);

                return $this->mapOutcome($conversion);
            });
            // Concurrent same-key inserts deadlock on gap locks under
            // InnoDB; the retry replays the committed winner decision.
        }, 3);

        if (! $replayRejected) {
            $this->dispatchReferralQualification($type, $businessKey);
            $this->dispatchActivityRewardIfUnattributed($type, $sourceTransitionId, $businessKey);
        }

        return $outcome;
    }

    /**
     * Record an outcome inheriting the frozen paid-checkout intent decision,
     * never the current browser cookie or a late token. Used for
     * order-driven registrations created after payment confirmation: the
     * persisted attribution id was captured once on the authoritative
     * server-created checkout session before the external payment handoff.
     *
     * Unknown persisted refs fail closed to explicitly unattributed, and
     * source-linked policy (proven self-credit) plus real fraud/accounting
     * stay enforced at freeze time. Capture-time eligibility (link enabled,
     * TTL) is not rechecked: accrued provenance survives later link
     * disablement, like registration inheritance.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function recordCheckoutInheritedOutcome(
        ShareOutcomeType $type,
        string $businessKey,
        ?string $persistedAttributionId,
        ?ShareSubject $subject = null,
        ?AccountActor $actor = null,
        array $metadata = [],
        ?CarbonInterface $occurredAt = null,
    ): ?ShareTrackingOutcomeData {
        $parsed = ShareOutcomeBusinessKey::parse($businessKey, $type);
        $businessKey = $parsed['namespace'].':'.$parsed['outcome_type'].':'.$parsed['source_transition_id'];
        $sourceTransitionId = $parsed['source_transition_id'];
        $occurredAt ??= now();

        $persistedAttributionId = is_string($persistedAttributionId) ? trim($persistedAttributionId) : '';

        $receipt = ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->first();

        if ($receipt instanceof ShareSourceAttributionReceipt) {
            return $this->mapReceiptReplay($receipt, $businessKey);
        }

        return DB::transaction(function () use ($persistedAttributionId, $type, $businessKey, $sourceTransitionId, $subject, $metadata, $actor, $occurredAt): ?ShareTrackingOutcomeData {
            $attribution = Str::isUuid($persistedAttributionId)
                ? OwnerContext::withOwner(null, fn (): ?AffiliateAttribution => app(ReadAttributions::class)->lockPersistedLanding($persistedAttributionId, [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]))
                : null;

            if ($attribution instanceof AffiliateAttribution && ! ShareTrackingProfile::isMarked($this->affiliateForAttribution($attribution))) {
                $attribution = null;
            }

            $owner = $attribution instanceof AffiliateAttribution
                ? $this->ownerForAffiliateAttribution($attribution)
                : null;

            return OwnerContext::withOwner($owner, function () use ($attribution, $type, $businessKey, $sourceTransitionId, $subject, $metadata, $actor, $occurredAt): ?ShareTrackingOutcomeData {
                $existingReceipt = ShareSourceAttributionReceipt::query()->where('business_key', $businessKey)->lockForUpdate()->first();

                if ($existingReceipt instanceof ShareSourceAttributionReceipt) {
                    return $this->mapReceiptReplay($existingReceipt, $businessKey);
                }

                $existingConversion = AffiliateConversion::query()
                    ->where('idempotency_key', hash('sha256', $businessKey))
                    ->lockForUpdate()
                    ->first();

                if ($existingConversion instanceof AffiliateConversion) {
                    $storedAttribution = $existingConversion->affiliate_attribution_id !== null
                        ? AffiliateAttribution::query()->where('affiliate_id', $existingConversion->affiliate_id)->whereKey($existingConversion->affiliate_attribution_id)->first()
                        : null;

                    if ($storedAttribution instanceof AffiliateAttribution) {
                        $this->sourceReceipts->freezeAttributed(
                            type: $type,
                            businessKey: $businessKey,
                            sourceTransitionId: $sourceTransitionId,
                            attributionId: (string) $storedAttribution->getKey(),
                            provenance: ShareSourceAttributionReceipt::PROVENANCE_SYSTEM,
                            definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                            occurredAt: $occurredAt,
                        );
                    } else {
                        $this->sourceReceipts->freezeUnattributed(
                            type: $type,
                            businessKey: $businessKey,
                            sourceTransitionId: $sourceTransitionId,
                            provenance: ShareSourceAttributionReceipt::PROVENANCE_SYSTEM,
                            definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                            occurredAt: $occurredAt,
                        );
                    }

                    if ($this->isInvalidConversion($existingConversion)) {
                        return null;
                    }

                    return $this->mapOutcome($existingConversion);
                }

                if (! $attribution instanceof AffiliateAttribution) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_CHECKOUT,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                $affiliate = $this->affiliateForAttribution($attribution);

                if ($affiliate instanceof Affiliate && $this->isProvenSelfCredit($affiliate, $attribution, $actor)) {
                    $this->sourceReceipts->freezeUnattributed(
                        type: $type,
                        businessKey: $businessKey,
                        sourceTransitionId: $sourceTransitionId,
                        provenance: ShareSourceAttributionReceipt::PROVENANCE_CHECKOUT,
                        definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                        occurredAt: $occurredAt,
                    );

                    return null;
                }

                $frozen = $this->sourceReceipts->freezeAttributed(
                    type: $type,
                    businessKey: $businessKey,
                    sourceTransitionId: $sourceTransitionId,
                    attributionId: (string) $attribution->getKey(),
                    provenance: ShareSourceAttributionReceipt::PROVENANCE_CHECKOUT,
                    definitionVersion: ShareTrackingMeasurement::definitionVersion(),
                    occurredAt: $occurredAt,
                );

                if (! $frozen->isAttributed() || $frozen->attributionId !== (string) $attribution->getKey()) {
                    return $this->mapReceiptReplayAttribution($frozen->attributionId, $businessKey);
                }

                $linkId = $this->nullableString($attribution->affiliate_link_id) ?? '';
                $sharerUserId = $this->nullableString($attribution->sharer_user_id);
                $link = $linkId !== '' ? AffiliateLink::query()->find($linkId) : null;
                $subjectData = $this->resolveOutcomeSubjectData($subject, $attribution, $link);

                $result = $this->recordAffiliateOutcome->post(
                    attributionId: (string) $attribution->getKey(),
                    conversionType: $type->value,
                    businessKey: $businessKey,
                    payload: [
                        'subject_type' => $subjectData['subject_type'],
                        'subject_key' => $subjectData['subject_key'],
                        'subject_id' => $subjectData['subject_id'],
                        'subject_instance' => 'default',
                        'subject_title_snapshot' => Str::limit($subjectData['title_snapshot'], 200, ''),
                        'commission_currency' => (string) config('affiliates.currency.default', 'MYR'),
                        'status' => ApprovedConversion::class,
                        'channel' => $attribution->channel,
                        'origin' => $attribution->origin,
                        'affiliate_link_id' => $attribution->affiliate_link_id,
                        'sharer_user_id' => $sharerUserId ?: null,
                        'actor_user_id' => $actor?->actorId(),
                        'occurred_at' => $occurredAt,
                        'approved_at' => $occurredAt,
                        'dispatch_event' => false,
                        'metadata' => $metadata,
                    ],
                );

                if ($result->disposition === AffiliateOutcomeDisposition::NoAffiliate) {
                    return null;
                }

                if ($result->disposition === AffiliateOutcomeDisposition::Replayed) {
                    $stored = $result->conversion instanceof AffiliateConversionData
                        ? AffiliateConversion::query()->whereKey($result->conversion->id)->first()
                        : null;

                    if (! $stored instanceof AffiliateConversion || $this->isInvalidConversion($stored)) {
                        return null;
                    }

                    return $this->mapOutcome($stored);
                }

                if ($result->disposition === AffiliateOutcomeDisposition::Rejected) {
                    return null;
                }

                $conversion = $result->conversion instanceof AffiliateConversionData
                    ? AffiliateConversion::query()->whereKey($result->conversion->id)->firstOrFail()
                    : AffiliateConversion::query()->where('idempotency_key', hash('sha256', $businessKey))->firstOrFail();

                $this->freezeEffectReceipt($businessKey, $conversion, $linkId);

                return $this->mapOutcome($conversion);
            });
            // Concurrent same-key inserts deadlock on gap locks under
            // InnoDB; the retry replays the committed winner decision.
        }, 3);
    }

    public function createOrReuseLink(AccountActor $user, string $url, ?string $fallbackTitle = null, ?string $origin = null): ShareTrackingLinkData
    {
        $user = $this->resolveActorUser($user);

        return OwnerContext::withOwner($user, fn (): ShareTrackingLinkData => $this->mapLink($this->createOrReuseAffiliateLink($user, $url, $fallbackTitle, $origin)));
    }

    public function deleteUserTracking(AccountActor $user): void
    {
        $user = $this->resolveActorUser($user);

        OwnerContext::withOwner($user, fn () => DB::transaction(function () use ($user): void {
            // Claimant-scoped revocation runs first and unconditionally:
            // claims detach and their source identities disarm even when
            // the member profile is already gone. Serialized on the user
            // row — the same first lock the claim action takes — so a
            // racing claim either commits before (and is revoked here) or
            // observes the deletion honestly.
            User::query()->whereKey($user->getKey())->lockForUpdate()->first();
            $this->revokeGuestClaimsForClaimant($user);
            $this->disarmClaimedGuestSources($user);

            $affiliate = $this->findAffiliateForUser($user);

            if (! $affiliate instanceof Affiliate) {
                return;
            }

            // Financial obligations are determined BEFORE any destructive
            // write. Monetary conversions (paid/reversed/payout-linked or
            // nonzero money/held counters, including signed reversal legs)
            // are never deleted by tracking cleanup, and the source facts
            // they reference stay as reward evidence.
            $affiliate = Affiliate::query()->forOwner($user, includeGlobal: false)->whereKey($affiliate->getKey())->lockForUpdate()->firstOrFail();
            if (! ShareTrackingProfile::isMarkedMemberForOwner($affiliate, $user->getMorphClass(), (string) $user->getKey())) {
                throw new LogicException('Share profile changed during account cleanup.');
            }

            $preservedConversionIds = $this->monetaryConversionIds($affiliate);
            $referencedLinkIds = $this->preservedConversionReferenceIds($affiliate, $preservedConversionIds, 'affiliate_link_id');
            $referencedAttributionIds = $this->preservedConversionReferenceIds($affiliate, $preservedConversionIds, 'affiliate_attribution_id');
            $hasFinancialRecords = $preservedConversionIds !== [] || $this->financialObligations->hasNonConversionFinancialRecords((string) $affiliate->getKey())
                || $this->customerAssignmentGuard->hasLiveAssignments((string) $affiliate->getKey(), spl_object_id($affiliate->getConnection()));

            $this->revokeActivityCredentials->handle($affiliate->lifecycleReference());

            // Non-monetary conversions only; preserved rows keep their ids,
            // values and payout links untouched.
            $this->removeNonfinancialConversions->handle($affiliate->lifecycleReference());

            if ($referencedAttributionIds !== []) {
                $referencedLinkIds = array_values(array_unique(array_merge(
                    $referencedLinkIds,
                    AffiliateAttribution::query()->where('affiliate_id', $affiliate->getKey())
                        ->whereIn('id', $referencedAttributionIds)->whereNotNull('affiliate_link_id')
                        ->pluck('affiliate_link_id')->map(static fn (mixed $id): string => (string) $id)->all(),
                    AffiliateTouchpoint::query()->where('affiliate_id', $affiliate->getKey())
                        ->whereIn('affiliate_attribution_id', $referencedAttributionIds)->whereNotNull('affiliate_link_id')
                        ->pluck('affiliate_link_id')->map(static fn (mixed $id): string => (string) $id)->all(),
                )));
            }

            $this->deleteAttributions->deleteUnreferencedForAffiliate(
                $affiliate->lifecycleReference(),
                $referencedAttributionIds,
                $referencedLinkIds,
            );

            if ($hasFinancialRecords) {
                $this->trackingLinks->deleteForAffiliate((string) $affiliate->getKey(), preservePublicLinks: true, retainedLinkIds: $referencedLinkIds);
                $this->disarmAffiliateTracking->handle($affiliate->lifecycleReference(), expireAttributions: true);

                return;
            }

            $this->affiliateRemoval->delete((string) $affiliate->getKey(), preservePublicLinks: true);
        }));
    }

    public function findAffiliateForUser(User $user): ?Affiliate
    {
        // Marker plus owner association. An unmarked commercial profile is
        // never adopted, and code/name/description prefixes are never read.
        $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);

        $affiliate = Affiliate::query()
            ->where($config->ownerTypeColumn, $user->getMorphClass())
            ->where($config->ownerIdColumn, $user->getKey())
            ->whereJsonContains('metadata', ShareTrackingProfile::memberMetadata())
            ->orderBy('id')
            ->first();

        return ShareTrackingProfile::isMarkedMemberForOwner($affiliate, $user->getMorphClass(), (string) $user->getKey())
            ? $affiliate
            : null;
    }

    /**
     * Canonical member affiliate for a guest-claim recipient.
     *
     * Always distinct from the guest source profile (owner-bound member
     * vs ownerless guest). Throws when the existing profile is suspended
     * or an identity conflict cannot resolve, so the claim fails honestly
     * instead of adopting a foreign profile.
     */
    public function ensureClaimRecipientAffiliate(User $claimant): Affiliate
    {
        return OwnerContext::withOwner($claimant, fn (): Affiliate => $this->ensureAffiliateForUser($claimant));
    }

    public function presentedClaimCapability(Request $request): ?string
    {
        $header = (string) config('share-tracking.claim_capability.header', 'X-Claim-Capability');
        $input = (string) config('share-tracking.claim_capability.input', 'guest_claim_capability');
        $cookie = (string) config('share-tracking.claim_cookie.name', 'i360_guest_claim');

        // Private transports only: dedicated header, encrypted cookie, or an
        // explicitly validated non-cacheable POST body field. GET query input
        // is never read, so secrets in shared URLs can never prove ownership.
        $candidates = [
            $request->headers->get($header),
            $request->cookies->get($cookie),
        ];

        if (! $request->isMethodCacheable() && $input !== '') {
            $candidates[] = $request->post($input) ?? $request->json($input);
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match(self::IDENTITY_SECRET_PATTERN, trim($candidate)) === 1) {
                return trim($candidate);
            }
        }

        return null;
    }

    /**
     * Whether the current browser can be offered an explicit guest claim.
     *
     * True only when the browser presents a usable claim capability for an
     * unclaimed guest profile. Read-only: prompting never writes, and the
     * claim itself still needs authenticated explicit consent.
     */
    public function claimPromptAvailable(User $user, Request $request): bool
    {
        return $this->claimPageState($user, $request)['state'] === 'available';
    }

    /**
     * Explicit claim surface state for an authenticated user and browser.
     *
     * Available only with a usable presented capability for an unclaimed
     * guest profile. Claimed-by-you replays the claimant's own success;
     * every other history (claimed by someone else, revoked, expired, or
     * never issued) renders the same generic unavailable state so the
     * browser learns nothing about which valid history another account
     * owns. Read-only: no state here writes anything.
     *
     * @return array{state: string}
     */
    public function claimPageState(User $user, Request $request): array
    {
        $presented = $this->presentedClaimCapability($request);

        if (! is_string($presented)) {
            return ['state' => 'unavailable'];
        }

        $capability = AffiliateOwnershipCapability::query()
            ->globalOnly()
            ->where('verifier_hash', hash('sha256', $presented))
            ->first();

        if (! $capability instanceof AffiliateOwnershipCapability) {
            return ['state' => 'unavailable'];
        }

        $claim = ShareProfileScope::guestClaims()
            ->where('affiliate_id', $capability->affiliate_id)
            ->first();

        if ($claim instanceof AffiliateClaim) {
            $mine = $claim->isActive()
                && hash_equals((string) $claim->capability_verifier_hash, $capability->verifier_hash)
                && $claim->claimant_type === $user->getMorphClass()
                && (string) $claim->claimant_id === (string) $user->getKey();

            return ['state' => $mine ? 'claimed_by_you' : 'unavailable'];
        }

        if (! $capability->isUsableAt(now())) {
            return ['state' => 'unavailable'];
        }

        $guestAffiliate = Affiliate::query()
            ->globalOnly()
            ->whereKey($capability->affiliate_id)
            ->first();

        if (! ShareTrackingProfile::isMarkedGuest($guestAffiliate)) {
            return ['state' => 'unavailable'];
        }

        return ['state' => 'available'];
    }

    /**
     * Canonical emitted share URL for a link: the app short URL over the
     * single links-managed tracked row. Falls back to a safe direct
     * attributed URL only when the managed row is missing, so generation
     * failure never produces a dead link.
     */
    public function shortUrlForLink(AffiliateLink $link): string
    {
        $tracked = $link->relationLoaded('trackedLink')
            ? $link->trackedLink
            : $link->trackedLink()->first();

        $slug = $tracked instanceof Link ? $tracked->getAttribute('slug') : null;
        if ($tracked instanceof Link && is_string($slug) && $slug !== '' && $tracked->slug_prefix === null) {
            return route('share.short', ['slug' => $slug]);
        }

        return $this->directAttributedUrlForLink($link);
    }

    /**
     * @return Builder<AffiliateConversion>
     */
    private function monetaryConversionsQuery(Affiliate $affiliate): Builder
    {
        // Conversion-level obligations: payout-linked rows, any nonzero
        // money/held counters (including signed reversal legs), and
        // paid/reversed settlement statuses. A zero accounting projection
        // never makes settled money history disposable.
        return AffiliateConversion::query()
            ->where('affiliate_id', $affiliate->id)
            ->where(function ($query): void {
                $query->whereNotNull('affiliate_payout_id')
                    ->orWhereNotNull('paid_at')
                    ->orWhere('commission_minor', '!=', 0)
                    ->orWhere('held_minor', '!=', 0)
                    ->orWhere('value_minor', '!=', 0)
                    ->orWhere('subtotal_minor', '!=', 0)
                    ->orWhereIn('status', ShareTrackingFinance::settledStatusValues());
            });
    }

    /**
     * @return list<string>
     */
    private function monetaryConversionIds(Affiliate $affiliate): array
    {
        return array_values($this->monetaryConversionsQuery($affiliate)
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }

    /**
     * @param  list<string>  $conversionIds
     * @return list<string>
     */
    private function preservedConversionReferenceIds(Affiliate $affiliate, array $conversionIds, string $column): array
    {
        if ($conversionIds === []) {
            return [];
        }

        return array_values(AffiliateConversion::query()
            ->where('affiliate_id', $affiliate->id)
            ->whereIn('id', $conversionIds)
            ->whereNotNull($column)
            ->pluck($column)
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->all());
    }

    private function revokeGuestClaimsForClaimant(User $user): void
    {
        // Claim rows are preserved as permanent revoked ownership records:
        // deleted claim history can never be stolen or reassigned, and a
        // later restore reactivates nothing.
        ShareProfileScope::guestClaims()
            ->where('claimant_type', $user->getMorphClass())
            ->where('claimant_id', (string) $user->getKey())
            ->where('status', 'active')
            ->get()
            ->each(function (AffiliateClaim $claim): void {
                OwnerContext::withOwner(null, fn () => app(RevokeAffiliateClaim::class)->handle($claim));
            });
    }

    private function disarmClaimedGuestSources(User $user): void
    {
        // The proven claimant is gone: claimed guest sources keep every
        // accrued provenance and settlement row, but no new credit can
        // accrue on them. Residual historical credentials are revoked
        // (normally already sealed at claim time) and live share links are
        // disabled, so published short URLs open the clean public
        // destination with credit cleared. Nothing is deleted, no award or
        // notification is replayed, and no secret is restored.
        $guestIds = ShareProfileScope::guestClaims()
            ->where('claimant_type', $user->getMorphClass())
            ->where('claimant_id', (string) $user->getKey())
            ->pluck('affiliate_id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->unique()
            ->values()
            ->all();

        if ($guestIds === []) {
            return;
        }

        OwnerContext::withOwner(null, function () use ($guestIds): void {
            sort($guestIds);

            foreach ($guestIds as $guestId) {
                $reference = new AffiliateLifecycleReference($guestId, null, null);
                $this->revokeActivityCredentials->handle($reference);
                $this->disarmAffiliateTracking->handle($reference, expireAttributions: false);
            }
        });
    }

    private function createOrReuseAffiliateLink(User $user, string $url, ?string $fallbackTitle = null, ?string $origin = null): AffiliateLink
    {
        return $this->createOrReuseAffiliateLinkForAffiliate(
            $this->ensureAffiliateForUser($user),
            $url,
            $fallbackTitle,
            $origin,
        );
    }

    private function createOrReuseAffiliateLinkForAffiliate(Affiliate $affiliate, string $url, ?string $fallbackTitle = null, ?string $origin = null, ?string $guestCredential = null): AffiliateLink
    {
        if (! ShareTrackingProfile::isEligibleForNewCredit($affiliate)) {
            throw new InvalidArgumentException('This share profile is not eligible to create new tracked links.');
        }

        $target = $this->shareTrackingUrlService->classifyShareTarget($url, $fallbackTitle);
        $resolvedOrigin = $this->resolveShareOrigin($origin);

        // One canonical share-link creation per affiliate: the lookup and
        // the creation run inside one transaction serialized on the
        // persisted affiliate row, so two overlapping requests for the same
        // affiliate/destination/origin converge on one AffiliateLink and one
        // managed short URL instead of minting duplicates. The retry loop
        // wraps whole transactions (never retries inside one): a unique
        // token collision aborts its PostgreSQL transaction, and the next
        // attempt re-locks, re-reads, and mints a fresh token. No global
        // uniqueness rule is imposed on legitimate commercial campaigns.
        // A sealed guest identity is never retried here: the caller issues
        // a truthful fresh identity instead.
        $attempts = 0;

        do {
            $attempts++;

            try {
                return DB::transaction(fn (): AffiliateLink => $this->createOrReuseAffiliateLinkInTransaction(
                    $affiliate,
                    $target,
                    $resolvedOrigin,
                    $guestCredential,
                ));
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception) || $attempts >= 3) {
                    throw $exception;
                }
            }
        } while (true);
    }

    /**
     * @param  array{subject_type: string, subject_id: string|null, subject_key: string, destination_url: string, canonical_url: string, title_snapshot: string, metadata: array<string, mixed>}  $target
     */
    private function createOrReuseAffiliateLinkInTransaction(Affiliate $affiliate, array $target, string $resolvedOrigin, ?string $guestCredential = null): AffiliateLink
    {
        // Serialize per-affiliate creation on the persisted profile row and
        // re-read eligibility under that lock: a revocation racing an
        // issuance can never mint one extra link.
        $lockedAffiliate = Affiliate::query()->whereKey($affiliate->getKey())->lockForUpdate()->first();

        if (! $lockedAffiliate instanceof Affiliate || ! ShareTrackingProfile::isEligibleForNewCredit($lockedAffiliate)) {
            throw new InvalidArgumentException('This share profile is not eligible to create new tracked links.');
        }

        if (is_string($guestCredential)) {
            $this->revalidateGuestCredentialSeal($lockedAffiliate, $guestCredential);
        }

        // tracking_url is links-managed (vendor short URL); reuse matches on
        // the persisted destination page URL instead.
        $link = AffiliateLink::query()
            ->where('affiliate_id', $lockedAffiliate->getKey())
            ->where('destination_url', $target['destination_url'])
            ->where('origin', $resolvedOrigin)
            ->lockForUpdate()
            ->first();

        if ($link instanceof AffiliateLink) {
            // A disabled link is never reactivated and its obsolete token is
            // never replaced. The operator decision stands; sharing this
            // destination fails closed with an honest error.
            if (! $link->isEnabled()) {
                throw new InvalidArgumentException('This share link has been disabled. Ask an administrator to review it before sharing again.');
            }

            // The public share token is server-issued at creation through
            // the sanctioned package seam. A row without one predates issued
            // tokens; it is never silently healed or emitted.
            if (! is_string($link->custom_slug) || $link->custom_slug === '') {
                throw new InvalidArgumentException('This share link predates issued share tokens and cannot be shared. Ask an administrator to review it before sharing again.');
            }

            return $this->updateTrackingLink->refreshIdentitySubject(
                (string) $lockedAffiliate->getKey(),
                (string) $link->getKey(),
                new TrackingLinkSubjectData(
                    destinationUrl: $target['destination_url'],
                    origin: $resolvedOrigin,
                    type: $target['subject_type'],
                    key: $target['subject_key'],
                    id: $target['subject_id'],
                    instance: 'default',
                    title: $target['title_snapshot'],
                    metadata: $target['metadata'],
                ),
            );
        }

        // tracking_url stays links-managed (prohibited input); the opaque
        // public share token travels as custom_slug through the sanctioned
        // atomic package seam, so the link and its managed short URL are
        // created in one transaction with no post-create update window.
        return $this->createTrackingLink->handle(
            affiliateId: (string) $lockedAffiliate->getKey(),
            destinationUrl: (string) $target['destination_url'],
            attributes: [
                'subject_type' => $target['subject_type'],
                'subject_key' => $target['subject_key'],
                'subject_id' => $target['subject_id'] ?? null,
                'subject_instance' => 'default',
                'origin' => $resolvedOrigin,
                'subject_title_snapshot' => Str::limit($target['title_snapshot'], 200, ''),
                'subject_metadata' => $target['metadata'],
                'deactivated_at' => null,
                'custom_slug' => $this->generateShareToken(),
            ],
        );
    }

    private function ensureAffiliateForUser(User $user): Affiliate
    {
        $profile = $this->memberAffiliateProfiles->ensureForUser(
            (string) $user->getKey(),
            (string) $user->name,
            $user->email,
        );

        if (! $profile->eligible) {
            throw new ShareProfileNotEligibleException('This share profile is not eligible to create new tracked links.');
        }

        $affiliate = Affiliate::query()->whereKey($profile->affiliateId)->first();

        if (! $affiliate instanceof Affiliate) {
            throw new InvalidArgumentException('This share profile is not eligible to create new tracked links.');
        }

        return $affiliate;
    }

    /**
     * @return array{AffiliateLink, string|null, string|null} The link, a newly
     *                                                        issued guest credential, and a newly issued claim capability, when
     *                                                        this request minted a fresh guest identity.
     */
    private function createOrReuseGuestAffiliateLink(Request $request, string $url, ?string $fallbackTitle = null, ?string $origin = null): array
    {
        [$affiliate, $issuedCredential, $issuedClaimCapability] = $this->ensureAffiliateForGuest($request);

        if (is_string($issuedCredential)) {
            // Freshly minted identity: create under it directly.
            return [
                $this->createOrReuseAffiliateLinkForAffiliate(
                    $affiliate,
                    $url,
                    $fallbackTitle,
                    $origin,
                ),
                $issuedCredential,
                $issuedClaimCapability,
            ];
        }

        // Reused identity: the credential read above predates the creation
        // locks, so a claim may seal it while this request waits. The seal
        // is revalidated under the creation locks; a sealed identity
        // receives a truthful fresh anonymous identity (with its own new
        // credential and capability transport) instead of authoring a
        // post-seal link into the already owned history.
        $presentedCredential = $this->presentedGuestCredential($request);

        try {
            return [
                $this->createOrReuseAffiliateLinkForAffiliate(
                    $affiliate,
                    $url,
                    $fallbackTitle,
                    $origin,
                    $presentedCredential,
                ),
                null,
                null,
            ];
        } catch (SealedGuestIdentityException) {
            [$freshAffiliate, $freshCredential, $freshCapability] = $this->issueGuestAffiliate();

            return [
                $this->createOrReuseAffiliateLinkForAffiliate(
                    $freshAffiliate,
                    $url,
                    $fallbackTitle,
                    $origin,
                ),
                $freshCredential,
                $freshCapability,
            ];
        }
    }

    /**
     * Revalidate the guest write authorization under the creation locks.
     *
     * The caller already holds the affiliate row lock. The credential row
     * is locked next — the same affiliate-then-credential acquisition
     * order the claim action uses when it seals history — and the claim
     * seal is rechecked, so a creator that read a live credential just
     * before a claim cannot add a link to the owned history after the
     * claim commits.
     *
     * @throws SealedGuestIdentityException
     */
    private function revalidateGuestCredentialSeal(Affiliate $lockedAffiliate, string $guestCredential): void
    {
        $record = AffiliateCredential::query()
            ->where('verifier_hash', hash('sha256', $guestCredential))
            ->lockForUpdate()
            ->first();

        $sealed = ! $record instanceof AffiliateCredential
            || $record->status !== 'active'
            || $record->revoked_at !== null
            || $record->expires_at === null
            || ! $record->expires_at->isFuture()
            || (string) $record->affiliate_id !== (string) $lockedAffiliate->getKey();

        if ($sealed) {
            throw new SealedGuestIdentityException('The presented guest identity was sealed by a claim.');
        }

        try {
            app(RevalidateIdentitySeal::class)->handle($lockedAffiliate, $record);
        } catch (PackageSealedIdentityException $exception) {
            throw new SealedGuestIdentityException($exception->getMessage(), $exception->getCode(), $exception);
        }
    }

    /**
     * @return array{Affiliate, string|null, string|null}
     */
    private function ensureAffiliateForGuest(Request $request): array
    {
        $presentedCredential = $this->presentedGuestCredential($request);

        if (is_string($presentedCredential)) {
            $affiliate = $this->findGuestAffiliateForCredential($presentedCredential);

            if ($affiliate instanceof Affiliate) {
                if (! ShareTrackingProfile::isEligibleForNewCredit($affiliate)) {
                    throw new InvalidArgumentException('This share profile is not eligible to create new tracked links.');
                }

                // Reuse never re-issues the claim capability: a lost
                // capability is permanently unverifiable, and the reusable
                // share credential must never mint fresh ownership proof.
                return [$affiliate, null, null];
            }
        }

        return $this->issueGuestAffiliate();
    }

    /**
     * @return array{Affiliate, string, string}
     */
    private function issueGuestAffiliate(): array
    {
        $attempts = 0;

        do {
            $attempts++;

            try {
                $identity = OwnerContext::withOwner(null, fn (): IssuedGlobalAffiliateIdentity => $this->createGlobalAffiliateIdentity->handle(
                    new GlobalAffiliateIdentityData(
                        code: 'MG'.Str::upper(Str::random(12)),
                        name: 'Anonymous Share Profile',
                        purpose: ShareTrackingProfile::PURPOSE_SHARE_GUEST,
                        identityMarker: ShareTrackingProfile::guestMetadata(),
                        activityCredentialTtlDays: (int) config('share-tracking.guest_credential.ttl_days', 30),
                        ownershipCapabilityTtlDays: (int) config('share-tracking.claim_capability.ttl_days', 30),
                        description: 'ilmu360 anonymous share-tracking profile',
                    ),
                ));
                $affiliate = Affiliate::query()->globalOnly()->whereKey($identity->affiliateId)->firstOrFail();
                $credential = $identity->activityCredential->plaintextSecret;
                $capability = $identity->ownershipCapability->plaintextSecret;

                $this->queueGuestCredentialCookie($credential);
                $this->queueClaimCapabilityCookie($capability);

                return [$affiliate, $credential, $capability];
            } catch (QueryException $exception) {
                if (! $this->isUniqueViolation($exception) || $attempts >= 3) {
                    throw $exception;
                }
            }
        } while (true);
    }

    private function findGuestAffiliateForCredential(string $credential): ?Affiliate
    {
        $record = AffiliateCredential::query()
            ->globalOnly()
            ->where('verifier_hash', hash('sha256', $credential))
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();

        if (! $record instanceof AffiliateCredential) {
            return null;
        }

        $affiliate = Affiliate::query()->globalOnly()->whereKey($record->affiliate_id)->first();

        if (! $affiliate instanceof Affiliate || ! ShareTrackingProfile::isMarkedGuest($affiliate)) {
            return null;
        }

        return OwnerContext::withOwner(null, fn (): bool => $this->touchActivityCredential->handle(
            (string) $affiliate->getKey(),
            $credential,
        )) ? $affiliate : null;
    }

    private function presentedGuestCredential(Request $request): ?string
    {
        $header = (string) config('share-tracking.guest_credential.header', 'X-Guest-Credential');
        $input = (string) config('share-tracking.guest_credential.input', 'guest_credential');
        $cookie = (string) config('share-tracking.guest_cookie.name', 'i360_guest');

        // Private transports only: dedicated header, encrypted cookie, or an
        // explicitly validated non-cacheable POST body field. GET query input
        // is never read, so secrets in shared URLs can never prove ownership.
        $candidates = [
            $request->headers->get($header),
            $request->cookies->get($cookie),
        ];

        if (! $request->isMethodCacheable() && $input !== '') {
            $candidates[] = $request->post($input) ?? $request->json($input);
        }

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && preg_match(self::IDENTITY_SECRET_PATTERN, trim($candidate)) === 1) {
                return trim($candidate);
            }
        }

        return null;
    }

    private function queueGuestCredentialCookie(string $credential): void
    {
        Cookie::queue(Cookie::make(
            name: (string) config('share-tracking.guest_cookie.name', 'i360_guest'),
            value: $credential,
            minutes: (int) config('share-tracking.guest_cookie.minutes', 60 * 24 * 30),
            path: (string) config('share-tracking.guest_cookie.path', '/'),
            domain: config('share-tracking.guest_cookie.domain'),
            secure: (bool) (config('share-tracking.guest_cookie.secure') ?? config('session.secure_cookie', false)),
            httpOnly: (bool) config('share-tracking.guest_cookie.http_only', true),
            raw: false,
            sameSite: (string) config('share-tracking.guest_cookie.same_site', 'lax'),
        ));
    }

    private function queueClaimCapabilityCookie(string $capability): void
    {
        Cookie::queue(Cookie::make(
            name: (string) config('share-tracking.claim_cookie.name', 'i360_guest_claim'),
            value: $capability,
            minutes: (int) config('share-tracking.claim_cookie.minutes', 60 * 24 * 30),
            path: (string) config('share-tracking.claim_cookie.path', '/'),
            domain: config('share-tracking.claim_cookie.domain'),
            secure: (bool) (config('share-tracking.claim_cookie.secure') ?? config('session.secure_cookie', false)),
            httpOnly: (bool) config('share-tracking.claim_cookie.http_only', true),
            raw: false,
            sameSite: (string) config('share-tracking.claim_cookie.same_site', 'lax'),
        ));
    }

    private function isUniqueViolation(QueryException $exception): bool
    {
        return in_array((string) ($exception->errorInfo[0] ?? $exception->getCode()), ['23000', '23505'], true);
    }

    private function directAttributedUrlForLink(AffiliateLink $link): string
    {
        $queryParameters = [
            (string) config('share-tracking.query_parameter', 'share') => (string) $link->custom_slug,
        ];

        $origin = $this->shareOriginForLink($link);

        if ($origin !== 'web') {
            $queryParameters['origin'] = $origin;
        }

        return $this->appendQueryParameters($link->destination_url, $queryParameters);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTrackedSharePayload(AffiliateLink $link, string $shareText, ?string $fallbackTitle = null, ?string $issuedGuestCredential = null, ?string $issuedClaimCapability = null): array
    {
        $shareUrl = $this->shortUrlForLink($link);
        $channelUrls = $this->shareTrackingUrlService->channelUrls($shareUrl);

        $payload = [
            'url' => $shareUrl,
            'platform_links' => $this->shareTrackingUrlService->platformLinks($shareUrl, $shareText),
            'channel_urls' => $channelUrls,
            'copy_link' => [
                'url' => $channelUrls['copy_link'] ?? $shareUrl,
            ],
            'native_share' => $this->nativeSharePayload(
                $channelUrls['native_share'] ?? $shareUrl,
                $shareText,
                $fallbackTitle,
            ),
            'origin' => $this->shareOriginForLink($link),
            'supported_channels' => $this->supportedChannels(),
            'supported_origins' => $this->supportedOrigins(),
            'tracking_token' => $this->trackingTokenForLink($link),
        ];

        if (is_string($issuedGuestCredential) && $issuedGuestCredential !== '') {
            $payload['guest_credential'] = $issuedGuestCredential;
        }

        if (is_string($issuedClaimCapability) && $issuedClaimCapability !== '') {
            $payload['guest_claim_capability'] = $issuedClaimCapability;
        }

        return $payload;
    }

    private function trackingTokenForLink(AffiliateLink $link): string
    {
        return (string) $link->custom_slug;
    }

    private function resolveLinkFromShareToken(string $shareToken): ?AffiliateLink
    {
        $normalizedToken = $this->normalizeShareToken($shareToken);

        if (! is_string($normalizedToken)) {
            return null;
        }

        $link = $this->findMarkedShareLinkByToken($normalizedToken);

        return $this->isEligibleShareLink($link) ? $link : null;
    }

    private function findMarkedShareLinkByToken(string $token): ?AffiliateLink
    {
        $link = OwnerContext::withOwner(null, fn (): ?AffiliateLink => app(ReadTrackingLinks::class)->findByGlobalToken($token, [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]));

        if (! $link instanceof AffiliateLink) {
            return null;
        }

        $affiliate = OwnerContext::withOwner(null, fn (): ?Affiliate => app(ReadAffiliateIdentitiesByMetadata::class)->findGlobalMatching($link->affiliate_id, [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]));

        if (! ShareTrackingProfile::isEligibleForNewCredit($affiliate)) {
            return null;
        }

        $link->setRelation('affiliate', $affiliate);

        return $link;
    }

    private function resolveLinkFromTrackingToken(string $trackingToken, ?User $user = null, ?Request $request = null): ?AffiliateLink
    {
        $normalizedToken = $this->normalizeShareToken($trackingToken);

        if (! is_string($normalizedToken)) {
            return null;
        }

        $link = $this->findMarkedShareLinkByToken($normalizedToken);

        if (! $link instanceof AffiliateLink || ! $this->isEligibleShareLink($link)) {
            return null;
        }

        $affiliate = $this->affiliateForLink($link);

        if ($user instanceof User) {
            if ($affiliate instanceof Affiliate && ShareTrackingProfile::isMarkedMemberForOwner(
                $affiliate,
                $user->getMorphClass(),
                (string) $user->getKey(),
            )) {
                return $link;
            }

            // A proven claim extends the claimant's ownership to the guest
            // history they own: recording on a claimed token stays possible
            // after the historical share credential is sealed, while every
            // account without a claim on that history is still refused.
            if ($affiliate instanceof Affiliate
                && ShareTrackingProfile::isMarkedGuest($affiliate)
                && $this->hasActiveGuestClaim($affiliate, $user)) {
                return $link;
            }

            return null;
        }

        if (! $request instanceof Request) {
            return null;
        }

        $presentedCredential = $this->presentedGuestCredential($request);

        if (! is_string($presentedCredential)) {
            return null;
        }

        $guestAffiliate = $this->findGuestAffiliateForCredential($presentedCredential);

        return $guestAffiliate instanceof Affiliate && (string) $guestAffiliate->id === (string) $link->affiliate_id
            ? $link
            : null;
    }

    private function hasActiveGuestClaim(Affiliate $affiliate, User $user): bool
    {
        return ShareProfileScope::guestClaims()
            ->where('affiliate_id', $affiliate->getKey())
            ->where('claimant_type', $user->getMorphClass())
            ->where('claimant_id', (string) $user->getKey())
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->exists();
    }

    private function isEligibleShareLink(?AffiliateLink $link, ?Affiliate $affiliate = null): bool
    {
        if (! $link instanceof AffiliateLink || ! $link->isEnabled()) {
            return false;
        }

        $affiliate ??= $this->affiliateForLink($link);

        return ShareTrackingProfile::isEligibleForNewCredit($affiliate);
    }

    /**
     * Re-fetch the link and its profile under lock inside a write
     * transaction (fixed order: link, then affiliate). Every new credit
     * write uses this instead of trusting a prechecked stale object, so a
     * revocation racing resolution cannot earn one extra visit or outcome.
     */
    private function lockedEligibleShareLink(AffiliateLink|string|null $linkOrId): ?AffiliateLink
    {
        if ($linkOrId === null || $linkOrId === '') {
            return null;
        }

        $lockedLink = AffiliateLink::query()
            ->whereKey($linkOrId instanceof AffiliateLink ? $linkOrId->getKey() : $linkOrId)
            ->lockForUpdate()
            ->first();

        if (! $lockedLink instanceof AffiliateLink || ! $lockedLink->isEnabled()) {
            return null;
        }

        $lockedAffiliate = Affiliate::query()->whereKey($lockedLink->affiliate_id)->lockForUpdate()->first();

        if (! ShareTrackingProfile::isEligibleForNewCredit($lockedAffiliate)) {
            return null;
        }

        $lockedLink->setRelation('affiliate', $lockedAffiliate);

        return $lockedLink;
    }

    private function isProvenSelfCredit(Affiliate $affiliate, AffiliateAttribution $attribution, ?AccountActor $actor): bool
    {
        $actor = $actor instanceof AccountActor ? $this->resolveOptionalActorUser($actor) : null;

        if (! $actor instanceof User) {
            return false;
        }

        $actorId = (string) $actor->getAuthIdentifier();
        $owner = $affiliate->owner;

        if ($owner instanceof User && (string) $owner->getAuthIdentifier() === $actorId) {
            return true;
        }

        $sharerUserId = $this->nullableString($attribution->sharer_user_id);

        if ($sharerUserId !== null && $sharerUserId === $actorId) {
            return true;
        }

        // A proven guest claim re-evaluates historical self credit at
        // outcome time: the actor owns this guest history through an active
        // association. The frozen source attribution itself is never
        // rewritten, and pre-claim unattributed receipts stay frozen.
        if (! ShareTrackingProfile::isMarkedGuest($affiliate)) {
            return false;
        }

        return ShareProfileScope::guestClaims()
            ->where('affiliate_id', $affiliate->getKey())
            ->where('claimant_type', $actor->getMorphClass())
            ->where('claimant_id', $actorId)
            ->where('status', 'active')
            ->whereNull('revoked_at')
            ->exists();
    }

    private function generateShareToken(): string
    {
        do {
            $token = Str::lower(Str::random(self::SHARE_TOKEN_LENGTH));
        } while (OwnerContext::withOwner(null, fn (): bool => app(ReadTrackingLinks::class)->tokenExistsGlobally($token)));

        return $token;
    }

    private function normalizeShareToken(?string $token): ?string
    {
        if (! is_string($token)) {
            return null;
        }

        $normalizedToken = Str::lower(trim($token));

        if ($normalizedToken === '') {
            return null;
        }

        return preg_match('/^[a-z0-9]{'.self::SHARE_TOKEN_LENGTH.'}$/', $normalizedToken) === 1
            ? $normalizedToken
            : null;
    }

    /**
     * Locked browser winner: the persisted selection is attribution
     * authority, never the transported cookie value. Assumes the
     * selection row is already locked; locks attribution, then link,
     * then affiliate (fixed order: selection, attribution, link,
     * affiliate). Returns null for missing, mismatched, expired, or
     * ineligible winners; the caller clears the selection.
     */
    private function lockedBrowserWinner(string $selectionId, string $browserKey): ?AffiliateAttribution
    {
        $attributionId = $this->browserSelections->currentAttributionId($selectionId);

        if (! is_string($attributionId) || $attributionId === '') {
            return null;
        }

        $locked = OwnerContext::withOwner(null, fn (): ?AffiliateAttribution => app(ReadAttributions::class)->findBrowserLanding($attributionId, $browserKey, [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()], lock: true));

        if (! $locked instanceof AffiliateAttribution) {
            return null;
        }

        if ((string) $locked->visitor_key !== $browserKey) {
            return null;
        }

        if ((string) $locked->attribution_type !== 'landing') {
            return null;
        }

        try {
            $owner = OwnerTupleParser::fromRow($locked, OwnerTupleColumns::forModelClass(AffiliateAttribution::class))->toOwnerModelOrFail();
        } catch (InvalidArgumentException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return null;
        }

        $lockedLink = OwnerContext::withOwner($owner, fn (): ?AffiliateLink => $this->lockedEligibleShareLink($locked->affiliate_link_id));

        if (! $lockedLink instanceof AffiliateLink || ! $this->affiliateForAttribution($locked) instanceof Affiliate) {
            return null;
        }

        if ((string) $locked->affiliate_id !== (string) $lockedLink->affiliate_id) {
            return null;
        }

        if ($this->isAttributionExpired($locked)) {
            return null;
        }

        return $locked;
    }

    private function browserKeyFromRequest(?Request $request): ?string
    {
        if (! $request instanceof Request) {
            return null;
        }

        $cookieState = $this->readCookieState($request);
        $browserKey = $cookieState['visitor_key'] ?? null;

        if (! is_string($browserKey) || $browserKey === '' || mb_strlen($browserKey) > 160 || str_contains($browserKey, "\0")) {
            return null;
        }

        return $browserKey;
    }

    private function assertValidInheritancePairing(ShareOutcomeType $childType, string $sourceBusinessKey): void
    {
        $segments = explode(':', $sourceBusinessKey, 3);

        if (count($segments) !== 3) {
            throw new InvalidArgumentException('Source business key must be a canonical namespace:type:source identity.');
        }

        $sourceType = ShareOutcomeType::tryFrom($segments[1]);

        if (! $sourceType instanceof ShareOutcomeType) {
            throw new InvalidArgumentException('Source business key carries an unknown outcome type.');
        }

        ShareOutcomeBusinessKey::parse($sourceBusinessKey, $sourceType);

        if ($childType === ShareOutcomeType::EventCheckin && $sourceType !== ShareOutcomeType::EventRegistration) {
            throw new InvalidArgumentException('Event check-in inheritance requires an event registration source.');
        }
    }

    /**
     * Locked source validity for inheritance: receipt, conversion,
     * correction, and fraud evidence serialized with the child freeze.
     * Link deactivation and TTL never invalidate accrued provenance;
     * cancellation, rejection, correction, and confirmed fraud do.
     */
    private function lockedValidInheritanceSource(string $sourceBusinessKey): ?AffiliateAttribution
    {
        $sourceReceipt = ShareSourceAttributionReceipt::query()
            ->where('business_key', $sourceBusinessKey)
            ->lockForUpdate()
            ->first();

        if (! $sourceReceipt instanceof ShareSourceAttributionReceipt
            || ! $sourceReceipt->isAttributed()
            || $sourceReceipt->attribution_id === null) {
            return null;
        }

        $sourceConversion = AffiliateConversion::query()
            ->where('idempotency_key', hash('sha256', $sourceBusinessKey))
            ->lockForUpdate()
            ->first();

        if (! $sourceConversion instanceof AffiliateConversion || $this->isInvalidConversion($sourceConversion)) {
            return null;
        }

        if ((string) $sourceConversion->affiliate_attribution_id !== (string) $sourceReceipt->attribution_id) {
            return null;
        }

        try {
            $sourceOwner = OwnerContext::fromTypeAndId($sourceConversion->owner_type, $sourceConversion->owner_id);
            OwnerContext::withOwner($sourceOwner, function () use ($sourceConversion): void {
                app(ConversionBeneficiaryReader::class)->lock([(string) $sourceConversion->affiliate_id], spl_object_id($sourceConversion->getConnection()), includeGlobal: true);
            });
        } catch (InvalidArgumentException) {
            return null;
        }

        $attribution = AffiliateAttribution::query()
            ->where('affiliate_id', $sourceConversion->affiliate_id)
            ->whereKey($sourceReceipt->attribution_id)
            ->lockForUpdate()
            ->first();

        if (! $attribution instanceof AffiliateAttribution) {
            return null;
        }

        if ((string) $attribution->attribution_type !== 'landing') {
            return null;
        }

        if ((string) $sourceConversion->affiliate_id !== (string) $attribution->affiliate_id) {
            return null;
        }

        $correction = ShareOutcomeCorrection::query()
            ->where('business_key', $sourceBusinessKey)
            ->lockForUpdate()
            ->first();

        if ($correction instanceof ShareOutcomeCorrection) {
            return null;
        }

        $confirmedFraud = AffiliateFraudSignal::query()
            ->where('conversion_id', $sourceConversion->getKey())
            ->where('status', FraudSignalStatus::Confirmed->value)
            ->lockForUpdate()
            ->exists();

        if ($confirmedFraud) {
            return null;
        }

        return $attribution;
    }

    private function isAttributionExpired(AffiliateAttribution $attribution): bool
    {
        return $attribution->expires_at === null || $attribution->expires_at->lte(now());
    }

    private function dedupeVisitExists(string $browserKey, string $linkId, string $safeUrl): bool
    {
        return app(CommittedVisitLookup::class)->exists($browserKey, $linkId, $safeUrl);
    }

    private function isSameExplicitLanding(AffiliateAttribution $current, AffiliateLink $lockedLink, ?string $shareProvider): bool
    {
        if ((string) $current->affiliate_link_id !== (string) $lockedLink->getKey()) {
            return false;
        }

        if ((string) $current->affiliate_id !== (string) $lockedLink->affiliate_id) {
            return false;
        }

        $currentChannel = is_string($current->channel) ? $current->channel : null;

        if ($currentChannel !== $shareProvider) {
            return false;
        }

        return (string) $current->origin === $this->shareOriginForLink($lockedLink);
    }

    private function createLandingAttribution(AffiliateLink $link, Request $request, string $browserKey, ?string $shareProvider): LandingAttributionReceipt
    {
        $linkMetadata = $this->linkMetadata($link);
        $affiliate = $this->affiliateForLink($link);

        if (! $affiliate instanceof Affiliate) {
            throw new LogicException('A tracked share link must belong to an affiliate.');
        }

        $owner = OwnerTupleParser::fromRow($affiliate, OwnerTupleColumns::forModelClass(Affiliate::class));

        return $this->landingAttributions->createLandingAttribution(new CreateLandingAttributionData(
            affiliateId: (string) $link->affiliate_id,
            affiliateCode: (string) $affiliate->code,
            subjectType: $link->subject_type,
            subjectKey: (string) ($linkMetadata['subject_key'] ?? $link->subject_key ?? $link->id),
            subjectId: $link->subject_id,
            subjectTitleSnapshot: $link->subject_title_snapshot,
            cookieValue: (string) Str::ulid(),
            landingUrl: $this->minimalPersistedUrl($request->fullUrl()),
            ipAddressHash: IpHasher::hash($request->ip()),
            affiliateLinkId: (string) $link->id,
            visitorKey: $browserKey,
            channel: $shareProvider,
            origin: $this->shareOriginForLink($link),
            sharerUserId: $linkMetadata['sharer_user_id'] ?? null,
            campaignMetadata: $this->sanitizedCampaignMetadata($request),
            ownerType: $owner->owner_type,
            ownerId: $owner->owner_id === null ? null : (string) $owner->owner_id,
        ));
    }

    /**
     * @return array<string, string>|null
     */
    private function sanitizedCampaignMetadata(Request $request): ?array
    {
        $metadata = $this->shareTrackingUrlService->sanitizedCampaignParams($request);

        return $metadata === [] ? null : $metadata;
    }

    private function resolveActiveAffiliateAttribution(?Request $request = null): ?AffiliateAttribution
    {
        $request ??= request();

        // Browser authority: the persisted selection is the winner, never
        // the transported cookie value. A stale or reordered cookie can
        // never override the committed selection.
        $browserKey = $this->browserKeyFromRequest($request);

        if ($browserKey === null) {
            return null;
        }

        $selection = ShareBrowserSelection::query()->useWritePdo()->where('browser_key', $browserKey)->first();

        $attributionId = $selection instanceof ShareBrowserSelection ? $selection->current_attribution_id : null;

        if ($attributionId === null) {
            return null;
        }

        $attribution = OwnerContext::withOwner(null, fn (): ?AffiliateAttribution => app(ReadAttributions::class)->findBrowserLanding($attributionId, $browserKey, [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]));

        if (! $attribution instanceof AffiliateAttribution) {
            return null;
        }

        if ((string) $attribution->visitor_key !== $browserKey) {
            return null;
        }

        if ((string) $attribution->attribution_type !== 'landing') {
            return null;
        }

        try {
            $owner = OwnerTupleParser::fromRow($attribution, OwnerTupleColumns::forModelClass(AffiliateAttribution::class))->toOwnerModelOrFail();
        } catch (InvalidArgumentException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return null;
        }

        $link = $attribution->affiliate_link_id !== null
            ? AffiliateLink::query()->forAffiliateOwner($owner)->useWritePdo()->whereKey($attribution->affiliate_link_id)->where('affiliate_id', $attribution->affiliate_id)->first()
            : null;

        if (! $link instanceof AffiliateLink) {
            return null;
        }

        $affiliate = Affiliate::query()->forOwner($owner)->useWritePdo()->whereKey($link->affiliate_id)->first();

        if (! $affiliate instanceof Affiliate) {
            return null;
        }

        $attributionOwner = OwnerTupleParser::fromRow($attribution, OwnerTupleColumns::forModelClass(AffiliateAttribution::class), allowMalformed: true);
        $affiliateOwner = OwnerTupleParser::fromRow($affiliate, OwnerTupleColumns::forModelClass(Affiliate::class), allowMalformed: true);

        if ($attributionOwner->isUnresolved()
            || $affiliateOwner->isUnresolved()
            || $attributionOwner->owner_type !== $affiliateOwner->owner_type
            || (string) $attributionOwner->owner_id !== (string) $affiliateOwner->owner_id) {
            return null;
        }

        if (! ShareTrackingProfile::isEligibleForNewCredit($affiliate) || ! $link->isEnabled()) {
            return null;
        }

        if ((string) $attribution->affiliate_id !== (string) $link->affiliate_id) {
            return null;
        }

        if ($this->isAttributionExpired($attribution)) {
            return null;
        }

        return $attribution;
    }

    private function recordVisitTouchpoint(AffiliateAttribution|LandingAttributionReceipt $attribution, Request $request, string $kind, string $cleanUrl): void
    {
        if ($attribution instanceof AffiliateAttribution) {
            $attributionId = (string) $attribution->getKey();
            $affiliateId = (string) $attribution->affiliate_id;
            $affiliateCode = (string) $attribution->affiliate_code;
            $source = $attribution->source;
            $medium = $attribution->medium;
            $campaign = $attribution->campaign;
            $term = $attribution->term;
            $content = $attribution->content;
            $subjectTitleSnapshot = $attribution->subject_title_snapshot;
            $linkId = $attribution->affiliate_link_id;
            $visitorKey = $attribution->visitor_key;
            $channel = $attribution->channel;
            $origin = $attribution->origin;
        } else {
            $attributionId = $attribution->attributionId;
            $affiliateId = $attribution->affiliateId;
            $affiliateCode = $attribution->affiliateCode;
            $source = $attribution->source;
            $medium = $attribution->medium;
            $campaign = $attribution->campaign;
            $term = $attribution->term;
            $content = $attribution->content;
            $subjectTitleSnapshot = $attribution->subjectTitleSnapshot;
            $linkId = $attribution->affiliateLinkId;
            $visitorKey = $attribution->visitorKey;
            $channel = $attribution->channel;
            $origin = $attribution->origin;
        }

        $subject = $this->shareTrackingUrlService->classifyUrl($cleanUrl, (string) ($subjectTitleSnapshot ?: config('app.name')));

        $this->visitTouchpoints->recordVisit(new VisitTouchpointData(
            attributionId: $attributionId,
            affiliateId: $affiliateId,
            affiliateCode: $affiliateCode,
            source: $source,
            medium: $medium,
            campaign: $campaign,
            term: $term,
            content: $content,
            ipAddress: IpHasher::hash($request->ip()),
            visitKind: $kind,
            linkId: $linkId,
            visitorKey: $visitorKey,
            channel: $channel,
            origin: $origin,
            url: $cleanUrl,
            subjectType: $subject['subject_type'],
            subjectKey: $subject['subject_key'],
            subjectId: $subject['subject_id'],
            touchedAt: $attribution instanceof LandingAttributionReceipt ? $attribution->acceptedAt : now()->toImmutable(),
        ));
    }

    private function recordOutboundShare(AffiliateLink $link, ?User $user, string $provider, ?Request $request = null): void
    {
        $affiliate = $this->affiliateForLink($link);
        $attribution = $this->outboundShareAttributions->createOutboundShareAttribution(new CreateOutboundShareAttributionData(
            affiliateId: (string) $link->affiliate_id,
            affiliateCode: (string) $affiliate?->code,
            userId: $user instanceof User ? (string) $user->getKey() : null,
            affiliateLinkId: (string) $link->getKey(),
            subjectType: $link->subject_type,
            lookupSubjectKey: $link->subject_key ?? 'link:'.$link->getKey(),
            subjectKey: $link->subject_key,
            subjectId: $link->subject_id,
            subjectInstance: $link->subject_instance ?? 'default',
            origin: $link->origin,
            subjectTitleSnapshot: $link->subject_title_snapshot,
            channel: $provider,
        ));

        $this->outboundShareTouchpoints->recordOutboundShare(new OutboundShareTouchpointData(
            attributionId: $attribution->attributionId,
            affiliateId: (string) $link->affiliate_id,
            affiliateCode: (string) $affiliate?->code,
            ipAddressHash: IpHasher::hash($request?->ip()),
            linkId: (string) $link->id,
            subjectType: $link->subject_type,
            subjectKey: $link->subject_key,
            subjectId: $link->subject_id,
            subjectInstance: $link->subject_instance ?? 'default',
            subjectTitleSnapshot: $link->subject_title_snapshot,
            visitorKey: $attribution->visitorKey,
            channel: $provider,
            origin: $attribution->origin,
        ));
    }

    private function affiliateForLink(AffiliateLink $link): ?Affiliate
    {
        if ($link->relationLoaded('affiliate')) {
            $affiliate = $link->getRelation('affiliate');

            return $affiliate instanceof Affiliate ? $affiliate : null;
        }

        return Affiliate::query()->whereKey($link->affiliate_id)->first();
    }

    private function affiliateForAttribution(AffiliateAttribution $attribution): ?Affiliate
    {
        try {
            $owner = OwnerTupleParser::fromRow($attribution, OwnerTupleColumns::forModelClass(AffiliateAttribution::class))->toOwnerModelOrFail();
        } catch (InvalidArgumentException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return null;
        }

        return Affiliate::query()->forOwner($owner)->whereKey($attribution->affiliate_id)->first();
    }

    private function ownerForAffiliateLink(AffiliateLink $link): ?User
    {
        $affiliate = $this->affiliateForLink($link);

        return $this->ownerForAffiliate($affiliate);
    }

    private function ownerForAffiliateAttribution(AffiliateAttribution $attribution): ?User
    {
        $affiliate = $this->affiliateForAttribution($attribution);

        return $this->ownerForAffiliate($affiliate);
    }

    private function ownerForAffiliate(?Affiliate $affiliate): ?User
    {
        $owner = $affiliate?->owner;

        return $owner instanceof User ? $owner : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function linkMetadata(AffiliateLink $link): array
    {
        $affiliate = $this->affiliateForLink($link);
        $owner = $affiliate instanceof Affiliate ? $affiliate->owner : null;

        return array_filter([
            'share_token' => $link->custom_slug,
            'sharer_user_id' => $owner instanceof User ? $owner->getAuthIdentifier() : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function mapLink(AffiliateLink $link): ShareTrackingLinkData
    {
        return new ShareTrackingLinkData(
            id: (string) $link->id,
            backend: 'affiliates',
            subjectType: (string) ($link->subject_type ?: 'page'),
            subjectId: $this->nullableString($link->subject_id),
            subjectKey: (string) ($link->subject_key ?: 'page:unknown'),
            destinationUrl: (string) $link->destination_url,
            canonicalUrl: (string) $link->destination_url,
            titleSnapshot: (string) ($link->subject_title_snapshot ?: config('app.name')),
            lastSharedAt: $link->updated_at,
        );
    }

    private function mapAttribution(AffiliateAttribution $attribution): ShareTrackingAttributionData
    {
        return new ShareTrackingAttributionData(
            id: (string) $attribution->id,
            backend: 'affiliates',
            linkId: $this->nullableString($attribution->affiliate_link_id) ?? '',
            landingUrl: $attribution->landing_url,
            shareProvider: $attribution->channel,
            subjectType: $attribution->subject_type,
            subjectId: $this->nullableString($attribution->subject_id) ?? $this->nullableString($attribution->subject_key),
            subjectKey: $attribution->subject_key,
            titleSnapshot: $attribution->subject_title_snapshot,
            firstSeenAt: $attribution->first_seen_at,
            lastSeenAt: $attribution->last_seen_at,
            expiresAt: $attribution->expires_at,
        );
    }

    private function mapOutcome(AffiliateConversion $conversion): ShareTrackingOutcomeData
    {
        return new ShareTrackingOutcomeData(
            id: (string) $conversion->id,
            backend: 'affiliates',
            linkId: $this->nullableString($conversion->affiliate_link_id) ?? '',
            outcomeType: (string) ($conversion->conversion_type ?: 'unknown'),
            subjectType: $conversion->subject_type,
            subjectId: $this->nullableString($conversion->subject_id),
            subjectKey: $conversion->subject_key,
            linkTitleSnapshot: $this->nullableString($conversion->subject_title_snapshot),
            occurredAt: $conversion->occurred_at,
        );
    }

    /**
     * @return array{subject_type: string, subject_id: string|null, subject_key: string, title_snapshot: string}
     */
    private function resolveOutcomeSubjectData(?ShareSubject $subject, AffiliateAttribution $attribution, ?AffiliateLink $link): array
    {
        if ($subject instanceof ShareSubject) {
            return [
                'subject_type' => $subject->type,
                'subject_id' => $subject->id,
                'subject_key' => $subject->key,
                'title_snapshot' => $subject->title
                    ?? $this->nullableString($link?->subject_title_snapshot)
                    ?? $this->nullableString($attribution->subject_title_snapshot)
                    ?? (string) config('app.name'),
            ];
        }

        return [
            'subject_type' => $this->nullableString($attribution->subject_type) ?? 'page',
            'subject_id' => $this->nullableString($attribution->subject_id),
            'subject_key' => $this->nullableString($attribution->subject_key) ?? 'page:unknown',
            'title_snapshot' => $this->nullableString($attribution->subject_title_snapshot)
                ?? $this->nullableString($link?->subject_title_snapshot)
                ?? (string) config('app.name'),
        ];
    }

    private function resolveActorUser(AccountActor $actor): User
    {
        if ($actor instanceof User) {
            return $actor;
        }

        $user = User::query()->find($actor->actorId());

        if (! $user instanceof User) {
            throw new InvalidArgumentException('Share tracking requires a persisted account actor.');
        }

        return $user;
    }

    private function resolveOptionalActorUser(AccountActor $actor): ?User
    {
        return $actor instanceof User ? $actor : User::query()->find($actor->actorId());
    }

    private function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private function isBotRequest(Request $request): bool
    {
        return $this->shareTrackingUrlService->isBotRequest($request);
    }

    private function encodeCookieState(string $visitorKey, string $attributionCookie): string
    {
        return base64_encode(json_encode([
            'visitor_key' => $visitorKey,
            'attribution_cookie' => $attributionCookie,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{visitor_key?: string|null, attribution_cookie?: string|null, encoded?: string}
     */
    private function readCookieState(Request $request): array
    {
        $cookieName = (string) config('share-tracking.cookie.name', 'i360_share');
        $encoded = $request->cookie($cookieName);

        if (! is_string($encoded) || $encoded === '') {
            return [];
        }

        $payload = $this->decodeCookieStatePayload($encoded);

        if (is_array($payload) && ! $this->isDecodedCookieStatePayload($payload)) {
            $payload = null;
        }

        if (! is_array($payload)) {
            try {
                $decrypted = app('encrypter')->decrypt($encoded, false);
            } catch (Throwable) {
                $decrypted = null;
            }

            if (! is_string($decrypted) || $decrypted === '') {
                return [];
            }

            $decrypted = CookieValuePrefix::validate($cookieName, $decrypted, app('encrypter')->getAllKeys());

            if (! is_string($decrypted) || $decrypted === '') {
                return [];
            }

            $payload = $this->decodeCookieStatePayload($decrypted);

            if (! is_array($payload) || ! $this->isDecodedCookieStatePayload($payload)) {
                return [];
            }
        }

        return [
            'visitor_key' => is_string($payload['visitor_key'] ?? null) ? $payload['visitor_key'] : null,
            'attribution_cookie' => is_string($payload['attribution_cookie'] ?? null) ? $payload['attribution_cookie'] : null,
            'encoded' => $encoded,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeCookieStatePayload(string $encoded): ?array
    {
        $decoded = base64_decode($encoded, true);

        if (! is_string($decoded) || $decoded === '') {
            return null;
        }

        try {
            $payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isDecodedCookieStatePayload(array $payload): bool
    {
        return is_string($payload['visitor_key'] ?? null)
            && $payload['visitor_key'] !== ''
            && is_string($payload['attribution_cookie'] ?? null)
            && $payload['attribution_cookie'] !== '';
    }

    /**
     * @param  array<string, scalar|array<array-key, scalar|null>|null>  $parameters
     */
    private function appendQueryParameters(string $url, array $parameters): string
    {
        return $this->shareTrackingUrlService->appendQueryParameters($url, $parameters);
    }

    private function minimalPersistedUrl(string $url): string
    {
        return $this->shareTrackingUrlService->minimalPersistedUrl($url);
    }

    private function shareProviderFromRequest(Request $request): ?string
    {
        $provider = $request->query((string) config('share-tracking.provider_query_parameter', 'channel'));

        return is_string($provider) ? $this->shareTrackingUrlService->normalizeProvider($provider) : null;
    }

    /**
     * @return array{title: string, text: string, url: string, message: string}
     */
    private function nativeSharePayload(string $url, string $shareText, ?string $fallbackTitle = null): array
    {
        $resolvedTitle = filled($fallbackTitle) ? $fallbackTitle : $shareText;
        $resolvedMessage = trim($shareText."\n".$url);

        return [
            'title' => $resolvedTitle,
            'text' => $shareText,
            'url' => $url,
            'message' => $resolvedMessage,
        ];
    }

    private function resolveShareOrigin(?string $origin): string
    {
        return $this->shareTrackingUrlService->normalizeOrigin($origin) ?? 'web';
    }

    private function shareOriginForLink(AffiliateLink $link): string
    {
        return $this->resolveShareOrigin($link->origin);
    }
}
