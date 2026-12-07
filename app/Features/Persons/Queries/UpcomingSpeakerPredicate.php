<?php

declare(strict_types=1);

namespace App\Features\Persons\Queries;

use App\Features\Events\Api\EventDirectorySqlColumn;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class UpcomingSpeakerPredicate implements Expression
{
    public function __construct(private EventDirectorySqlColumn $predicate) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->predicate->sql;
    }
}
