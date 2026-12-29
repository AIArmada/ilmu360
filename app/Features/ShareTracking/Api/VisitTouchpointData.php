<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

use AIArmada\Affiliates\Features\Attribution\Data\VisitTouchpointData as PackageData;
use Carbon\CarbonImmutable;

final readonly class VisitTouchpointData
{
    public function __construct(
        public string $attributionId,
        public string $affiliateId,
        public string $affiliateCode,
        public ?string $source,
        public ?string $medium,
        public ?string $campaign,
        public ?string $term,
        public ?string $content,
        public ?string $ipAddressHash,
        public string $visitKind,
        public ?string $linkId,
        public ?string $visitorKey,
        public ?string $channel,
        public ?string $origin,
        public ?string $url,
        public ?string $subjectType,
        public ?string $subjectKey,
        public ?string $subjectId,
        public CarbonImmutable $touchedAt,
        public ?string $userAgent,
        public ?string $fingerprint,
    ) {}

    public function toPackageData(): PackageData
    {
        return new PackageData(
            attributionId: $this->attributionId,
            affiliateId: $this->affiliateId,
            affiliateCode: $this->affiliateCode,
            source: $this->source,
            medium: $this->medium,
            campaign: $this->campaign,
            term: $this->term,
            content: $this->content,
            ipAddressHash: $this->ipAddressHash,
            visitKind: $this->visitKind,
            linkId: $this->linkId,
            visitorKey: $this->visitorKey,
            channel: $this->channel,
            origin: $this->origin,
            url: $this->url,
            subjectType: $this->subjectType,
            subjectKey: $this->subjectKey,
            subjectId: $this->subjectId,
            touchedAt: $this->touchedAt,
            userAgent: $this->userAgent,
            fingerprint: $this->fingerprint,
        );
    }
}
