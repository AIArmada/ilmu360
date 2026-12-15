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
usort($selects, static fn (array $a, array $b): int => ($requireFuzzyPlan ? (int) $isFuzzy($b) <=> (int) $isFuzzy($a) : 0) ?: ($b['time'] <=> $a['time']));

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
    'selection_policy' => $requireFuzzyPlan ? 'prioritize actual fuzzy ranking SELECT statements, then slowest distinct domain SELECT statements' : 'three slowest distinct domain SELECT statements observed during the actual guest request',
    'plans' => [],
];
$seen = [];
$failed = $response->getStatusCode() !== 200 || $selects === [] || ($requireFuzzyPlan && $fuzzyCount === 0);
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
    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    if (count($report['plans']) >= 3) {
        break;
    }
}

if (getenv('TIER') === 'growth'
    && getenv('DISCOVERY_REQUIRE_FUZZY_PLAN') === 'true'
    && $scenario === 'majlis-nearby') {
    $schedule = null;
    foreach ($selects as $select) {
        if (str_contains($select['query'], 'from "event_occurrences" as "occ"')
            && str_contains($select['query'], 'count(*) over () as matching_total')) {
            $schedule = $select;
            break;
        }
    }

    if ($schedule !== null) {
        $sql = $schedule['query'];
        $effectiveOwner = effectiveOwnerDistanceExperiment($sql, $schedule['bindings']);
        $variants = ['native' => [$sql, []]];
        if ($effectiveOwner !== null) {
            $variants['effective_owner_parameters'] = [$effectiveOwner[0], [], $effectiveOwner[1]];
        }

        $experiment = $effectiveOwner === null
            ? ['effective_owner_parameters' => ['status' => 'unsupported_sql_shape', 'matches_native' => false, 'runs_ms' => [], 'error' => 'The captured SQL did not match the effective-owner transformation.']]
            : [];
        $expected = null;

        foreach ($variants as $name => $variant) {
            [$variantSql, $settings] = $variant;
            $variantBindings = $variant[2] ?? $schedule['bindings'];
            $trial = ['status' => 'running', 'settings' => $settings, 'matches_native' => false, 'runs_ms' => []];

            try {
                $connection->beginTransaction();
                $connection->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
                $connection->statement("SET LOCAL statement_timeout = '8s'");
                foreach ($settings as $setting => $value) {
                    $connection->select('select set_config(?, ?, true)', [$setting, $value]);
                }

                $rows = $connection->select($variantSql, $variantBindings);
                $identity = hash('sha256', json_encode($rows, JSON_THROW_ON_ERROR));
                if ($name === 'native') {
                    $expected = $identity;
                }
                $trial['matches_native'] = $expected !== null && $identity === $expected;
                $trial['row_count'] = count($rows);
                $trial['status'] = $trial['matches_native'] ? 'matched' : 'different_rows';

                if ($trial['matches_native']) {
                    for ($iteration = 0; $iteration < 3; $iteration++) {
                        $started = hrtime(true);
                        $plan = $connection->select('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) '.$variantSql, $variantBindings);
                        $trial['runs_ms'][] = (hrtime(true) - $started) / 1_000_000;
                        $trial['plan'] = json_decode((string) array_values((array) $plan[0])[0], true, 512, JSON_THROW_ON_ERROR);
                    }
                }
            } catch (Throwable $exception) {
                $trial['status'] = str_contains($exception->getMessage(), 'statement timeout') ? 'timed_out' : 'failed';
                $trial['error'] = $exception->getMessage();
            } finally {
                if ($connection->transactionLevel() > 0) {
                    $connection->rollBack();
                }
            }

            $experiment[$name] = $trial;
            file_put_contents($output.'.planner-experiment.json', json_encode([
                'scenario' => $scenario,
                'revision' => trim((string) shell_exec('git rev-parse HEAD')),
                'trials' => $experiment,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
        }
    } else {
        file_put_contents($output.'.planner-experiment.json', json_encode([
            'scenario' => $scenario,
            'revision' => trim((string) shell_exec('git rev-parse HEAD')),
            'trials' => [
                'native' => ['status' => 'missing_schedule_query', 'matches_native' => false, 'runs_ms' => [], 'error' => 'No completed windowed schedule SELECT was captured.'],
                'effective_owner_parameters' => ['status' => 'not_run', 'matches_native' => false, 'runs_ms' => [], 'error' => 'Native schedule SELECT unavailable.'],
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
    }
}

file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)."\n");
exit($failed ? 1 : 0);
