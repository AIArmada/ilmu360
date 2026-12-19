<?php

declare(strict_types=1);

namespace App\Features\Membership\Api;

final readonly class MembershipSubject
{
    public function __construct(
        public MemberSubjectType $type,
        public string $id,
        public string $label,
        public ?string $publicUrl = null,
        public ?string $status = null,
        public ?string $imageUrl = null,
        public ?string $adminUrl = null,
    ) {}
}
