<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * Immutable owner-registered SQL fragment with its positional bindings.
 *
 * Public immutable correlated SQL expression for the institution directory.
 */
final readonly class EventDirectorySqlColumn implements Expression
{
    /**
     * @param  list<mixed>  $bindings
     */
    public function __construct(
        public string $sql,
        public array $bindings,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }
}
