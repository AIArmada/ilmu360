<?php

declare(strict_types=1);

namespace App\Shared\Discovery;

final readonly class PublicSearchIdsSql
{
    /** @param  list<mixed>  $bindings */
    public function __construct(
        public string $sql,
        public array $bindings,
    ) {}
}
