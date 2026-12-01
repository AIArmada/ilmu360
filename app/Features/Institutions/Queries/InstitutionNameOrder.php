<?php

declare(strict_types=1);

namespace App\Features\Institutions\Queries;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

final readonly class InstitutionNameOrder implements Expression
{
    public function __construct(private Builder $nameQuery) {}

    public function getValue(Grammar $grammar): string
    {
        $sql = $this->nameQuery->toSql();

        return "case when lower(coalesce(institutions.name, '')) = ? or lower(coalesce(({$sql}), '')) = ? then 0 when lower(coalesce(institutions.name, '')) like ? or lower(coalesce(({$sql}), '')) like ? then 1 else 2 end";
    }

    /** @return list<mixed> */
    public function bindings(string $search): array
    {
        $bindings = $this->nameQuery->getBindings();

        return [$search, ...$bindings, $search, $search.'%', ...$bindings, $search.'%'];
    }
}
