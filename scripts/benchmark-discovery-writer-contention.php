<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Api\EventLocations;
use App\Features\Institutions\Actions\ChangeInstitutionStatusAction;
use App\Features\Persons\Actions\ChangePersonStatusAction;
use App\Features\Places\Actions\Venues\SaveVenueAction;
use App\Features\Places\Models\Venue;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('APP_URL') !== 'http://127.0.0.1:8099'
    || ! in_array(count($argv), [2, 4], true)) {
    throw new RuntimeException('Disposable discovery benchmark runner required.');
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || DB::scalar('select current_database()') !== 'ilmu360_discovery_benchmark'
    || intdiv((int) DB::scalar('show server_version_num'), 10000) !== 19) {
    throw new RuntimeException('Disposable PostgreSQL 19 connection required.');
}

OwnerContext::setForRequest(null);

function contentionPercentile(array $values, float $percentile): ?float
{
    if ($values === []) {
        return null;
    }

    sort($values, SORT_NUMERIC);

    return round((float) $values[max(0, (int) ceil(count($values) * $percentile) - 1)], 3);
}

function contentionTransition(array $fixture, bool $restore): void
{
    switch ($fixture['kind']) {
        case 'person':
            app(ChangePersonStatusAction::class)->handle($fixture['id'], $restore ? 'verified' : 'rejected');
            $actual = DB::table('persons')->where('id', $fixture['id'])->value('status');
            break;
        case 'institution':
            app(ChangeInstitutionStatusAction::class)->handle($fixture['id'], $restore ? 'verified' : 'rejected');
            $actual = DB::table('institutions')->where('id', $fixture['id'])->value('status');
            break;
        case 'venue':
            app(SaveVenueAction::class)->handle(['status' => $restore ? 'verified' : 'inactive'], Venue::query()->whereKey($fixture['id'])->firstOrFail());
            $actual = DB::table('venues')->where('id', $fixture['id'])->value('status');
            break;
        case 'event':
            app(EventLocations::class)->sync($fixture['id'], $restore ? $fixture['original'] : $fixture['replacement']);
            $actual = DB::table('event_locations')->where('event_id', $fixture['id'])
                ->whereNull('event_occurrence_id')->whereNull('event_session_id')
                ->where('location_role', 'primary')->value('venue_id');
            break;
        default:
            throw new InvalidArgumentException('Unknown contention writer.');
    }

    $expected = match ($fixture['kind']) {
        'venue' => $restore ? 'verified' : 'inactive',
        'event' => $restore ? $fixture['original'] : $fixture['replacement'],
        default => $restore ? 'verified' : 'rejected',
    };

    if ($actual !== $expected || DB::connection()->transactionLevel() !== 0) {
        throw new RuntimeException('Committed writer state did not match the expected transition.');
    }
}

if (count($argv) === 4) {
    if ($argv[1] !== 'worker') {
        throw new RuntimeException('Invalid worker invocation.');
    }

    $fixture = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
    $barrier = $argv[3];
    $pairs = [];
    $lockSamples = [];
    $failures = [];
    $committed = 0;
    DB::statement("SET lock_timeout = '15s'");
    DB::statement("SET statement_timeout = '30s'");
    DB::listen(static function (QueryExecuted $query) use (&$lockSamples): void {
        if (str_contains($query->sql, 'pg_advisory_xact_lock')) {
            $lockSamples[] = (float) $query->time;
        }
    });

    if (! touch($barrier.'.ready.'.$fixture['slot'])) {
        throw new RuntimeException('Could not announce writer readiness.');
    }

    $deadline = microtime(true) + 45;
    while (! is_file($barrier)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Writer barrier timed out.');
        }
        usleep(10000);
    }

    for ($i = 0; $i < 10; $i++) {
        $started = hrtime(true);

        try {
            contentionTransition($fixture, false);
            $committed++;
            contentionTransition($fixture, true);
            $committed++;
            $pairs[] = (hrtime(true) - $started) / 1_000_000;
        } catch (Throwable $exception) {
            $failures[] = ['pair' => $i, 'type' => $exception::class, 'message' => $exception->getMessage()];

            try {
                contentionTransition($fixture, true);
            } catch (Throwable $restore) {
                $failures[] = ['pair' => $i, 'type' => $restore::class, 'message' => $restore->getMessage()];
            }

            break;
        }
    }

    echo json_encode(['kind' => $fixture['kind'], 'slot' => $fixture['slot'], 'committed' => $committed,
        'pairs_ms' => $pairs, 'generation_lock_ms' => $lockSamples, 'failures' => $failures], JSON_THROW_ON_ERROR).PHP_EOL;
    exit($committed === 20 && $failures === [] ? 0 : 1);
}

$output = $argv[1];
$people = DB::table('persons')->where('slug', 'like', 'benchmark-person-%')->where('status', 'verified')
    ->orderBy('slug')->limit(2)->pluck('id')->all();
$institutions = DB::table('institutions')->where('slug', 'like', 'benchmark-institution-%')->where('status', 'verified')
    ->orderBy('slug')->limit(2)->pluck('id')->all();
