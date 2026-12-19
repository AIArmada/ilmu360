<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Api;

interface MemberAffiliateProfileWriter
{
    public function ensureForUser(string $userId, string $name, ?string $email): MemberAffiliateProfileResult;
}
