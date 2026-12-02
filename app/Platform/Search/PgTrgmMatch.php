<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class PgTrgmMatch implements Expression
{
    public function __construct(private string $column) {}

    public function getValue(Grammar $grammar): string
    {
        $wrapped = $grammar->wrap($this->column);

        return "(lower({$wrapped}) % ? or coalesce(word_similarity(?, lower({$wrapped})), 0) >= ?)";
    }
}
