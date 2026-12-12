<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Persons\Actions\ChangePersonStatusAction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('APP_URL') !== 'http://127.0.0.1:8099'
    || count($argv) !== 2
    || ! chdir($argv[1])) {
    throw new RuntimeException('Disposable discovery benchmark runner required.');
}

require getcwd().'/vendor/autoload.php';

$app = require getcwd().'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'ilmu360_discovery_benchmark'
    || DB::scalar('select current_database()') !== 'ilmu360_discovery_benchmark'
    || intdiv((int) DB::scalar('show server_version_num'), 10000) !== 19) {
    throw new RuntimeException('Disposable PostgreSQL 19 connection required.');
}

$person = DB::table('persons')->where('slug', 'benchmark-person-1')->first(['id', 'status']);

if ($person === null || $person->status !== 'verified') {
    throw new RuntimeException('Verified synthetic author fixture required.');
}

$id = (string) $person->id;
$started = hrtime(true);

OwnerContext::withOwner(null, function () use ($id): void {
    $action = app(ChangePersonStatusAction::class);

    try {
        $action->handle($id, 'rejected');

        if (DB::table('persons')->where('id', $id)->value('status') !== 'rejected') {
            throw new RuntimeException('Synthetic status transition was not committed.');
        }
    } finally {
        $action->handle($id, 'verified');
    }

    if (DB::table('persons')->where('id', $id)->value('status') !== 'verified') {
        throw new RuntimeException('Synthetic author eligibility was not restored.');
    }
});

echo json_encode(['committed_writes' => 2, 'action_ms' => (hrtime(true) - $started) / 1_000_000], JSON_THROW_ON_ERROR).PHP_EOL;
