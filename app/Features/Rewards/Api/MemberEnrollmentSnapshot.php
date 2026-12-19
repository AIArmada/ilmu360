<?php

declare(strict_types=1);

namespace App\Features\Rewards\Api;

final readonly class MemberEnrollmentSnapshot
{
    public function __construct(
        public string $enrollmentId,
        public ?string $acceptanceId,
        public string $programId,
        public string $memberId,
        public string $status,
        public ?string $materialTermsHash = null,
    ) {}
}
