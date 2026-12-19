<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\Touchpoints;

use AIArmada\Affiliates\Features\Attribution\Actions\RecordAffiliateTouchpoint;
use App\Features\ShareTracking\Api\VisitTouchpointData;
use App\Features\ShareTracking\Api\VisitTouchpointWriter;

/**
 * Persists a visit touchpoint through the Affiliates package model so its
 * configured table resolver and owner context remain in effect.
 *
 * The caller owns the enclosing transaction, browser-selection lock order,
 * and visit-deduplication decision.
 */
final readonly class RecordVisitTouchpointAction implements VisitTouchpointWriter
{
    public function __construct(private RecordAffiliateTouchpoint $writer) {}

    public function recordVisit(VisitTouchpointData $data): void
    {
        $this->writer->recordVisit($data->toPackageData());
    }
}
