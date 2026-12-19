<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Support;

final readonly class ClaimRecipientSnapshot
{
    public function __construct(
        public string $affiliateId,
    ) {}
}
