<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\Touchpoints;

use AIArmada\Affiliates\Features\Attribution\Actions\RecordAffiliateTouchpoint;
use App\Features\ShareTracking\Api\OutboundShareTouchpointData;
use App\Features\ShareTracking\Api\OutboundShareTouchpointWriter;

/**
 * Writes the outbound-share touchpoint using the package model and table resolver.
 * The caller owns the surrounding transaction and link lock order.
 */
final readonly class RecordOutboundShareTouchpointAction implements OutboundShareTouchpointWriter
{
    public function __construct(private RecordAffiliateTouchpoint $writer) {}

    public function recordOutboundShare(OutboundShareTouchpointData $data): void
    {
        $this->writer->recordOutboundShare($data->toPackageData());
    }
}
