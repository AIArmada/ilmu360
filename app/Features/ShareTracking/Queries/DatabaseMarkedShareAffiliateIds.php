<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Queries;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use App\Features\ShareTracking\Api\MarkedShareAffiliateIds;
use App\Features\ShareTracking\Support\ShareTrackingProfile;

final readonly class DatabaseMarkedShareAffiliateIds implements MarkedShareAffiliateIds
{
    /** @return list<string> */
    public function allMarkedAffiliateIds(): array
    {
        return array_values(Affiliate::query()
            ->withoutOwnerScope()
            ->get()
            ->filter(static fn (Affiliate $affiliate): bool => ShareTrackingProfile::isMarked($affiliate))
            ->map(static fn (Affiliate $affiliate): string => (string) $affiliate->getKey())
            ->all());
    }
}
