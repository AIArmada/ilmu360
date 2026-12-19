<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface NewAccountAttribution
{
    public function recordForNewAccount(
        string $accountId,
        SignupAttributionContext $context,
        bool $wasRecentlyCreated,
    ): void;
}
