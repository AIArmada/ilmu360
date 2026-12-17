<?php

declare(strict_types=1);

use AIArmada\Addressing\Support\ModelResolver;
use App\Features\Events\Models\Event;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Models\Person;
use App\Features\Places\Models\Venue;
use App\Features\References\Models\Reference;
use App\Platform\Search\DirectoryPageQuery;
use App\Shared\Cache\DiscoveryCache;
use Illuminate\Cache\Events\CacheHit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event as Events;
use Symfony\Component\Process\Process;

function discoveryLockWorker(string $body): string
{
    return <<<'PHP_WRAP'
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    if (! $app->environment('testing') || preg_match('/^ilmu360_test(?:_test_[1-9][0-9]*)?$/', $argv[1]) !== 1) {
        throw new RuntimeException('Refusing a non-test discovery lock database.');
    }
    $connection = Illuminate\Support\Facades\DB::connection();
    if ($connection->scalar('select current_database()') !== $argv[1]) {
        throw new RuntimeException('Discovery lock worker connected to the wrong database.');
    }
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    AIArmada\CommerceSupport\Support\OwnerContext::setForRequest(null);
    $connection->statement("SET lock_timeout = '60s'");
    echo 'READY '.(int) $connection->scalar('select pg_backend_pid()').PHP_EOL;
    flush();
    PHP_WRAP.$body;
}

function discoveryLockWaitForWorkerLock(int $workerPid, Process $process): void
{
    $deadline = microtime(true) + 30;

    while (microtime(true) < $deadline) {
        $waiting = DB::connection()->scalar(
            "select count(*) from pg_stat_activity where pid = ? and wait_event_type = 'Lock'",
            [$workerPid],
        );

        if ((int) $waiting > 0) {
            return;
        }

        usleep(100_000);
    }

    throw new RuntimeException('Timed out waiting for the discovery lock worker to block. Running: '.($process->isRunning() ? 'yes' : 'no').' Output: '.$process->getIncrementalOutput().' Error: '.$process->getIncrementalErrorOutput());
}

function discoveryLockWorkerLocks(int $workerPid, string $relation): array
{
    $rows = DB::connection()->select(
        'select locks.granted, locks.locktype from pg_locks locks
         join pg_class relation on relation.oid = locks.relation
         where locks.pid = ? and relation.relname = ?',
        [$workerPid, $relation],
    );

    return array_map(
        static fn (object $row): array => ['granted' => (bool) $row->granted, 'locktype' => (string) $row->locktype],
        $rows,
    );
}

it('locks reference authors before the discovery generation lock', function (): void {
    $person = Person::factory()->create(['status' => 'verified']);
    $reference = Reference::factory()->create();
    $connection = DB::connection();
    $database = (string) $connection->getDatabaseName();

    $worker = discoveryLockWorker(<<<'PHP_WRAP'
    $reference = App\Features\References\Models\Reference::query()->withoutOwnerScope()->whereKey($argv[2])->sole();
    app(App\Features\References\Actions\SaveReferenceAction::class)->handle(
        ['title' => 'Lock ordering probe', 'author_ids' => [$argv[3]]],
        $reference,
    );
    echo 'DONE'.PHP_EOL;
    PHP_WRAP);

    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', $database,
        (string) $reference->getKey(), (string) $person->getKey(),
    ], base_path(), [
        'APP_ENV' => 'testing',
        'ADDRESSING_SPATIAL_POSTGIS' => 'true',
        'ILMU360_TEST_SUITE' => '1',
    ]);

    $connection->beginTransaction();

    try {
        $connection->statement('select id from persons where id = ? for update', [(string) $person->getKey()]);

        $process->start();
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'READY '));

        $output = $process->getIncrementalOutput();
        expect($output)->toMatch('/READY (\d+)/');

        preg_match('/READY (\d+)/', $output, $matches);
        $workerPid = (int) $matches[1];

        discoveryLockWaitForWorkerLock($workerPid, $process);

        $waitingOnPerson = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'transactionid' and not granted",
            [$workerPid],
        ) > 0;
        $advisoryHeld = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'advisory' and granted",
            [$workerPid],
        );

        expect($waitingOnPerson)->toBeTrue()
            ->and($advisoryHeld)->toBe(0);

        $connection->rollBack();

        $process->wait();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('DONE')
            ->and(Reference::query()->withoutOwnerScope()->whereKey($reference->getKey())->sole()->contributorsForRole('author')->count())->toBe(1);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $process->stop();
    }
});

