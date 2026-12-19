<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface MarkedShareAffiliateIds
{
    /** @return list<string> */
    public function allMarkedAffiliateIds(): array;
}
