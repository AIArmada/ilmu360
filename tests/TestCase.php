<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    private static ?string $databaseResetMode = null;

    /** @var array<string, bool> */
    private static array $tableExists = [];

    public $service;

    public $user;

    /**
     * @return array<class-string, class-string>
     */
    protected function setUpTraits(): array
    {
        $traits = class_uses_recursive(static::class);
        $mode = match (true) {
            isset($traits[DatabaseTruncation::class]) => DatabaseTruncation::class,
            isset($traits[RefreshDatabase::class]) => RefreshDatabase::class,
            isset($traits[DatabaseMigrations::class]) => DatabaseMigrations::class,
            isset($traits[DatabaseTransactions::class]) => DatabaseTransactions::class,
            default => null,
        };

        // Truncation and transactional tests share Laravel's migrated flag.
        // Rebuild at a mode boundary so committed rows never leak into rollback tests.
        if ($mode !== null && $mode !== self::$databaseResetMode) {
            RefreshDatabaseState::$migrated = false;
            self::$databaseResetMode = $mode;
        }

        if (RefreshDatabaseState::$migrated === false || $mode === DatabaseMigrations::class) {
            self::$tableExists = [];
        }

        return parent::setUpTraits();
    }

    protected function schemaHasTableForTest(string $table): bool
    {
        $connection = DB::connection();
        $key = $connection->getName().'|'.$connection->getDatabaseName().'|'.$connection->getConfig('search_path').'|'.$table;

        return self::$tableExists[$key] ??= Schema::hasTable($table);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }
}