it('locks the primary address pivot before returning from the address lock', function (): void {
    $institution = Institution::factory()->create();
    attachTestInstitutionAddress($institution, ['line1' => 'Lock ordering probe']);
    $addressableClass = ModelResolver::addressableClass();
    $primaryAddress = $institution->primaryAddress();
    expect($primaryAddress)->not->toBeNull();

    $pivot = $addressableClass::query()
        ->where('addressable_id', (string) $institution->getKey())
        ->where('address_id', (string) $primaryAddress->getKey())
        ->where('is_primary', true)
        ->sole();
    $pivotTable = $pivot->getTable();
    $connection = DB::connection();
    $database = (string) $connection->getDatabaseName();

    $worker = discoveryLockWorker(<<<'PHP_WRAP'
    $connection->transaction(function () use ($argv): void {
        $institution = App\Features\Institutions\Models\Institution::query()->whereKey($argv[2])->lockForUpdate()->sole();
        app(App\Platform\Directory\EntityRelationSync::class)->lockExistingPrimaryAddress($institution);
        echo 'LOCKED'.PHP_EOL;
    });
    echo 'DONE'.PHP_EOL;
    PHP_WRAP);

    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', $database, (string) $institution->getKey(),
    ], base_path(), [
        'APP_ENV' => 'testing',
        'ADDRESSING_SPATIAL_POSTGIS' => 'true',
        'ILMU360_TEST_SUITE' => '1',
    ]);

    $connection->beginTransaction();

    try {
        $connection->statement("select id from \"{$pivotTable}\" where id = ? for update", [(string) $pivot->getKey()]);

        $process->start();
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'READY '));

        $output = $process->getIncrementalOutput();
        expect($output)->toMatch('/READY (\d+)/');

        preg_match('/READY (\d+)/', $output, $matches);
        $workerPid = (int) $matches[1];

        discoveryLockWaitForWorkerLock($workerPid, $process);

        $waitingOnPivot = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'transactionid' and not granted",
            [$workerPid],
        ) > 0;
        $pivotLocks = discoveryLockWorkerLocks($workerPid, $pivotTable);
        $attemptingPivot = array_any($pivotLocks, static fn (array $lock): bool => $lock['granted'] && $lock['locktype'] === 'tuple');

        expect($waitingOnPivot)->toBeTrue()
            ->and($attemptingPivot)->toBeTrue();

        $connection->rollBack();

        $process->wait();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('DONE');
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $process->stop();
    }
});

