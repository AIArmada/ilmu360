<?php

declare(strict_types=1);

namespace Tests\Support\Performance;

use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Database\Events\MigrationsStarted;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Queue\Events\JobProcessing;
use Spatie\MediaLibrary\Conversions\Jobs\PerformConversionsJob;

final class TestProfile
{
    private readonly int $started;

    private int $resetFinished = 0;

    private int $queries = 0;

    private int $resetQueries = 0;

    private int $migrations = 0;

    private int $migrationBatches = 0;

    private int $migrationStarted = 0;

    private int $migrationNanoseconds = 0;

    private int $conversionJobs = 0;

    public function __construct()
    {
        $this->started = hrtime(true);
        $events = app('events');

        $events->listen(QueryExecuted::class, function (QueryExecuted $event): void {
            if ($event->connection->getDriverName() === 'pgsql') {
                $this->queries++;
            }
        });
        $events->listen(MigrationEnded::class, function (): void {
            $this->migrations++;
        });
        $events->listen(MigrationsStarted::class, function (): void {
            $this->migrationBatches++;
            $this->migrationStarted = hrtime(true);
        });
        $events->listen(MigrationsEnded::class, function (): void {
            if ($this->migrationStarted !== 0) {
                $this->migrationNanoseconds += hrtime(true) - $this->migrationStarted;
                $this->migrationStarted = 0;
            }
        });
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->job->resolveName() === PerformConversionsJob::class) {
                $this->conversionJobs++;
            }
        });
    }

    public function resetFinished(): void
    {
        $this->resetFinished = hrtime(true);
        $this->resetQueries = $this->queries;
    }

    public function record(string $test): void
    {
        $destination = getenv('ILMU360_TEST_PROFILE_OUTPUT');

        if (! is_string($destination) || $destination === '' || $this->resetFinished === 0) {
            throw new \RuntimeException('Test profiling did not complete initialization.');
        }

        $data = [
            'test' => $test,
            'reset_seconds' => ($this->resetFinished - $this->started) / 1e9,
            'elapsed_seconds' => (hrtime(true) - $this->started) / 1e9,
            'reset_queries' => $this->resetQueries,
            'queries_after_reset' => $this->queries - $this->resetQueries,
            'migration_batches' => $this->migrationBatches,
            'migration_events' => $this->migrations,
            'migration_seconds' => $this->migrationNanoseconds / 1e9,
            'conversion_job_processing_events' => $this->conversionJobs,
        ];

        if (file_put_contents($destination, json_encode($data, JSON_THROW_ON_ERROR).PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException('Unable to record test profile.');
        }
    }
}
