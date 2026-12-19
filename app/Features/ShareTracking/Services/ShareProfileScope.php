<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Services;

use AIArmada\Affiliates\Features\Identity\Models\AffiliateClaim;
use AIArmada\Affiliates\Features\Identity\Queries\ReadAffiliateIdentitiesByMetadata;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Member share scope: primary profile plus actively claimed guest profiles.
 * Revoked claims are excluded, so detached history is never readable.
 *
 * Global readers resolve explicitly marked profiles through ShareTracking's
 * public identifier API. Both paths use the same marker and owner rules:
 * unmarked commercial profiles and code/name prefixes never establish
 * share ownership.
 */
final class ShareProfileScope
{
    /**
     * @return Builder<AffiliateClaim>
     */
    public static function guestClaims(): Builder
    {
        return AffiliateClaim::query()
            ->globalOnly()
            ->whereHas('affiliate', static function (Builder $query): void {
                $affiliateTable = $query->getModel()->getTable();

                $query->globalOnly()
                    ->whereJsonContains($affiliateTable.'.metadata->'.ShareTrackingProfile::MARKER_KEY, true)
                    ->where($affiliateTable.'.metadata->'.ShareTrackingProfile::KIND_KEY, ShareTrackingProfile::KIND_GUEST);
            });
    }

    /**
     * @return list<string>
     */
    public static function affiliateIdsForUser(User $user): array
    {
        if (! $user->exists) {
            return [];
        }

        $primary = self::primaryAffiliateId($user);
        $ids = $primary === null ? [] : [$primary];

        return array_values(array_unique([
            ...$ids,
            ...app(ReadAffiliateIdentitiesByMetadata::class)->activeGlobalIdsForClaimant($user, ShareTrackingProfile::guestMetadata()),
        ]));
    }

    public static function primaryAffiliateId(User $user): ?string
    {
        return $user->exists
            ? app(ReadAffiliateIdentitiesByMetadata::class)->firstOwnedId($user, ShareTrackingProfile::memberMetadata())
            : null;
    }
}
