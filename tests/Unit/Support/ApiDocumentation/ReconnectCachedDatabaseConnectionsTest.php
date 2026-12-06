<?php

declare(strict_types=1);

use App\Platform\ApiDocumentation\ReconnectCachedDatabaseConnections;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

it('reconnects cached database connections that may be missing their PDO instances', function () {
    $secondaryConnection = $this->createMock(Connection::class);
    $pgsqlConnection = $this->createMock(Connection::class);

    $secondaryConnection->expects($this->once())
        ->method('reconnectIfMissingConnection');

    $pgsqlConnection->expects($this->once())
        ->method('reconnectIfMissingConnection');

    $databaseManager = $this->createMock(DatabaseManager::class);
    $databaseManager->expects($this->once())
        ->method('getConnections')
        ->willReturn([
            'pgsql_secondary' => $secondaryConnection,
            'pgsql' => $pgsqlConnection,
        ]);

    new ReconnectCachedDatabaseConnections($databaseManager)();
});
