<?php

declare(strict_types=1);

namespace App\Features\References\Queries;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

final readonly class ReferenceRankPredicate implements Expression
{
    public function __construct(private Builder $rank) {}

    public function getValue(Grammar $grammar): string
    {
        return '('.$this->rank->toSql().') >= ?';
    }
}
