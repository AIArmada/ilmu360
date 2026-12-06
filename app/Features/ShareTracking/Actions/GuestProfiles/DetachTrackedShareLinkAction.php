<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\GuestProfiles;

use AIArmada\Affiliates\Features\Attribution\Actions\DetachAffiliateLinkTarget;
use App\Features\ShareTracking\Api\TrackedShareLinkDetacher;

final readonly class DetachTrackedShareLinkAction implements TrackedShareLinkDetacher
{
    public function __construct(private DetachAffiliateLinkTarget $detacher) {}

    public function detachTrackedShareLink(string $affiliateLinkId): void
    {
        $this->detacher->handle($affiliateLinkId);
    }
}
