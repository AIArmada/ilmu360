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

$report = ['revision' => $revision, 'reference_clock' => $clock, 'cases' => [], 'errors' => [], 'error_types' => [], 'nearby_native_distance_verified' => false, 'nearby_oracle' => null, 'international_nearby_oracle' => null];

function semanticErrorType(Throwable $exception): string
{
    do {
        $code = (string) $exception->getCode();
        if ($code === '57014' || preg_match('/canceling statement due to statement timeout|SQLSTATE\[57014\]/i', $exception->getMessage()) === 1) {
            return 'statement_timeout';
        }
        $exception = $exception->getPrevious();
    } while ($exception instanceof Throwable);

    return 'error';
}

function verifyNearbyFixtureOracle(
    Illuminate\Database\Connection $connection,
    Index $component,
    Request $request,
    string $clock,
    array $rows,
    int $total,
): array {
    $countryId = $component->country_id;
    if (! is_string($countryId) || $countryId === '' || $component->sort !== 'distance'
        || $request->query('search') !== null || $request->query('event_format') !== null
        || ! in_array($component->time_scope, [null, 'upcoming'], true)) {
        throw new RuntimeException('Unexpected nearby oracle scenario contract.');
    }

    $oracleSql = <<<'SQL'
        WITH point AS (
            SELECT ST_SetSRID(ST_MakePoint(?::double precision, ?::double precision), 4326)::geography AS origin,
                ?::double precision AS radius, ?::uuid AS country_id, ?::timestamptz AS clock
        ),
        owner_addresses AS MATERIALIZED (
            SELECT ab.addressable_type, ab.addressable_id,
                min(ST_Distance(a.location, p.origin, false)) FILTER (WHERE a.location IS NOT NULL) AS metres,
                bool_or(a.country_id = p.country_id) AS in_country
            FROM addressables ab JOIN addresses a ON a.id = ab.address_id CROSS JOIN point p
            WHERE ab.is_primary AND ab.addressable_type IN ('venue', 'institution')
            GROUP BY ab.addressable_type, ab.addressable_id
        ),
        event_locations_ranked AS (
            SELECT event_id, venue_id, row_number() OVER (PARTITION BY event_id ORDER BY sort_order, created_at, id) AS position
            FROM event_locations WHERE event_occurrence_id IS NULL AND event_session_id IS NULL AND location_role = 'primary'
                AND status = 'active' AND visibility = 'public'
        ),
        occurrence_locations_ranked AS (
            SELECT event_id, event_occurrence_id, venue_id, row_number() OVER (
                PARTITION BY event_id, event_occurrence_id ORDER BY CASE WHEN location_role = 'primary' THEN 0 ELSE 1 END, sort_order, created_at, id
            ) AS position
            FROM event_locations WHERE event_occurrence_id IS NOT NULL AND event_session_id IS NULL
                AND status = 'active' AND visibility = 'public' AND venue_id IS NOT NULL
        ),
        eligible AS (
            SELECT e.id AS event_id, o.id AS occurrence_id, o.starts_at,
                trim(coalesce(nullif(trim(coalesce(o.title, '')), ''), e.title)) AS title,
                coalesce(ol.venue_id, e.default_venue_id, el.venue_id) AS venue_id, e.institution_id
            FROM events e JOIN event_occurrences o ON o.event_id = e.id CROSS JOIN point p
            LEFT JOIN event_locations_ranked el ON el.event_id = e.id AND el.position = 1
            LEFT JOIN occurrence_locations_ranked ol ON ol.event_id = e.id AND ol.event_occurrence_id = o.id AND ol.position = 1
            WHERE e.status IN ('approved', 'pending', 'cancelled') AND e.visibility = 'public' AND e.published_at IS NOT NULL
                AND o.status IN ('scheduled', 'published', 'live', 'delayed', 'postponed', 'rescheduled', 'cancelled', 'completed')
                AND o.visibility IN ('public', 'unlisted') AND o.starts_at IS NOT NULL
                AND coalesce(o.ends_at, o.starts_at) >= p.clock
                AND coalesce(o.delivery_mode, e.delivery_mode, 'in_person') IN ('in_person', 'hybrid')
        )
        SELECT e.event_id, e.occurrence_id, d.metres / 1000.0 AS distance_km, count(*) OVER () AS matching_total
        FROM eligible e CROSS JOIN point p
        JOIN owner_addresses d ON d.addressable_id = coalesce(e.venue_id, e.institution_id)
            AND d.addressable_type = CASE WHEN e.venue_id IS NULL THEN 'institution' ELSE 'venue' END
        WHERE d.in_country AND d.metres <= p.radius
            AND (e.venue_id IS NULL OR EXISTS (SELECT 1 FROM venues v WHERE v.id = e.venue_id))
        ORDER BY distance_km, e.starts_at, e.title, e.occurrence_id
        LIMIT 24
        SQL;

    $oracle = $connection->select($oracleSql, [
        (float) $request->query('lng'), (float) $request->query('lat'), (float) $request->query('radius_km') * 1000.0,
        $countryId, $clock,
    ]);
    $oracleTotal = (int) ($oracle[0]->matching_total ?? 0);
    if ($oracleTotal <= 12 || $oracleTotal !== $total || count($oracle) !== min(24, $oracleTotal)) {
        throw new RuntimeException('Nearby oracle total differs from native selection.');
    }

    $expected = array_slice($oracle, 0, 12);
    foreach ($expected as $index => $row) {
        $actual = $rows[$index] ?? null;
        if ($actual === null || $actual['event_id'] !== (string) $row->event_id
            || $actual['occurrence_id'] !== (string) $row->occurrence_id
            || abs($actual['effective_distance_km'] - (float) $row->distance_km) > 0.000001) {
            throw new RuntimeException('Nearby oracle first page differs from native selection.');
        }
    }

    Paginator::currentPageResolver(static fn (): int => 2);
    $next = app(Index::class);
    foreach ($request->query() as $key => $value) {
        if ($key !== 'page') {
            $next->{$key} = $key === 'radius_km' ? (int) $value : $value;
        }
    }
    $next->mount();
    $page = $next->scheduleItems();
    $expected = array_slice($oracle, 12);
    if ($page->currentPage() !== 2 || $page->total() !== $oracleTotal || count($page->items()) !== count($expected)) {
        throw new RuntimeException('Nearby oracle second page boundary differs from native selection.');
    }

    foreach ($expected as $index => $row) {
        $leaf = $page->items()[$index];
        if ($leaf->id() !== (string) $row->occurrence_id || $leaf->eventId() !== (string) $row->event_id
            || ! is_numeric($leaf->distanceKm ?? null) || abs($leaf->distanceKm - (float) $row->distance_km) > 0.000001) {
            throw new RuntimeException('Nearby oracle second page differs from native selection.');
        }
    }

    return [
        'verified' => true,
        'total' => $oracleTotal,
        'pages' => 2,
        'verified_rows' => count($oracle),
        'ordered_occurrence_ids' => array_map(static fn (object $row): string => (string) $row->occurrence_id, $oracle),
    ];
}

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
            $parentVenue = $connection->table((string) config('events.database.tables.event_locations', 'event_locations'))
                ->where('event_id', $leaf->eventId())->whereNull('event_occurrence_id')->whereNull('event_session_id')
                ->where('location_role', 'primary')->where('status', 'active')->where('visibility', 'public')
                ->orderBy('sort_order')->orderBy('created_at')->orderBy('id')->value('venue_id');
            $venueId = $occurrenceVenue ?? $event->default_venue_id ?? $parentVenue;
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

        if ($scenario === 'majlis-nearby' && getenv('DISCOVERY_VERIFY_NEARBY_ORACLE') === 'true') {
            $report['nearby_oracle'] = verifyNearbyFixtureOracle($connection, $component, $request, $clock, $rows, $result->total());
        }

        $report['cases'][$scenario] = [
            'page' => $result->currentPage(),
            'per_page' => $result->perPage(),
            'total' => $result->total(),
            'rows' => $rows,
        ];
    } catch (Throwable $exception) {
        $report['errors'][$scenario] = $exception->getMessage();
        $report['error_types'][$scenario] = semanticErrorType($exception);
    }

    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
}

