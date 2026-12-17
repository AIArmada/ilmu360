<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/discovery-plan-query-shapes.php';

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || getenv('APP_URL') !== 'http://127.0.0.1:8099'
    || count($argv) !== 5) {
    fwrite(STDERR, "This diagnostic requires a disposable discovery benchmark runner.\n");
    exit(1);
}

[$script, $checkout, $scenario, $path, $output] = $argv;

if (preg_match('/^[a-z0-9-]+$/D', $scenario) !== 1
    || ! in_array(parse_url($path, PHP_URL_PATH), ['/', '/majlis', '/institusi', '/penceramah', '/rujukan', '/tempat'], true)
    || ! str_starts_with($path, '/')
    || str_starts_with($path, '//')
    || ! chdir($checkout)) {
    exit(1);
}

require $checkout.'/vendor/autoload.php';

$app = require $checkout.'/bootstrap/app.php';
$request = Request::create('http://127.0.0.1:8099'.$path, 'GET');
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

$isDomainSelect = isDiscoveryDomainSelect(...);
$attempted = [];
$capturing = true;
$connection->beforeExecuting(static function (string $sql, array $bindings) use ($isDomainSelect, &$attempted, &$capturing, $output): void {
    if (! $capturing || ! $isDomainSelect($sql)) {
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
$capturing = false;
$queries = $connection->getQueryLog();
$connection->disableQueryLog();
$kernel->terminate($request, $response);

$selects = array_values(array_filter($queries, static fn (array $query): bool => $isDomainSelect($query['query'])));
$requireFuzzyPlan = getenv('DISCOVERY_REQUIRE_FUZZY_PLAN') === 'true' && str_ends_with($scenario, '-typo');
$isFuzzy = static fn (array $query): bool => str_contains(strtolower($query['query']), 'strict_word_similarity(');
$fuzzyCount = count(array_filter($selects, $isFuzzy));
$requireSchedulePlan = getenv('DISCOVERY_REQUIRE_SCHEDULE_PLAN') === 'true';
$isScheduleSelection = static fn (array $query): bool => isDiscoveryScheduleSelection($query['query']);
$scheduleCount = count(array_filter($selects, $isScheduleSelection));
usort($selects, static fn (array $a, array $b): int => ($requireSchedulePlan ? (int) $isScheduleSelection($b) <=> (int) $isScheduleSelection($a) : 0) ?: ($requireFuzzyPlan ? (int) $isFuzzy($b) <=> (int) $isFuzzy($a) : 0) ?: ($b['time'] <=> $a['time']));

$querySummary = summarizeDiscoveryQueryShapes($queries, $attempted);
$queryShapes = $querySummary['shapes'];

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
    'fuzzy_query_count' => $fuzzyCount,
    'fuzzy_plan_required' => $requireFuzzyPlan,
    'schedule_selection_count' => $scheduleCount,
    'schedule_plan_required' => $requireSchedulePlan,
    'selection_policy' => $requireSchedulePlan ? 'prioritize actual schedule selection SELECT statements, then slowest distinct domain SELECT statements' : ($requireFuzzyPlan ? 'prioritize actual fuzzy ranking SELECT statements, then slowest distinct domain SELECT statements' : 'three slowest distinct domain SELECT statements observed during the actual guest request'),
    'plans' => [],
];
$seen = [];
$failed = $response->getStatusCode() !== 200 || $selects === [] || ($requireFuzzyPlan && $fuzzyCount === 0) || ($requireSchedulePlan && $scheduleCount === 0);
$report['uncompleted_queries'] = [];

foreach ($querySummary['uncompleted'] as $sql => $completed) {
    $attempt = $attempted[$sql];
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

    if ($requireSchedulePlan && $isScheduleSelection($query) && ! isset($report['schedule_aggregate_experiment'])) {
        $alternative = discoveryScheduleAggregateExperimentSql($sql);
        $experiment = ['status' => 'unsupported_shape'];

        if ($alternative !== null) {
            $experiment = ['status' => 'error', 'alternative_sql' => $alternative, 'plans' => []];

            try {
                $connection->beginTransaction();
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $connection->statement("SET LOCAL statement_timeout = '5s'");
                $experiment['work_mem'] = $connection->scalar("select current_setting('work_mem')");
                $originalRows = $connection->select($sql, $query['bindings']);
                $alternativeRows = $connection->select($alternative, $query['bindings']);
                $experiment['row_parity'] = json_encode($originalRows, JSON_THROW_ON_ERROR) === json_encode($alternativeRows, JSON_THROW_ON_ERROR);

                if ($experiment['row_parity']) {
                    foreach (['window', 'aggregate', 'aggregate', 'window'] as $variant) {
                        $statement = $variant === 'window' ? $sql : $alternative;
                        $plan = $connection->select('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$statement, $query['bindings']);
                        $experiment['plans'][] = [
                            'variant' => $variant,
                            'plan' => json_decode((string) array_values((array) $plan[0])[0], true, 512, JSON_THROW_ON_ERROR),
                        ];
                    }

                    $experiment['status'] = 'measured';
                } else {
                    $experiment['status'] = 'row_mismatch';
                }
            } catch (Throwable $exception) {
                $experiment['error'] = $exception->getMessage();
            } finally {
                if ($connection->transactionLevel() > 0) {
                    $connection->rollBack();
                }
            }
        }

        $report['schedule_aggregate_experiment'] = $experiment;
    }

    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    if (count($report['plans']) >= 3) {
        break;
    }
}

file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
exit($failed ? 1 : 0);
