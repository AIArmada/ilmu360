<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface GuestEventSubmissionClaims
{
    public function claimForAccount(string $accountId): int;
}
