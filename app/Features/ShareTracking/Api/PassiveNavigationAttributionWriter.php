<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface PassiveNavigationAttributionWriter
{
    public function touchPassiveNavigation(string $attributionId): void;
}
