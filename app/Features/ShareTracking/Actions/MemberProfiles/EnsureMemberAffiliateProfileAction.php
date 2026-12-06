<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\MemberProfiles;

use AIArmada\Affiliates\Features\Identity\Actions\EnsureOwnedAffiliate;
use AIArmada\Affiliates\Features\Identity\Data\OwnedAffiliateData;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\ShareTracking\Api\MemberAffiliateProfileResult;
use App\Features\ShareTracking\Api\MemberAffiliateProfileWriter;
use App\Features\ShareTracking\Support\ShareTrackingProfile;
use App\Shared\Auth\UserMorphType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class EnsureMemberAffiliateProfileAction implements MemberAffiliateProfileWriter
{
    public function __construct(private EnsureOwnedAffiliate $ensure, private UserMorphType $userMorphType) {}

    public function ensureForUser(string $userId, string $name, ?string $email): MemberAffiliateProfileResult
    {
        $ownerType = $this->userMorphType->morphClass();
        $owner = OwnerContext::resolve();
        if (! $owner instanceof Model || $owner->getMorphClass() !== $ownerType || (string) $owner->getKey() !== $userId) {
            throw new InvalidArgumentException('Member share profiles require a matching owner context.');
        }

        $affiliate = $this->ensure->handle($owner, new OwnedAffiliateData(
            code: 'I360'.Str::upper(substr(hash('sha256', 'share-member-v1|'.$ownerType.'|'.$userId), 0, 12)),
            name: $name,
            email: $email,
            purpose: ShareTrackingProfile::PURPOSE_SHARE_MEMBER,
            identityMarker: ShareTrackingProfile::memberMetadata(),
            description: 'ilmu360 share-tracking affiliate profile',
        ));

        return new MemberAffiliateProfileResult((string) $affiliate->getKey(), ShareTrackingProfile::isEligibleForNewCredit($affiliate));
    }
}
