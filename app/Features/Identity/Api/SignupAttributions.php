<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface SignupAttributions
{
    public function findForAccount(string $accountId): ?SignupAttributionSnapshot;

    public function lockForAccount(string $accountId): ?SignupAttributionSnapshot;

    public function record(RecordSignupAttributionInput $input): SignupAttributionSnapshot;

    public function confirm(string $attributionId): ?SignupAttributionSnapshot;

    public function linkGuestReferrals(string $affiliateId, string $referrerAccountId): int;

    /**
     * @return list<string>
     */
    public function confirmedReferralAccountIds(string $referrerAccountId): array;
}
