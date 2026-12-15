<?php

declare(strict_types=1);

use AIArmada\Addressing\Support\AddressingTableResolver;
use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\EntryPoints\Livewire\Pages\Index;
use App\Features\Institutions\Models\Institution;
use App\Features\Places\Models\Venue;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;

if (getenv('GITHUB_ACTIONS') !== 'true'
    || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'ilmu360_discovery_benchmark'
    || getenv('DB_HOST') !== '127.0.0.1'
    || count($argv) !== 6) {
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

$report = ['revision' => $revision, 'reference_clock' => $clock, 'cases' => [], 'errors' => [], 'nearby_native_distance_verified' => false];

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
        $page = max(1, (int) $request->query('page', 1));
        Paginator::currentPageResolver(static fn (): int => $page);

        $component = app(Index::class);
        foreach ($request->query() as $key => $value) {
            if ($key === 'page') {
                continue;
            }

            if (! in_array($key, ['search', 'event_format', 'filters_panel', 'lat', 'lng', 'radius_km', 'sort'], true)
                || ! is_string($value)) {
                throw new RuntimeException('Unsupported schedule scenario query parameter: '.$key);
            }

            $component->{$key} = $key === 'radius_km' ? (int) $value : $value;
        }

        $component->mount();
        $result = $component->scheduleItems();

        $rows = [];
        $previousDistance = null;
        foreach ($result->items() as $leaf) {
            $event = $leaf->event();
            $occurrenceVenue = $connection->table((string) config('events.database.tables.event_locations', 'event_locations'))
                ->where('event_id', $leaf->eventId())
                ->where('event_occurrence_id', $leaf->id())
                ->whereNull('event_session_id')
                ->where('visibility', 'public')
                ->where('status', 'active')
                ->whereNotNull('venue_id')
                ->orderByRaw("case when location_role = 'primary' then 0 else 1 end")
                ->orderBy('sort_order')->orderBy('created_at')->orderBy('id')->value('venue_id');
            $venueId = $occurrenceVenue ?? $event->default_venue_id ?? $event->primaryLocationVenueId();
            if (method_exists($leaf, 'effectiveVenueId') && $leaf->effectiveVenueId() !== $venueId) {
                throw new RuntimeException('Rendered schedule location disagrees with canonical effective venue.');
            }
            $distance = null;

            if ($scenario === 'majlis-nearby') {
                $ownerId = $venueId ?? $event->institution_id;
                $ownerType = $venueId === null ? (new Institution)->getMorphClass() : (new Venue)->getMorphClass();
                if ($ownerId === null || ($venueId !== null && ! Venue::query()->whereKey($venueId)->exists())) {
                    throw new RuntimeException('Nearby schedule has no existing effective location owner.');
                }

                $addresses = AddressingTableResolver::resolve('addresses');
                $addressables = AddressingTableResolver::resolve('addressables');
                $distance = $connection->table($addressables.' as owner')
                    ->join($addresses.' as address', 'address.id', '=', 'owner.address_id')
                    ->where('owner.addressable_id', $ownerId)
                    ->where('owner.addressable_type', $ownerType)
                    ->where('owner.is_primary', true)
                    ->whereNotNull('address.location')
                    ->selectRaw('min(ST_Distance(address.location, ST_SetSRID(ST_MakePoint(?, ?), 4326)::geography, false)) / 1000.0 as distance', [
                        (float) $request->query('lng'), (float) $request->query('lat'),
                    ])->first()?->distance;

                if (! is_numeric($distance) || (float) $distance > (float) $request->query('radius_km') + 0.000001
                    || ($previousDistance !== null && (float) $distance + 0.000001 < $previousDistance)) {
                    throw new RuntimeException('Nearby schedule violates effective-owner radius or distance order.');
                }

                $distance = (float) $distance;
                $previousDistance = $distance;

                if (property_exists($leaf, 'distanceKm')) {
                    if (! is_numeric($leaf->distanceKm) || abs($leaf->distanceKm - $distance) > 0.000001) {
                        throw new RuntimeException('Native nearby distance differs from independent owner-distance proof.');
                    }

                    $report['nearby_native_distance_verified'] = true;
                }
            }

            $rows[] = [
                'event_id' => $leaf->eventId(),
                'occurrence_id' => $leaf->id(),
                'title' => $leaf->title(),
                'starts_at' => $leaf->startsAt()?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'ends_at' => $leaf->endsAt()?->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'session_ids' => $leaf->sessionIds(),
                'effective_venue_id' => $venueId === null ? null : (string) $venueId,
                'effective_distance_km' => $distance === null ? null : round($distance, 6),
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