$eventRows = DB::table('event_locations as location')
    ->join('events as event', 'event.id', '=', 'location.event_id')
    ->join('venues as venue', 'venue.id', '=', 'location.venue_id')
    ->where('event.slug', 'like', 'benchmark-event-%')->where('event.status', 'approved')
    ->where('event.visibility', 'public')->whereNull('event.default_venue_id')
    ->where('venue.slug', 'like', 'benchmark-venue-%')->where('venue.status', 'verified')
    ->whereNull('location.event_occurrence_id')->whereNull('location.event_session_id')
    ->where('location.location_role', 'primary')
    ->select('event.id', 'location.venue_id')->distinct('location.venue_id')
    ->orderBy('location.venue_id')->orderBy('event.id')->limit(2)->get()->all();
$alternatives = DB::table('venues')->where('slug', 'like', 'benchmark-venue-%')->where('status', 'verified')
    ->whereNotIn('id', array_map(static fn (object $row): string => (string) $row->venue_id, $eventRows))
    ->orderBy('slug')->limit(2)->pluck('id')->all();

if (count($people) !== 2 || count($institutions) !== 2 || count($eventRows) !== 2 || count($alternatives) !== 2) {
    throw new RuntimeException('Missing distinct synthetic writer fixtures.');
}

$fixtures = [];
for ($i = 0; $i < 2; $i++) {
    $fixtures[] = ['kind' => 'person', 'id' => (string) $people[$i]];
    $fixtures[] = ['kind' => 'institution', 'id' => (string) $institutions[$i]];
    $fixtures[] = ['kind' => 'venue', 'id' => (string) $eventRows[$i]->venue_id];
    $fixtures[] = ['kind' => 'event', 'id' => (string) $eventRows[$i]->id,
        'original' => (string) $eventRows[$i]->venue_id, 'replacement' => (string) $alternatives[$i]];
}

$report = ['revision' => trim((string) shell_exec('git rev-parse HEAD')), 'trials' => [], 'accepted' => true];
foreach ([1, 4, 8] as $count) {
    $barrier = $output.'.start-'.$count;
    $processes = [];
    $deadlocksBefore = (int) DB::scalar('select deadlocks from pg_stat_database where datname = current_database()');

    try {
        for ($slot = 0; $slot < $count; $slot++) {
            $fixture = [...$fixtures[$slot], 'slot' => $slot];
            $process = new Process([PHP_BINARY, __FILE__, 'worker', json_encode($fixture, JSON_THROW_ON_ERROR), $barrier], dirname(__DIR__), null, null, 180);
            $process->start();
            $processes[] = $process;
        }

        $deadline = microtime(true) + 45;
        while (count(glob($barrier.'.ready.*') ?: []) !== $count) {
            if (microtime(true) > $deadline || array_any($processes, static fn (Process $process): bool => ! $process->isRunning())) {
                throw new RuntimeException('Not all contention writers reached the barrier.');
            }
            usleep(10000);
        }

        $started = hrtime(true);
        if (! touch($barrier)) {
            throw new RuntimeException('Could not release the contention barrier.');
        }

        $workers = [];
        $accepted = true;
        foreach ($processes as $process) {
            $process->wait();
            $worker = json_decode(trim($process->getOutput()), true);
            if (! is_array($worker)) {
                $worker = ['committed' => 0, 'pairs_ms' => [], 'generation_lock_ms' => [],
                    'failures' => [['message' => 'No valid worker report: '.$process->getErrorOutput()]]];
            }
            $accepted = $accepted && $process->isSuccessful() && $worker['committed'] === 20
                && count($worker['pairs_ms']) === 10 && $worker['generation_lock_ms'] !== [] && $worker['failures'] === [];
            $workers[] = $worker;
        }

        $seconds = (hrtime(true) - $started) / 1_000_000_000;
        DB::scalar('select pg_stat_clear_snapshot()');
        $deadlocks = (int) DB::scalar('select deadlocks from pg_stat_database where datname = current_database()') - $deadlocksBefore;
        $committed = array_sum(array_column($workers, 'committed'));
        $accepted = $accepted && $deadlocks === 0 && $committed === 20 * $count;
        $report['trials'][] = [
            'workers' => $count,
            'accepted' => $accepted,
            'committed' => $committed,
            'deadlocks' => $deadlocks,
            'writes_per_second' => round($committed / max(0.001, $seconds), 3),
            'pair_p95_ms' => contentionPercentile(array_merge(...array_column($workers, 'pairs_ms')), 0.95),
            'generation_lock_p95_ms' => contentionPercentile(array_merge(...array_column($workers, 'generation_lock_ms')), 0.95),
            'details' => $workers,
        ];
        $report['accepted'] = $report['accepted'] && $accepted;
    } catch (Throwable $exception) {
        $report['trials'][] = ['workers' => $count, 'accepted' => false, 'error' => $exception->getMessage()];
        $report['accepted'] = false;
    } finally {
        foreach ($processes as $process) {
            $process->stop();
        }
        foreach (glob($barrier.'*') ?: [] as $marker) {
            unlink($marker);
        }
        file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
    }
}

echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
exit($report['accepted'] ? 0 : 1);
