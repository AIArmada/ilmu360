<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

use DateTimeImmutable;

final readonly class AccountToken
{
    public function __construct(
        public int|string $id,
        public string $name,
        public ?DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $lastUsedAt,
    ) {}
}
