<?php

declare(strict_types=1);

namespace App\Features\References\Queries;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

final readonly class ReferenceAuthorMatchPredicate implements Expression
{
    public function __construct(
        private string $table,
        private Builder $owners,
        private Builder $intermediates,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        return $grammar->wrap($this->table.'.id').' in ('
            .'with matched_author_owners as materialized ('.$this->owners->toSql().'), '
            .'matched_author_intermediates as ('.$this->intermediates->toSql().') '
            .'select reference_id from matched_author_owners '
            .'union all select id from "references" where parent_id in (select reference_id from matched_author_owners) '
            .'union all select id from "references" where parent_id in (select id from matched_author_intermediates)'
            .')';
    }
}
