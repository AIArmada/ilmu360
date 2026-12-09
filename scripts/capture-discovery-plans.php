<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('APP_URL') !== 'http://127.0.0.1:8099'
    || count($argv) !== 4) {
    fwrite(STDERR, "This diagnostic requires a disposable discovery benchmark runner.\n");
    exit(1);
}

[$script, $checkout, $scenario, $output] = $argv;

$scenarios = [
    'majlis-browse' => '/majlis',
    'institusi-browse' => '/institusi',
    'penceramah-browse' => '/penceramah',
    'rujukan-browse' => '/rujukan',
    'tempat-browse' => '/tempat',
    'majlis-search' => '/majlis?search=kuliah%20maghrib',
    'institusi-search' => '/institusi?search=masjid%20seksyen%207',
    'penceramah-search' => '/penceramah?search=ust%20azhar',
    'rujukan-search' => '/rujukan?search=Riyadhus%20Salihin',
    'tempat-search' => '/tempat?search=masjid',
    'majlis-typo' => '/majlis?search=magrib',
    'majlis-arabic' => '/majlis?search='.rawurlencode('تفسير'),
    'majlis-jawi' => '/majlis?search='.rawurlencode('مجليس علمو'),
    'majlis-page-2' => '/majlis?page=2',
];

if (! isset($scenarios[$scenario]) || ! chdir($checkout)) {
    exit(1);
}

require $checkout.'/vendor/autoload.php';

$app = require $checkout.'/bootstrap/app.php';
$request = Request::create('http://127.0.0.1:8099'.$scenarios[$scenario], 'GET');
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if ($app['config']->get('database.default') !== 'pgsql'
    || $app['config']->get('database.connections.pgsql.host') !== '127.0.0.1'
    || $app['config']->get('database.connections.pgsql.database') !== 'ilmu360_discovery_benchmark') {
    exit(1);
}

$connection = $app['db']->connection();
$identity = $connection->selectOne('SELECT current_database() AS name, current_setting(\'server_version_num\')::integer AS version');
if ($identity->name !== 'ilmu360_discovery_benchmark' || intdiv((int) $identity->version, 10000) !== 19) {
    exit(1);
}

$isDomainSelect = static fn (string $sql): bool => preg_match('/^\s*(select|with)\b/i', $sql) === 1
    && preg_match('/\b(events|event_occurrences|event_sessions|institutions|persons|references|venues|addresses|event_references|event_involvements)\b/i', $sql) === 1;
$attempted = [];
$connection->beforeExecuting(static function (string $sql, array $bindings) use ($isDomainSelect, &$attempted, $output): void {
    if (! $isDomainSelect($sql)) {
        return;
    }

    $attempted[$sql] ??= ['calls' => 0, 'bindings' => []];
    $attempted[$sql]['calls']++;
    $attempted[$sql]['bindings'] = $bindings;
    file_put_contents($output.'.attempts.jsonl', json_encode([
        'sql' => $sql,
        'binding_count' => count($bindings),
        'attempted_at' => microtime(true),
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n", FILE_APPEND);
});

$connection->statement("SET statement_timeout = '30s'");
$connection->enableQueryLog();
$started = hrtime(true);
$response = $kernel->handle($request);
$elapsed = (hrtime(true) - $started) / 1_000_000;
$queries = $connection->getQueryLog();
$connection->disableQueryLog();
$kernel->terminate($request, $response);

$selects = array_values(array_filter($queries, static fn (array $query): bool => $isDomainSelect($query['query'])));
usort($selects, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

$queryShapes = [];
foreach ($queries as $query) {
    $shape = $query['query'];
    $queryShapes[$shape] ??= ['sql' => $shape, 'calls' => 0, 'total_ms' => 0.0, 'max_bindings' => 0];
    $queryShapes[$shape]['calls']++;
    $queryShapes[$shape]['total_ms'] += (float) $query['time'];
    $queryShapes[$shape]['max_bindings'] = max($queryShapes[$shape]['max_bindings'], count($query['bindings']));
}
usort($queryShapes, static fn (array $a, array $b): int => $b['calls'] <=> $a['calls'] ?: $b['total_ms'] <=> $a['total_ms']);

$report = [
    'scenario' => $scenario,
    'http_status' => $response->getStatusCode(),
    'elapsed_ms' => $elapsed,
    'query_count' => count($queries),
    'query_time_ms' => array_sum(array_column($queries, 'time')),
    'domain_select_count' => count($selects),
    'distinct_query_shapes' => count($queryShapes),
    'query_shapes' => array_slice($queryShapes, 0, 100),
    'peak_php_bytes' => memory_get_peak_usage(true),
    'selection_policy' => 'three slowest distinct domain SELECT statements observed during the actual guest request',
    'plans' => [],
];
$seen = [];
$failed = $response->getStatusCode() !== 200 || $selects === [];
$report['uncompleted_queries'] = [];

foreach ($attempted as $sql => $attempt) {
    $completed = $queryShapes[$sql]['calls'] ?? 0;
    if ($completed >= $attempt['calls']) {
        continue;
    }

    $failed = true;
    $entry = ['sql' => $sql, 'attempted' => $attempt['calls'], 'completed' => $completed,
        'error' => 'Domain SELECT did not complete; estimated plan only'];
    try {
        $connection->beginTransaction();
        $connection->statement('SET TRANSACTION READ ONLY');
        $connection->statement("SET LOCAL statement_timeout = '5s'");
        $rows = $connection->select('EXPLAIN (FORMAT JSON) '.$sql, $attempt['bindings']);
        $entry['estimated_plan'] = json_decode((string) array_values((array) $rows[0])[0], true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        $entry['explain_error'] = $exception->getMessage();
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
    $report['uncompleted_queries'][] = $entry;
    if (count($report['uncompleted_queries']) >= 3) {
        break;
    }
}

file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");

foreach ($selects as $query) {
    $sql = $query['query'];
    if (isset($seen[$sql])) {
        continue;
    }

    $seen[$sql] = true;
    $entry = ['sql' => $sql, 'observed_ms' => $query['time']];

    try {
        $connection->beginTransaction();
        $connection->statement('SET TRANSACTION READ ONLY');
        $connection->statement("SET LOCAL statement_timeout = '30s'");
        $rows = $connection->select('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$sql, $query['bindings']);
        $entry['plan'] = json_decode((string) array_values((array) $rows[0])[0], true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $exception) {
        $entry['error'] = $exception->getMessage();
        $failed = true;
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    $report['plans'][] = $entry;
    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    if (count($report['plans']) >= 3) {
        break;
    }
}

file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
exit($failed ? 1 : 0);
