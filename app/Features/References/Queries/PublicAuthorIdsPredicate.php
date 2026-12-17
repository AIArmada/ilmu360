<?php

declare(strict_types=1);

namespace App\Features\References\Queries;

use App\Features\Persons\Api\PublicAuthorIdsSql;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class PublicAuthorIdsPredicate implements Expression
{
    /** @param 'reference_author_link.contributor_id'|'persons.id' $column */
    public function __construct(private PublicAuthorIdsSql $ids, private string $column = 'reference_author_link.contributor_id') {}

    public function getValue(Grammar $grammar): string
    {
        return $this->column.' in ('.$this->ids->sql.')';
    }
}
