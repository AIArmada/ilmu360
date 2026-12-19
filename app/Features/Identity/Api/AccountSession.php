<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

final readonly class AccountSession
{
    public function __construct(
        public string $accountId,
        public string $accessToken,
    ) {}
}
