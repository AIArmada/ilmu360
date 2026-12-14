<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Institutions\Actions\SyncInstitutionNamesAction;
use App\Features\Institutions\Models\Institution;
use App\Features\Persons\Actions\ChangePersonStatusAction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || count($argv) !== 5
    || ! chdir($argv[1])
    || ! ctype_digit($argv[2])
    || ! ctype_digit($argv[3])) {
    throw new RuntimeException('Disposable benchmark runner required.');
}
$id = (int) $argv[2];
$rounds = (int) $argv[3];
$barrier = $argv[4];
if ($id < 1 || $id > 8 || $rounds < 1 || $rounds > 10) {
    throw new RuntimeException('Invalid worker bounds.');
}

require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || DB::scalar('select current_database()') !== 'ilmu360_discovery_benchmark'
    || intdiv((int) DB::scalar('show server_version_num'), 10000) !== 19) {
    throw new RuntimeException('Disposable PostgreSQL 19 connection required.');
}
DB::statement("SET lock_timeout = '10s'");
DB::statement("SET statement_timeout = '20s'");
$person = DB::table('persons')->where('slug', 'benchmark-person-'.$id)->first(['id', 'status']);
$institution = Institution::query()->where('slug', 'benchmark-institution-'.$id)->firstOrFail();
if ($person === null || $person->status !== 'verified' || $institution->names()->exists()) {
    throw new RuntimeException('Expected verified synthetic person and empty institution aliases.');
}

$locks = [];
DB::listen(static function (QueryExecuted $query) use (&$locks): void {
    if (str_contains($query->sql, 'pg_advisory_xact_lock') && str_contains($query->sql, 'ilmu360.discovery.generations')) {
        $locks[] = $query->time;
    }
});
touch($barrier.'.ready.'.$id);
$deadline = microtime(true) + 60;
while (! is_file($barrier)) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Worker synchronization timeout.');
    }
    usleep(10000);
}

$samples = [];
$started = hrtime(true);
OwnerContext::withOwner(null, function () use ($person, $institution, $rounds, $id, &$samples, &$locks): void {
    $status = app(ChangePersonStatusAction::class);
    $names = app(SyncInstitutionNamesAction::class);
    for ($round = 0; $round < $rounds; $round++) {
        $locks = [];
        $begin = hrtime(true);
        try {
            $status->handle((string) $person->id, 'rejected');
            if (DB::table('persons')->where('id', $person->id)->value('status') !== 'rejected') {
                throw new RuntimeException('Rejected status did not commit.');
            }
        } finally {
            $status->handle((string) $person->id, 'verified');
        }
        if (DB::table('persons')->where('id', $person->id)->value('status') !== 'verified' || $locks === []) {
            throw new RuntimeException('Person state restoration or generation lock observation failed.');
        }
        $samples[] = ['kind' => 'person', 'ms' => (hrtime(true) - $begin) / 1000000, 'lock_query_ms' => $locks];
        $locks = [];
        $begin = hrtime(true);
        $alias = 'Contention fixture '.$id.' '.$round;
        try {
            $names->handle($institution, [['full_name' => $alias]]);
            if (! $institution->names()->where('full_name', $alias)->exists()) {
                throw new RuntimeException('Institution alias did not commit.');
            }
        } finally {
            $names->handle($institution, []);
        }
        if ($institution->names()->exists() || $locks === []) {
            throw new RuntimeException('Institution state restoration or generation lock observation failed.');
        }
        $samples[] = ['kind' => 'institution', 'ms' => (hrtime(true) - $begin) / 1000000, 'lock_query_ms' => $locks];
    }
});
echo json_encode(['worker' => $id, 'committed_writes' => $rounds * 4, 'elapsed_ms' => (hrtime(true) - $started) / 1000000, 'samples' => $samples], JSON_THROW_ON_ERROR).PHP_EOL;