if (getenv('DISCOVERY_VERIFY_NEARBY_ORACLE') === 'true') {
    $connection->beginTransaction();

    try {
        $countryId = $connection->table('countries')->where('iso2', 'SG')->value('id');
        if (! is_string($countryId) || $countryId === '') {
            throw new RuntimeException('Singapore geography is unavailable in the foundational fixture.');
        }

        $moved = $connection->update(<<<'SQL'
            UPDATE addresses a SET country_id = ?, country_code = 'SG', state_id = NULL, city_id = NULL,
                latitude = 1.3521 + (substring(v.slug from 'benchmark-venue-([0-9]+)$')::integer % 100) / 10000.0,
                longitude = 103.8198 + (substring(v.slug from 'benchmark-venue-([0-9]+)$')::integer % 100) / 10000.0
            FROM addressables ab JOIN venues v ON v.id = ab.addressable_id
            WHERE a.id = ab.address_id AND ab.addressable_type = 'venue' AND ab.is_primary
                AND v.slug ~ '^benchmark-venue-[0-9]+$'
                AND substring(v.slug from 'benchmark-venue-([0-9]+)$')::integer % 17 = 0
            SQL, [$countryId]);

        $crossCountry = (int) $connection->scalar(<<<'SQL'
            WITH parent_locations AS (
                SELECT DISTINCT ON (event_id) event_id, venue_id
                FROM event_locations
                WHERE event_occurrence_id IS NULL AND event_session_id IS NULL AND location_role = 'primary'
                AND status = 'active' AND visibility = 'public'
                ORDER BY event_id, sort_order, created_at, id
            ),
            occurrence_locations AS (
                SELECT DISTINCT ON (event_id, event_occurrence_id) event_id, event_occurrence_id, venue_id
                FROM event_locations
                WHERE event_occurrence_id IS NOT NULL AND event_session_id IS NULL AND status = 'active'
                    AND visibility = 'public' AND venue_id IS NOT NULL
                ORDER BY event_id, event_occurrence_id, CASE WHEN location_role = 'primary' THEN 0 ELSE 1 END, sort_order, created_at, id
            )
            SELECT count(*) FROM occurrence_locations ol
            JOIN event_occurrences o ON o.id = ol.event_occurrence_id AND o.event_id = ol.event_id
            JOIN events e ON e.id = o.event_id
            LEFT JOIN parent_locations pl ON pl.event_id = e.id
            JOIN addressables child_ab ON child_ab.addressable_id = ol.venue_id AND child_ab.addressable_type = 'venue' AND child_ab.is_primary
            JOIN addresses child_a ON child_a.id = child_ab.address_id
            JOIN addressables parent_ab ON parent_ab.addressable_id = coalesce(e.default_venue_id, pl.venue_id, e.institution_id)
                AND parent_ab.addressable_type = CASE WHEN coalesce(e.default_venue_id, pl.venue_id) IS NULL THEN 'institution' ELSE 'venue' END
                AND parent_ab.is_primary
            JOIN addresses parent_a ON parent_a.id = parent_ab.address_id
            WHERE child_a.country_code = 'SG' AND parent_a.country_code = 'MY'
                AND e.status = 'approved' AND e.visibility = 'public' AND o.visibility = 'public'
                AND o.status = 'published' AND coalesce(o.ends_at, o.starts_at) >= ?::timestamptz
                AND coalesce(o.delivery_mode, e.delivery_mode, 'in_person') IN ('in_person', 'hybrid')
            SQL, [$clock]);

        if ($moved <= 0 || $crossCountry <= 0) {
            throw new RuntimeException('International overlay did not create eligible cross-country occurrences.');
        }

        $path = '/majlis?'.http_build_query([
            'country_id' => $countryId, 'lat' => '1.3521', 'lng' => '103.8198',
            'radius_km' => 25, 'sort' => 'distance', 'filters_panel' => 'closed',
        ]);
        $request = Request::create('http://127.0.0.1:8099'.$path, 'GET');
        $app->instance('request', $request);
        Paginator::currentPageResolver(static fn (): int => 1);
        $component = app(Index::class);
        foreach ($request->query() as $key => $value) {
            $component->{$key} = $key === 'radius_km' ? (int) $value : $value;
        }
        $component->mount();
        if ($component->country_id !== $countryId) {
            throw new RuntimeException('International overlay country scope did not survive mount.');
        }
        $started = hrtime(true);
        $page = $component->scheduleItems();
        $firstPageMs = (hrtime(true) - $started) / 1_000_000;
        $rows = [];
        foreach ($page->items() as $leaf) {
            $rows[] = ['event_id' => $leaf->eventId(), 'occurrence_id' => $leaf->id(), 'effective_distance_km' => $leaf->distanceKm];
        }
        $report['international_nearby_oracle'] = [
            ...verifyNearbyFixtureOracle($connection, $component, $request, $clock, $rows, $page->total()),
            'country_code' => 'SG',
            'moved_venue_addresses' => $moved,
            'cross_country_occurrences' => $crossCountry,
            'first_page_ms' => $firstPageMs,
            'rollback_verified' => false,
        ];
    } catch (Throwable $exception) {
        $report['errors']['international-nearby-oracle'] = $exception->getMessage();
        $report['error_types']['international-nearby-oracle'] = semanticErrorType($exception);
    } finally {
        $connection->rollBack();
    }

    if ($report['international_nearby_oracle'] !== null) {
        $remaining = (int) $connection->scalar(<<<'SQL'
            SELECT count(*) FROM addresses a
            JOIN addressables ab ON ab.address_id = a.id AND ab.addressable_type = 'venue' AND ab.is_primary
            JOIN venues v ON v.id = ab.addressable_id
            WHERE v.slug ~ '^benchmark-venue-[0-9]+$' AND a.country_code = 'SG'
            SQL);
        if ($remaining !== 0) {
            $report['errors']['international-nearby-oracle'] = 'International fixture overlay did not roll back.';
            $report['error_types']['international-nearby-oracle'] = 'rollback';
        } else {
            $report['international_nearby_oracle']['rollback_verified'] = true;
        }
    }

    file_put_contents($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n");
}

exit($report['errors'] === [] && $report['cases'] !== [] ? 0 : 1);
