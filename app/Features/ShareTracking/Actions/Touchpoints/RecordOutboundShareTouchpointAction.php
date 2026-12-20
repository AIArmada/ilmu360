<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\Touchpoints;

use AIArmada\Affiliates\Features\Attribution\Actions\RecordAffiliateTouchpoint;
use App\Features\ShareTracking\Api\OutboundShareTouchpointData;
use App\Features\ShareTracking\Api\OutboundShareTouchpointWriter;

final readonly class RecordOutboundShareTouchpointAction implements OutboundShareTouchpointWriter
{
    public function __construct(private RecordAffiliateTouchpoint $writer) {}

    public function recordOutboundShare(OutboundShareTouchpointData $data): void
    {
        $this->writer->recordOutboundShare($data->toPackageData());
    }
}
