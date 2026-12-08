<?php

declare(strict_types=1);

namespace App\Features\References\Queries;

use App\Features\Persons\Api\PublicAuthorIdsSql;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class PublicAuthorIdsPredicate implements Expression
{
    public function __construct(private PublicAuthorIdsSql $ids) {}

    public function getValue(Grammar $grammar): string
    {
        return 'reference_author_link.contributor_id in ('.$this->ids->sql.')';
    }
}
