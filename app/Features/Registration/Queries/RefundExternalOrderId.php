<?php

declare(strict_types=1);

namespace App\Features\Registration\Queries;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

final readonly class RefundExternalOrderId implements Expression
{
    public function __construct(private string $registrationTable) {}

    public function getValue(Grammar $grammar): string
    {
        $column = $grammar->wrap($this->registrationTable.'.external_order_id');

        return "case when {$column} ~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' then cast({$column} as uuid) end";
    }
}
