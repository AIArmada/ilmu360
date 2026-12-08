<?php

declare(strict_types=1);

namespace App\Features\Persons\Api;

final readonly class PublicAuthorIdsSql
{
    /** @param  list<mixed>  $bindings */
    public function __construct(
        public string $sql,
        public array $bindings,
    ) {}
}
