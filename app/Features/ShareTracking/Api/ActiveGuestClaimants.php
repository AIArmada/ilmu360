<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface ActiveGuestClaimants
{
    public function activeClaimantIdForAffiliate(string $affiliateId): ?string;
}
