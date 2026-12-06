<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

use AIArmada\Affiliates\Features\Attribution\Data\OutboundShareTouchpointData as PackageData;

/**
 * Scalar facts required to record an outbound-share touchpoint.
 */
final readonly class OutboundShareTouchpointData
{
    public function __construct(
        public string $attributionId,
        public string $affiliateId,
        public string $affiliateCode,
        public ?string $ipAddressHash,
        public string $linkId,
        public ?string $subjectType,
        public ?string $subjectKey,
        public ?string $subjectId,
        public string $subjectInstance,
        public ?string $subjectTitleSnapshot,
        public ?string $visitorKey,
        public string $channel,
        public ?string $origin,
    ) {}

    public function toPackageData(): PackageData
    {
        return new PackageData(
            attributionId: $this->attributionId,
            affiliateId: $this->affiliateId,
            affiliateCode: $this->affiliateCode,
            ipAddressHash: $this->ipAddressHash,
            linkId: $this->linkId,
            subjectType: $this->subjectType,
            subjectKey: $this->subjectKey,
            subjectId: $this->subjectId,
            subjectInstance: $this->subjectInstance,
            subjectTitleSnapshot: $this->subjectTitleSnapshot,
            visitorKey: $this->visitorKey,
            channel: $this->channel,
            origin: $this->origin,
        );
    }
}
