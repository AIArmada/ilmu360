<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

final readonly class OutboundShareAttributionReceipt
{
    public function __construct(
        public string $attributionId,
        public ?string $visitorKey,
        public ?string $origin,
    ) {}
}
