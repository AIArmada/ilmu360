<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\GuestProfiles;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateLink;
use AIArmada\Links\Actions\DetachLinkSubject;
use AIArmada\Links\Models\Link;
use App\Features\ShareTracking\Api\TrackedShareLinkDetacher;
use Illuminate\Support\Str;

final readonly class DetachTrackedShareLinkAction implements TrackedShareLinkDetacher
{
    /**
     * Keep the public destination while removing private identity and stopping
     * the vendor delete cascade from removing this short redirect.
     */
    public function detachTrackedShareLink(string $affiliateLinkId): void
    {
        if (! Str::isUuid($affiliateLinkId)) {
            return;
        }

        $link = new AffiliateLink;
        $link->setAttribute($link->getKeyName(), $affiliateLinkId);

        $tracked = $link->trackedLink()->first();

        if (! $tracked instanceof Link) {
            return;
        }

        DetachLinkSubject::run($tracked, $link->getMorphClass(), $affiliateLinkId);
    }
}