it('locks the institution primary address before the generation lock on contribution apply', function (): void {
    $country = ensureTestMalaysiaCountry();
    $institution = Institution::factory()->create(['name' => 'Institution Lock Origin']);
    attachTestInstitutionAddress($institution, [
        'line1' => 'Institution lock origin address',
        'country_id' => (string) $country->getKey(),
        'country_code' => 'MY',
    ]);
    $address = $institution->primaryAddress();
    expect($address)->not->toBeNull();
    $connection = DB::connection();
    $database = (string) $connection->getDatabaseName();

    $worker = discoveryLockWorker(<<<'PHP_WRAP'
    $institution = App\Features\Institutions\Models\Institution::query()->whereKey($argv[2])->sole();
    app(App\Features\Institutions\Actions\ApplyInstitutionContributionAction::class)->handle($institution, [
        'name' => 'Institution Lock Applied',
        'address' => ['line1' => 'Institution lock applied address', 'country_id' => $argv[3]],
    ]);
    echo 'DONE'.PHP_EOL;
    PHP_WRAP);

    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', $database,
        (string) $institution->getKey(), (string) $country->getKey(),
    ], base_path(), [
        'APP_ENV' => 'testing',
        'ADDRESSING_SPATIAL_POSTGIS' => 'true',
        'ILMU360_TEST_SUITE' => '1',
    ]);

    $connection->beginTransaction();

    try {
        $connection->statement('select id from addresses where id = ? for update', [(string) $address->getKey()]);

        $process->start();
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'READY '));

        $output = $process->getIncrementalOutput();
        expect($output)->toMatch('/READY (\d+)/');

        preg_match('/READY (\d+)/', $output, $matches);
        $workerPid = (int) $matches[1];

        discoveryLockWaitForWorkerLock($workerPid, $process);

        $waitingOnAddress = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'transactionid' and not granted",
            [$workerPid],
        ) > 0;
        $advisoryHeld = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'advisory' and granted",
            [$workerPid],
        );

        expect($waitingOnAddress)->toBeTrue()
            ->and($advisoryHeld)->toBe(0);

        $connection->rollBack();

        $process->wait();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('DONE');

        $fresh = Institution::query()->whereKey($institution->getKey())->sole();
        expect($fresh->getAttribute('name'))->toBe('Institution Lock Applied')
            ->and($fresh->primaryAddress()?->getAttribute('line1'))->toBe('Institution lock applied address');
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $process->stop();
    }
});

it('locks the person primary address before the generation lock on contribution apply', function (): void {
    $person = Person::factory()->create(['name' => 'Person Lock Origin', 'status' => 'verified']);
    $address = syncPrimaryAddressForTest($person, ['line1' => 'Person lock origin address']);
    $connection = DB::connection();
    $database = (string) $connection->getDatabaseName();

    $worker = discoveryLockWorker(<<<'PHP_WRAP'
    $person = App\Features\Persons\Models\Person::query()->whereKey($argv[2])->sole();
    app(App\Features\Persons\Actions\ApplyPersonContributionAction::class)->handle($person, [
        'name' => 'Person Lock Applied',
        'address' => ['line1' => 'Person lock applied address'],
    ]);
    echo 'DONE'.PHP_EOL;
    PHP_WRAP);

    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', $database,
        (string) $person->getKey(),
    ], base_path(), [
        'APP_ENV' => 'testing',
        'ADDRESSING_SPATIAL_POSTGIS' => 'true',
        'ILMU360_TEST_SUITE' => '1',
    ]);

    $connection->beginTransaction();

    try {
        $connection->statement('select id from addresses where id = ? for update', [(string) $address->getKey()]);

        $process->start();
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'READY '));

        $output = $process->getIncrementalOutput();
        expect($output)->toMatch('/READY (\d+)/');

        preg_match('/READY (\d+)/', $output, $matches);
        $workerPid = (int) $matches[1];

        discoveryLockWaitForWorkerLock($workerPid, $process);

        $waitingOnAddress = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'transactionid' and not granted",
            [$workerPid],
        ) > 0;
        $advisoryHeld = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'advisory' and granted",
            [$workerPid],
        );

        expect($waitingOnAddress)->toBeTrue()
            ->and($advisoryHeld)->toBe(0);

        $connection->rollBack();

        $process->wait();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('DONE');

        $fresh = Person::query()->whereKey($person->getKey())->sole();
        expect($fresh->getAttribute('name'))->toBe('Person Lock Applied')
            ->and($fresh->primaryAddress()?->getAttribute('line1'))->toBe('Person lock applied address');
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $process->stop();
    }
});

