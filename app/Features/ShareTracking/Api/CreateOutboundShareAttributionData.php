<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

use AIArmada\Affiliates\Features\Attribution\Data\CreateOutboundShareAttributionData as PackageData;

/** Scalar facts for creating or reusing an outbound-share attribution. */
final readonly class CreateOutboundShareAttributionData
{
    public function __construct(
        public string $affiliateId,
        public string $affiliateCode,
        public ?string $userId,
        public string $affiliateLinkId,
        public ?string $subjectType,
        public string $lookupSubjectKey,
        public ?string $subjectKey,
        public ?string $subjectId,
        public string $subjectInstance,
        public ?string $origin,
        public ?string $subjectTitleSnapshot,
        public string $channel,
    ) {}

    public function toPackageData(): PackageData
    {
        return new PackageData(
            affiliateId: $this->affiliateId,
            affiliateCode: $this->affiliateCode,
            userId: $this->userId,
            affiliateLinkId: $this->affiliateLinkId,
            subjectType: $this->subjectType,
            lookupSubjectKey: $this->lookupSubjectKey,
            subjectKey: $this->subjectKey,
            subjectId: $this->subjectId,
            subjectInstance: $this->subjectInstance,
            origin: $this->origin,
            subjectTitleSnapshot: $this->subjectTitleSnapshot,
            channel: $this->channel,
        );
    }
}
