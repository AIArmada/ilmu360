<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface OutboundShareTouchpointWriter
{
    public function recordOutboundShare(OutboundShareTouchpointData $data): void;
}
