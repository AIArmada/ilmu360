<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

final readonly class EventDirectorySqlColumn
{
    /**
     * @param  list<mixed>  $bindings
     */
    public function __construct(
        public string $sql,
        public array $bindings,
    ) {}
}
