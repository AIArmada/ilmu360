<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface VisitTouchpointWriter
{
    public function recordVisit(VisitTouchpointData $data): void;
}
