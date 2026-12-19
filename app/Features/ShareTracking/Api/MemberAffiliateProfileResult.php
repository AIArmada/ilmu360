<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

final readonly class MemberAffiliateProfileResult
{
    public function __construct(
        public string $affiliateId,
        public bool $eligible,
    ) {}
}