it('locks reference authors before the generation lock on contribution apply', function (): void {
    $person = Person::factory()->create(['status' => 'verified']);
    $reference = Reference::factory()->create(['title' => 'Reference Lock Origin']);
    $connection = DB::connection();
    $database = (string) $connection->getDatabaseName();

    $worker = discoveryLockWorker(<<<'PHP_WRAP'
    $reference = App\Features\References\Models\Reference::query()->withoutOwnerScope()->whereKey($argv[2])->sole();
    app(App\Features\References\Actions\ApplyReferenceContributionAction::class)->handle($reference, [
        'title' => 'Reference Lock Applied',
        'author_ids' => [$argv[3]],
    ]);
    echo 'DONE'.PHP_EOL;
    PHP_WRAP);

    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', $database,
        (string) $reference->getKey(), (string) $person->getKey(),
    ], base_path(), [
        'APP_ENV' => 'testing',
        'ADDRESSING_SPATIAL_POSTGIS' => 'true',
        'ILMU360_TEST_SUITE' => '1',
    ]);

    $connection->beginTransaction();

    try {
        $connection->statement('select id from persons where id = ? for update', [(string) $person->getKey()]);

        $process->start();
        $process->waitUntil(static fn (string $type, string $buffer): bool => str_contains($buffer, 'READY '));

        $output = $process->getIncrementalOutput();
        expect($output)->toMatch('/READY (\d+)/');

        preg_match('/READY (\d+)/', $output, $matches);
        $workerPid = (int) $matches[1];

        discoveryLockWaitForWorkerLock($workerPid, $process);

        $waitingOnPerson = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'transactionid' and not granted",
            [$workerPid],
        ) > 0;
        $advisoryHeld = (int) $connection->scalar(
            "select count(*) from pg_locks where pid = ? and locktype = 'advisory' and granted",
            [$workerPid],
        );

        expect($waitingOnPerson)->toBeTrue()
            ->and($advisoryHeld)->toBe(0);

        $connection->rollBack();

        $process->wait();

        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and($process->getOutput())->toContain('DONE')
            ->and(Reference::query()->withoutOwnerScope()->whereKey($reference->getKey())->sole()->getAttribute('title'))->toBe('Reference Lock Applied')
            ->and(Reference::query()->withoutOwnerScope()->whereKey($reference->getKey())->sole()->contributorsForRole('author')->count())->toBe(1);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $process->stop();
    }
});

it('locks a changed default venue before acquiring the discovery generation lock', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    $oldVenue = Venue::factory()->create();
    $newVenue = Venue::factory()->create();
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now()->subDay(),
        'default_venue_id' => $oldVenue->getKey(),
    ]);

    $connection = $event->getConnection();
    expect($connection->transactionLevel())->toBe(0);
    $cache = app(DiscoveryCache::class);
    $key = (string) config('discovery.cache.versions.events_schedule');
    $previous = $cache->version($key);
    $connection->flushQueryLog();
    $connection->enableQueryLog();

    try {
        $event->update(['default_venue_id' => $newVenue->getKey()]);
        $queries = collect($connection->getQueryLog())->pluck('query');
    } finally {
        $connection->disableQueryLog();
        $connection->flushQueryLog();
    }

    $venueLock = $queries->search(static fn (string $sql): bool => str_contains($sql, 'from "venues"') && str_contains($sql, 'for update'));
    $generationLock = $queries->search(static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock'));

    expect($venueLock)->not->toBeFalse()
        ->and($generationLock)->not->toBeFalse()
        ->and($venueLock)->toBeLessThan($generationLock)
        ->and($connection->transactionLevel())->toBe(0)
        ->and($cache->version($key))->not->toBe($previous);
});

