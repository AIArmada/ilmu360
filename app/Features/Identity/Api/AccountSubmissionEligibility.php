<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface AccountSubmissionEligibility
{
    public function syncForAccount(string $accountId): void;
}
