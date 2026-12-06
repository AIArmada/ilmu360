<?php

declare(strict_types=1);

use Illuminate\Database\Connection;

it('rejects an unsupported database driver before executing extension statements', function (): void {
    $migration = require database_path('migrations/0001_01_00_000000_enable_postgresql_extensions.php');
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('getDriverName')->once()->andReturn('unsupported');
    $connection->shouldNotReceive('statement');

    expect(fn () => $migration->enableExtensions($connection))
        ->toThrow(RuntimeException::class, 'PostgreSQL is required.');
});
