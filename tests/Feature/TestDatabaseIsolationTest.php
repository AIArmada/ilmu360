<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

it('migrates only a disposable test database', function (): void {
    $connection = DB::connection();

    expect(app()->environment())->toBe('testing')
        ->and(config('database.connections'))->toHaveCount(1)
        ->and($connection->getConfig('url'))->toBeNull()
        ->and(Schema::hasTable('migrations'))->toBeTrue()
        ->and($connection->getDriverName())->toBe('pgsql')
        ->and((string) $connection->scalar('show server_version_num'))->toMatch('/^19[0-9]{4}$/')
        ->and($connection->getConfig('host'))->toBe('127.0.0.1')
        ->and($connection->getDatabaseName())->toMatch('/^ilmu360_test(?:_test_[0-9]+)?$/');
});
