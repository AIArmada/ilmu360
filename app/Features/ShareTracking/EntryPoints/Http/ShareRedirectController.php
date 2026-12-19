<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\EntryPoints\Http;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Affiliates\Features\Attribution\Queries\ReadTrackingLinks;
use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use AIArmada\CommerceSupport\Support\OwnerContext;
use AIArmada\Links\Actions\ResolveLink;
use AIArmada\Links\Models\Link;
use App\Features\ShareTracking\Policies\ShareDestinationPolicy;
use App\Features\ShareTracking\Services\ShareTrackingUrlService;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * App share short-link adapter.
 *
 * Resolves the single links-managed tracked row behind an emitted /k/
 * short URL and forwards to the revalidated public destination. This
 * adapter is a pure redirect: it records no landing, writes no click
 * row, sets no cookie, and distinguishes no user agent. The destination
 * page records exactly once through the standard capture path, which
 * already excludes preview bots and re-locks eligibility at write time.
 *
 * Only share-subject rows are served here. Commercial links keep their
 * generic /go/ behavior untouched; unknown slugs, branded rows, and
 * non-share subjects 404 honestly because no verified destination
 * exists for them under this entry.
 */
final class ShareRedirectController extends Controller
{
    public function __construct(
        private readonly ShareTrackingUrlService $shareTrackingUrlService,
        private readonly ShareDestinationPolicy $destinationPolicy,
    ) {}

    public function show(Request $request, string $slug): RedirectResponse
    {
        $slug = trim($slug);

        if ($slug === '' || mb_strlen($slug) > 100 || preg_match('/^[A-Za-z0-9_-]+$/', $slug) !== 1) {
            abort(404);
        }

        $tracked = OwnerContext::withOwner(null, static fn (): ?Link => app(ResolveLink::class)->findUnbrandedPublicSubject($slug, (new AffiliateLink)->getMorphClass()));

        // Inactive rows resolve too: disabled credit still opens the public
        // destination. Branded rows never resolve under the short entry.
        if (! $tracked instanceof Link || $tracked->slug_prefix !== null) {
            abort(404);
        }

        if ($tracked->subject_type !== (new AffiliateLink)->getMorphClass()) {
            abort(404);
        }

        if ($tracked->subject_id === null) {
            return $this->redirectToPublicDestination($tracked->destination_url, []);
        }

        $selections = [ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()];
        $shareLink = OwnerContext::withOwner(null, static fn (): ?AffiliateLink => app(ReadTrackingLinks::class)->findByGlobalId((string) $tracked->subject_id, $selections));

        abort_unless($shareLink instanceof AffiliateLink, 404);

        $affiliate = OwnerContext::withOwner(null, static fn (): ?Affiliate => app(ReadAffiliateIdentitiesByMetadata::class)->findGlobalMatching($shareLink->affiliate_id, $selections));

        abort_unless(ShareTrackingProfile::isMarked($affiliate), 404);

        if (! $shareLink->isEnabled() || ! ShareTrackingProfile::isEligibleForNewCredit($affiliate)) {
            // Disabled credit behaves like a plain URL: the public
            // destination opens with no share token, so a dead token can
            // never clear the visitor's unrelated valid selection.
            return $this->redirectToPublicDestination($shareLink->destination_url, []);
        }

        $token = is_string($shareLink->custom_slug) ? trim($shareLink->custom_slug) : '';

        if ($token === '') {
            return $this->redirectToPublicDestination($shareLink->destination_url, []);
        }

        $forwarded = [
            (string) config('share-tracking.query_parameter', 'share') => $token,
        ];

        $origin = $this->shareTrackingUrlService->normalizeOrigin($shareLink->origin) ?? 'web';

        if ($origin !== 'web') {
            $forwarded['origin'] = $origin;
        }

        $channel = $this->shareTrackingUrlService->normalizeProvider(
            is_string($request->query((string) config('share-tracking.provider_query_parameter', 'channel')))
                ? $request->query((string) config('share-tracking.provider_query_parameter', 'channel'))
                : null
        );

        if (is_string($channel)) {
            $forwarded[(string) config('share-tracking.provider_query_parameter', 'channel')] = $channel;
        }

        // Only the canonical validated channel and allowlisted campaign
        // slugs cross the hop. Arbitrary UTM spellings, ad click IDs, and
        // anything resembling a secret are dropped, never forwarded.
        foreach ($this->shareTrackingUrlService->sanitizedCampaignParams($request) as $key => $value) {
            $forwarded[$key] = $value;
        }

        return $this->redirectToPublicDestination($shareLink->destination_url, $forwarded);
    }

    /**
     * @param  array<string, string>  $forwarded
     */
    private function redirectToPublicDestination(string $destinationUrl, array $forwarded): RedirectResponse
    {
        if (! $this->destinationPolicy->isPubliclyReachable($destinationUrl)) {
            return redirect()->route('share.unavailable');
        }

        $target = $forwarded === []
            ? $destinationUrl
            : $this->shareTrackingUrlService->appendQueryParameters($destinationUrl, $forwarded);

        return redirect()->to($target, 302);
    }
}
