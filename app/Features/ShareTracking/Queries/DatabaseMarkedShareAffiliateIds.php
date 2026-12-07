<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Queries;

use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\MarkedShareAffiliateIds;
use App\Features\ShareTracking\Support\ShareTrackingProfile;

final readonly class DatabaseMarkedShareAffiliateIds implements MarkedShareAffiliateIds
{
    /** @return list<string> */
    public function allMarkedAffiliateIds(): array
    {
        return OwnerContext::withOwner(null, static fn (): array => app(ReadAffiliateIdentitiesByMetadata::class)
            ->globalIdsMatchingMetadata([ShareTrackingProfile::memberMetadata(), ShareTrackingProfile::guestMetadata()]));
    }
}