it('revalidates cached search selection after a second connection commits a matching change', function (bool $startsMatching): void {
    config()->set('discovery.cache.generation_store', 'database');
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.enabled', true);
    $reference = Reference::factory()->create([
        'title' => $startsMatching ? 'Fence Probe Match' : 'Fence Probe Other',
        'status' => 'verified',
        'published_at' => now(),
    ]);
    $base = Reference::query()->active();
    $query = (clone $base)->where('references.title', 'Fence Probe Match')->orderBy('references.id');
    $paginate = fn () => DirectoryPageQuery::paginateSearch($query, $base, 1, 1, ['path' => '/', 'query' => []], 'rujukan', 'Fence Probe Match');

    expect($paginate()->total())->toBe($startsMatching ? 1 : 0);
    $connection = DB::connection();
    expect($connection->transactionLevel())->toBe(0);
    $worker = discoveryLockWorker(<<<'PHP_WRAP'
    $reference = App\Features\References\Models\Reference::query()->withoutOwnerScope()->whereKey($argv[2])->sole();
    $reference->update(['title' => $argv[3]]);
    echo 'DONE'.PHP_EOL;
    PHP_WRAP);
    $process = new Process([
        PHP_BINARY, '-r', $worker, '--', (string) $connection->getDatabaseName(),
        (string) $reference->getKey(), $startsMatching ? 'Fence Probe Other' : 'Fence Probe Match',
    ], base_path(), [
        'APP_ENV' => 'testing',
        'ADDRESSING_SPATIAL_POSTGIS' => 'true',
        'ILMU360_TEST_SUITE' => '1',
    ]);
    $fired = false;

    Events::listen(CacheHit::class, static function (CacheHit $hit) use ($process, &$fired): void {
        if ($fired || ! str_starts_with($hit->key, 'discovery:directory:search-page:rujukan:')) {
            return;
        }

        $fired = true;
        $process->mustRun();
    });

    try {
        $result = $paginate();

        expect($fired)->toBeTrue()
            ->and($process->getOutput())->toContain('DONE')
            ->and($result->total())->toBe($startsMatching ? 0 : 1)
            ->and($result->count())->toBe($startsMatching ? 0 : 1);

        if (! $startsMatching) {
            expect($result->items()[0]->getKey())->toBe($reference->getKey());
        }
    } finally {
        $process->stop();
    }
})->with([true, false]);

it('commits venue search invalidation in the same native transaction as the changed venue', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    $venue = Venue::factory()->create(['name' => 'Venue Fence Original', 'status' => 'verified', 'visibility' => 'public']);
    $cache = app(DiscoveryCache::class);
    $key = (string) config('discovery.cache.versions.venues_search');
    $before = $cache->version($key);
    $connection = $venue->getConnection();
    expect($connection->transactionLevel())->toBe(0);
    $seen = false;

    Events::listen(Illuminate\Database\Events\TransactionCommitting::class, static function (Illuminate\Database\Events\TransactionCommitting $committing) use ($connection, $cache, $key, $before, &$seen): void {
        if ($committing->connection === $connection && $connection->transactionLevel() === 1) {
            $seen = $seen || $cache->version($key) !== $before;
        }
    });

    expect($venue->update(['name' => 'Venue Fence Changed']))->toBeTrue()
        ->and($seen)->toBeTrue()
        ->and($connection->transactionLevel())->toBe(0)
        ->and($cache->version($key))->not->toBe($before);
});

it('commits author-dependent reference search invalidation in the same native transaction as the changed person', function (): void {
    config()->set('discovery.cache.generation_store', 'database');
    $person = Person::factory()->create(['name' => 'Author Fence Original', 'status' => 'verified']);
    $cache = app(DiscoveryCache::class);
    $key = (string) config('discovery.cache.versions.references_search');
    $before = $cache->version($key);
    $connection = $person->getConnection();
    expect($connection->transactionLevel())->toBe(0);
    $seen = false;

    Events::listen(Illuminate\Database\Events\TransactionCommitting::class, static function (Illuminate\Database\Events\TransactionCommitting $committing) use ($connection, $cache, $key, $before, &$seen): void {
        if ($committing->connection === $connection && $connection->transactionLevel() === 1) {
            $seen = $seen || $cache->version($key) !== $before;
        }
    });

    expect($person->update(['name' => 'Author Fence Changed']))->toBeTrue()
        ->and($seen)->toBeTrue()
        ->and($connection->transactionLevel())->toBe(0)
        ->and($cache->version($key))->not->toBe($before);
});
