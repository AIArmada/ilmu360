<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

final readonly class AccountRecord
{
    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<string>  $roles
     */
    public function __construct(
        public AccountProfile $profile,
        public array $attributes,
        public array $roles,
    ) {}
}
