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
            ->whereJsonContains('metadata->'.ShareTrackingProfile::MARKER_KEY, true)
            ->whereIn('metadata->'.ShareTrackingProfile::KIND_KEY, [ShareTrackingProfile::KIND_MEMBER, ShareTrackingProfile::KIND_GUEST])
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn (mixed $id): string => (string) $id)
            ->all());
    }
}
