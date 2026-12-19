<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface FinancialObligationReader
{
    public function hasNonConversionFinancialRecords(string $affiliateId): bool;
}
