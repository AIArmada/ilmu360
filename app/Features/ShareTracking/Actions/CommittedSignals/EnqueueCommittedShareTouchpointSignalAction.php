<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\CommittedSignals;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use App\Features\ShareTracking\Services\CommittedShareSignalProducer;

final readonly class EnqueueCommittedShareTouchpointSignalAction
{
    public function __construct(private CommittedShareSignalProducer $producer) {}

    public function handle(AffiliateTouchpoint $touchpoint): void
    {
        $this->producer->acceptNew($touchpoint);
    }
}
