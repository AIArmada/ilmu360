<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Support;

use AIArmada\Affiliates\Features\Identity\Models\Affiliate;
use AIArmada\Affiliates\States\Active;
use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use App\Models\User;

final readonly class ShareTrackingProfile
{
    public const string MARKER_KEY = 'share_tracking_profile';

    public const string KIND_KEY = 'profile_kind';

    public const string KIND_MEMBER = 'member';

    public const string KIND_GUEST = 'guest';

    /**
     * Neutral package purpose values written by this host. The package only
     * tests null/'general' (commercial) versus anything else; these strings
     * are host vocabulary and must stay out of package code.
     */
    public const string PURPOSE_SHARE_MEMBER = 'share_member';

    public const string PURPOSE_SHARE_GUEST = 'share_guest';

    /**
     * @return array<string, mixed>
     */
    public static function memberMetadata(): array
    {
        return [
            self::MARKER_KEY => true,
            self::KIND_KEY => self::KIND_MEMBER,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function guestMetadata(): array
    {
        return [
            self::MARKER_KEY => true,
            self::KIND_KEY => self::KIND_GUEST,
        ];
    }

    public static function isMarked(?Affiliate $affiliate): bool
    {
        if (! $affiliate instanceof Affiliate) {
            return false;
        }

        $metadata = $affiliate->metadata;

        return is_array($metadata)
            && ($metadata[self::MARKER_KEY] ?? null) === true
            && in_array($metadata[self::KIND_KEY] ?? null, [self::KIND_MEMBER, self::KIND_GUEST], true);
    }

    public static function isMarkedMemberForOwner(?Affiliate $affiliate, string $ownerType, string $ownerId): bool
    {
        if (! $affiliate instanceof Affiliate || ! self::isMarked($affiliate)) {
            return false;
        }

        $metadata = $affiliate->metadata;
        $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);

        return is_array($metadata)
            && ($metadata[self::KIND_KEY] ?? null) === self::KIND_MEMBER
            && $affiliate->getAttribute($config->ownerTypeColumn) === $ownerType
            && (string) $affiliate->getAttribute($config->ownerIdColumn) === $ownerId;
    }

    public static function isMarkedGuest(?Affiliate $affiliate): bool
    {
        if (! $affiliate instanceof Affiliate || ! self::isMarked($affiliate)) {
            return false;
        }

        $metadata = $affiliate->metadata;
        $config = OwnerScopeConfigFactory::forModelClass(Affiliate::class);

        return is_array($metadata)
            && ($metadata[self::KIND_KEY] ?? null) === self::KIND_GUEST
            && $affiliate->getAttribute($config->ownerTypeColumn) === null
            && $affiliate->getAttribute($config->ownerIdColumn) === null;
    }

    public static function isEligibleForNewCredit(?Affiliate $affiliate): bool
    {
        if (! $affiliate instanceof Affiliate
            || ! self::isMarked($affiliate)
            || ! $affiliate->status instanceof Active
            || $affiliate->deactivated_at !== null
            || $affiliate->paused_at !== null) {
            return false;
        }

        $metadata = $affiliate->metadata;

        if (($metadata[self::KIND_KEY] ?? null) === self::KIND_GUEST) {
            return self::isMarkedGuest($affiliate);
        }

        return $affiliate->owner instanceof User;
    }
}
