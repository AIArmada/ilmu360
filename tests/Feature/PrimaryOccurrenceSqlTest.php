<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Features\Events\Queries\PrimaryOccurrenceSql;

it('compiles schedule expressions with bound comparison values', function (): void {
    $date = '2026-10-10 12:00:00';
    $query = Event::query()
        ->where(PrimaryOccurrenceSql::forColumn('starts_at'), '>=', $date)
        ->orderBy(PrimaryOccurrenceSql::forColumn('starts_at'));

    expect($query->toSql())->toContain('case when')
        ->and($query->getBindings())->toContain($date);
});

it('rejects invalid schedule SQL identifiers', function (): void {
    expect(fn () => PrimaryOccurrenceSql::forColumn('starts_at', 'events; select 1'))
        ->toThrow(InvalidArgumentException::class);
});
