<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface LandingAttributionWriter
{
    public function createLandingAttribution(CreateLandingAttributionData $data): LandingAttributionReceipt;
}
