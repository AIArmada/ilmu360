<?php

declare(strict_types=1);

namespace App\Platform\Search;

use App\Shared\Discovery\PublicSearchIdsSql;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class PublicSearchIdPredicate implements Expression
{
    public function __construct(
        private string $column,
        private PublicSearchIdsSql $selection,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        return $grammar->wrap($this->column).' in ('.$this->selection->sql.')';
    }
}
