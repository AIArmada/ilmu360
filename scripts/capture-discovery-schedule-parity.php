<?php

declare(strict_types=1);

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Services\PublicScheduleDiscoveryService;
use App\Features\Events\Support\EventListingFilterState;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || count($argv) !== 7) {
    fwrite(STDERR, "Semantic comparison requires the disposable discovery benchmark runner.\n");
    exit(1);
}

[$script, $checkout, $revision, $fixture, $scenarios, $output] = $argv;

if (preg_match('/^[0-9a-f]{40}$/D', $revision) !== 1 || ! chdir($checkout)) {
    exit(1);
}

require $checkout.'/vendor/autoload.php';

$app = require $checkout.'/bootstrap/app.php';
$app->instance('request', Request::create('http://127.0.0.1:8099/majlis', 'GET'));
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'ilmu360_discovery_benchmark') {
    exit(1);
}

$connection = $app['db']->connection();
if ($connection->scalar('select current_database()') !== 'ilmu360_discovery_benchmark'
    || intdiv((int) $connection->scalar("select current_setting('server_version_num')"), 10000) !== 19) {
    exit(1);
}

$fixtureData = json_decode((string) file_get_contents($fixture), true, 512, JSON_THROW_ON_ERROR);
$clock = (string) $fixtureData['reference_clock'];
if (preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})$/D', $clock) !== 1) {
    exit(1);
}

Carbon::setTestNow(Carbon::parse($clock));
CarbonImmutable::setTestNow(CarbonImmutable::parse($clock));
config()->set('discovery.cache.enabled', false);
OwnerContext::setForRequest(null);
$connection->statement("SET statement_timeout = '60s'");

$report = ['revision' => $revision, 'reference_clock' => $clock, 'cases' => [], 'errors' => []];

foreach (file($scenarios, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    [$scenario, $path] = explode("\t", $line, 2);
    if (! str_starts_with($scenario, 'majlis-')) {
        continue;
    }
    if (parse_url($path, PHP_URL_PATH) !== '/majlis') {
        throw new RuntimeException('Unexpected schedule scenario path.');
    }

    try {
        $request = Request::create('http://127.0.0.1:8099'.$path, 'GET');
        $app->instance('request', $request);
        $state = EventListingFilterState::fromUrl($request->query());
        $page = max(1, (int) $request->query('page', 1));
        Paginator::currentPageResolver(static fn (): int => $page);
        $filters = [
            'time_scope' => $state['time_scope'],
            'search_include_institutions' => false,
            'search_include_persons' => false,
            'search_include_references' => false,
        ];

        if ($state['event_format'] !== []) {
            $filters['event_format'] = $state['event_format'];
        }

        $result = app(PublicScheduleDiscoveryService::class)->search(
            query: $state['search'],
            filters: $filters,
            perPage: 12,
            sort: $state['sort'],
            latitude: $state['lat'] === null ? null : (float) $state['lat'],
            longitude: $state['lng'] === null ? null : (float) $state['lng'],
            radiusKm: (int) $state['radius_km'],
        );

        $rows = [];
        foreach ($result->items() as $leaf) {
            $rows[] = [
                'event_id' => $leaf->eventId(),
                'occurrence_id' => $leaf->id(),
                'title' => $leaf->title(),
                'starts_at' => $leaf->startsAt()?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'ends_at' => $leaf->endsAt()?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'session_ids' => $leaf->sessionIds(),
            ];
        }

        $report['cases'][$scenario] = [
            'page' => $result->currentPage(),
            'per_page' => $result->perPage(),
            'total' => $result->total(),
            'rows' => $rows,
        ];
    } catch (Throwable $exception) {
        $report['errors'][$scenario] = $exception->getMessage();
    }

    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
}

exit($report['errors'] === [] && $report['cases'] !== [] ? 0 : 1);
