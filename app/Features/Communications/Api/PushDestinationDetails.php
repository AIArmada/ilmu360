<?php

declare(strict_types=1);

namespace App\Features\Communications\Api;

use AIArmada\Communications\Features\RecipientRouting\Data\PushDestinationData;
use Carbon\CarbonImmutable;

final readonly class PushDestinationDetails
{
    public function __construct(
        public string $platform,
        public string $fcmToken,
        public string $appVersion,
        public string $deviceLabel,
        public string $locale,
        public string $timezone,
        public ?string $lastSeenAt,
    ) {}

    public function toPackageData(): PushDestinationData
    {
        return new PushDestinationData(
            token: $this->fcmToken,
            platform: $this->platform,
            appVersion: $this->appVersion,
            deviceLabel: $this->deviceLabel,
            locale: $this->locale,
            timezone: $this->timezone,
            lastSeenAt: is_string($this->lastSeenAt) && $this->lastSeenAt !== '' ? CarbonImmutable::parse($this->lastSeenAt) : null,
        );
    }
}
