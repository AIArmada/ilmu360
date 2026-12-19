<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\OutboundAttribution;

use AIArmada\Affiliates\Features\Attribution\Actions\CreateOutboundAttribution;
use App\Features\ShareTracking\Api\CreateOutboundShareAttributionData;
use App\Features\ShareTracking\Api\OutboundShareAttributionReceipt;
use App\Features\ShareTracking\Api\OutboundShareAttributionWriter;

final readonly class CreateOutboundShareAttributionAction implements OutboundShareAttributionWriter
{
    public function __construct(private CreateOutboundAttribution $writer) {}

    public function createOutboundShareAttribution(CreateOutboundShareAttributionData $data): OutboundShareAttributionReceipt
    {
        $attribution = $this->writer->handle($data->toPackageData());

        return new OutboundShareAttributionReceipt(
            attributionId: (string) $attribution->getKey(),
            visitorKey: $attribution->visitor_key === null ? null : (string) $attribution->visitor_key,
            origin: $attribution->origin === null ? null : (string) $attribution->origin,
        );
    }
}
