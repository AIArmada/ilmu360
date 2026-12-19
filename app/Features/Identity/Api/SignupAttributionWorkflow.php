<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface SignupAttributionWorkflow
{
    public function recordForNewAccount(
        string $accountId,
        SignupAttributionContext $context,
        bool $wasRecentlyCreated,
    ): ?SignupAttributionSnapshot;

    public function confirmForAccount(string $accountId): ?SignupAttributionSnapshot;

    public function linkGuestReferralsForClaim(
        string $claimId,
        string $affiliateId,
        string $claimantType,
        string $claimantId,
    ): int;
}
