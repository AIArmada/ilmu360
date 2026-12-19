<?php

declare(strict_types=1);

namespace App\Shared\Auditing;

interface RecordsCustomAuditDifferences
{
    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordCustomAuditDifferences(string $event, array $before, array $after): void;
}
