<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Actions\LandingAttribution;

use AIArmada\Affiliates\Features\Attribution\Api\AttributionActivity;
use App\Features\ShareTracking\Api\PassiveNavigationAttributionWriter;

final readonly class TouchPassiveNavigationAttributionAction implements PassiveNavigationAttributionWriter
{
    public function __construct(private AttributionActivity $activity) {}

    public function touchPassiveNavigation(string $attributionId): void
    {
        $this->activity->touchPassiveLanding($attributionId);
    }
}
