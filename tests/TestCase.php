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
use RuntimeException;
use Tests\Support\Database\SeedsTestBaseline;

abstract class TestCase extends BaseTestCase
{
    private static ?string $databaseResetMode = null;

    private static bool $workerDatabaseVerified = false;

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

        $workerDatabase = $_SERVER['ILMU360_CI_WORKER_DATABASE'] ?? null;
        if ($mode !== null && $workerDatabase !== null && self::$workerDatabaseVerified === false) {
            if (DB::connection('pgsql')->scalar('select current_database()') !== $workerDatabase) {
                throw new RuntimeException('The test worker is connected to the wrong PostgreSQL database.');
            }

            self::$workerDatabaseVerified = true;
        }

        // Laravel shares its migrated flag across reset modes and test classes.
        // Rebuild when the reset mode or committed seed profile changes.
        $resetMode = $mode === null ? null : $mode.'|'.(isset($traits[SeedsTestBaseline::class]) ? 'seeded' : 'unseeded');

        if (
            self::$databaseResetMode === null
            && $workerDatabase !== null
            && $mode === RefreshDatabase::class
            && isset($traits[SeedsTestBaseline::class])
            && ($_SERVER['ILMU360_CI_PREMIGRATED_SEEDED'] ?? null) === '1'
        ) {
            RefreshDatabaseState::$migrated = true;
            self::$databaseResetMode = $resetMode;
        } elseif ($resetMode !== null && $resetMode !== self::$databaseResetMode) {
            RefreshDatabaseState::$migrated = false;
            self::$databaseResetMode = $resetMode;
        }

        return parent::setUpTraits();
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        if (app()->bound('filament')) {
            $filament = \Filament\Facades\Filament::getFacadeRoot();

            if (is_object($filament) && method_exists($filament, 'setCurrentPanel')) {
                \Filament\Facades\Filament::setCurrentPanel(null);
            }

            if (is_object($filament) && method_exists($filament, 'setTenant')) {
                \Filament\Facades\Filament::setTenant(null, isQuiet: true);
            }
        }

        parent::tearDown();
    }
}
