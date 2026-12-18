<?php

declare(strict_types=1);

use App\Platform\Search\CachedSearchHealthCheck;
use App\Platform\Search\SearchCircuitBreaker;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;
use App\Shared\Contracts\SearchHealthProbe;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    config(['discovery.typesense.enabled' => true, 'discovery.typesense.outbox_enabled' => true]);
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.cache.store');
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    Cache::flush();
    config()->set('discovery.search.driver', 'typesense');
    config()->set('discovery.search.circuit_failure_threshold', 3);
    config()->set('discovery.search.circuit_cooldown_seconds', 120);
    config()->set('discovery.search.circuit_window_seconds', 300);
    config()->set('scout.typesense.client-settings', [
        'api_key' => 'test',
        'nodes' => [['host' => 'typesense.test']],
    ]);
});

it('blocks availability once consecutive search failures reach the threshold', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);
    $health->refresh();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();

    $breaker = app(SearchCircuitBreaker::class);
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();

    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();
});

it('recovers endpoint observations without treating failed probes as search failures', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->times(5)->andReturn(false, false, false, false, true);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);

    $health->refresh();
    $health->refresh();
    $health->refresh();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();

    $health->refresh();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();

    $health->refresh();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();
});

it('preserves the search cooldown despite healthy probes and admits a single recovery search', function (): void {
    config()->set('scout.driver', 'typesense');
    $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

    try {
        $probe = Mockery::mock(SearchHealthProbe::class);
        $probe->shouldReceive('isHealthy')->times(4)->andReturn(true);
        app()->instance(SearchHealthProbe::class, $probe);

        $health = app(CachedSearchHealthCheck::class);
        $resolver = app(SearchEngineResolver::class);
        $health->refresh();

        expect($resolver->isRemoteEngineAvailable())->toBeTrue();

        foreach (range(1, 3) as $failure) {
            $resolver->recordRemoteFailure($resolver->admitRemoteSearch() ?? throw new RuntimeException('Expected admission'));
        }

        $health->refresh();
        expect($health->isAvailable())->toBeFalse()
            ->and($resolver->isRemoteEngineAvailable())->toBeFalse();

        $this->travel(121)->seconds();
        $health->refresh();

        $admission = $resolver->admitRemoteSearch();
        expect($admission)->toBeString()->not->toBe('')
            ->and($resolver->admitRemoteSearch())->toBeNull();

        $resolver->recordRemoteFailure((string) $admission);
        expect($resolver->admitRemoteSearch())->toBeNull();

        $this->travel(121)->seconds();
        $health->refresh();

        $admission = $resolver->admitRemoteSearch();
        expect($admission)->toBeString()->not->toBe('')
            ->and($resolver->admitRemoteSearch())->toBeNull();

        $resolver->recordRemoteSuccess((string) $admission);
        expect($resolver->admitRemoteSearch())->toBeString()
            ->and($resolver->admitRemoteSearch())->toBeString();
    } finally {
        $this->travelBack();
    }
});

it('never probes on the request path while the circuit is open', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);
    $health->refresh();

    $breaker = app(SearchCircuitBreaker::class);
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse()
        ->and(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();
});

it('opens through resolver-recorded request failures and closes on recorded success', function (): void {
    config()->set('scout.driver', 'typesense');

    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    app(CachedSearchHealthCheck::class)->refresh();

    $resolver = app(SearchEngineResolver::class);

    expect($resolver->isRemoteEngineAvailable())->toBeTrue();

    $resolver->recordRemoteFailure($resolver->admitRemoteSearch() ?? throw new RuntimeException('Expected admission'));
    $resolver->recordRemoteFailure($resolver->admitRemoteSearch() ?? throw new RuntimeException('Expected admission'));

    expect($resolver->isRemoteEngineAvailable())->toBeTrue();

    $resolver->recordRemoteFailure($resolver->admitRemoteSearch() ?? throw new RuntimeException('Expected admission'));

    expect($resolver->isRemoteEngineAvailable())->toBeFalse()
        ->and(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();

    $this->travel(121)->seconds();
    try {
        $probe->shouldReceive('isHealthy')->once()->andReturn(true);
        app(CachedSearchHealthCheck::class)->refresh();
        $admission = $resolver->admitRemoteSearch();
        expect($admission)->toBeString()->not->toBe('');
        $resolver->recordRemoteSuccess((string) $admission);

        expect($resolver->isRemoteEngineAvailable())->toBeTrue()
            ->and(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();
    } finally {
        $this->travelBack();
    }
});

it('declines remote admission when the circuit cache backend throws', function (): void {
    $databaseStore = Cache::store('database');
    $throwing = Mockery::mock(Illuminate\Contracts\Cache\Repository::class);
    $throwing->shouldReceive('get')->andThrow(new RuntimeException('cache unavailable'));
    $throwing->shouldReceive('add')->andThrow(new RuntimeException('cache unavailable'));
    $throwing->shouldReceive('increment')->andThrow(new RuntimeException('cache unavailable'));
    $throwing->shouldReceive('put')->andThrow(new RuntimeException('cache unavailable'));
    $throwing->shouldReceive('forget')->andThrow(new RuntimeException('cache unavailable'));
    Cache::shouldReceive('store')->with('database')->andReturn($databaseStore);
    Cache::shouldReceive('store')->withNoArgs()->andReturn($throwing);

    $breaker = app(SearchCircuitBreaker::class);

    expect($breaker->isOpen())->toBeFalse()
        ->and($breaker->admitSearch())->toBeNull();

    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->andReturnFalse();
    app()->instance(SearchHealthProbe::class, $probe);

    $resolver = app(SearchEngineResolver::class);
    $resolver->recordRemoteFailure('');
    $resolver->recordRemoteSuccess('');

    expect(app(CachedSearchHealthCheck::class)->refresh())->toBeFalse();
});

it('counts failures atomically under a window TTL that increments cannot reset', function (): void {
    $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

    try {
        $breaker = app(SearchCircuitBreaker::class);
        $store = Cache::store();

        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

        expect($breaker->isOpen())->toBeFalse()
            ->and((int) $store->get('{search_circuit}:failures'))->toBe(2);

        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

        expect($breaker->isOpen())->toBeTrue()
            ->and((int) $store->get('{search_circuit}:failures'))->toBe(3);

        $this->travel(121)->seconds();
        $breaker->recordSuccess($breaker->admitSearch() ?? throw new RuntimeException('Expected recovery'));

        expect($breaker->isOpen())->toBeFalse()
            ->and($store->get('{search_circuit}:failures'))->toBeNull();

        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

        $this->travel(301)->seconds();

        expect($store->get('{search_circuit}:failures'))->toBeNull();

        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

        expect($breaker->isOpen())->toBeFalse()
            ->and($store->get('{search_circuit}:failures'))->toBe(1);

        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
        $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

        expect($breaker->isOpen())->toBeTrue()
            ->and((int) $store->get('{search_circuit}:failures'))->toBe(3);
    } finally {
        $this->travelBack();
    }
});

it('increments the Redis failure counter atomically with its window TTL', function (): void {
    expect(getenv('ILMU360_TEST_REDIS'))->toBe('1');

    config()->set('discovery.cache.store', 'redis');
    $store = Cache::store('redis');
    $store->forget('{search_circuit}:failures');
    $store->forget('{search_circuit}:opened_at');

    $breaker = app(SearchCircuitBreaker::class);
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

    expect($breaker->isOpen())->toBeFalse()
        ->and((int) $store->get('{search_circuit}:failures'))->toBe(2);

    $ttl = $store->getStore()->connection()->ttl($store->getStore()->getPrefix().'{search_circuit}:failures');

    expect($ttl)->toBeGreaterThan(0)
        ->and($ttl)->toBeLessThanOrEqual(300);

    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));

    expect($breaker->isOpen())->toBeTrue()
        ->and((int) $store->get('{search_circuit}:failures'))->toBe(3);

    $this->travel(121)->seconds();
    try {
        $breaker->recordSuccess($breaker->admitSearch() ?? throw new RuntimeException('Expected recovery'));
    } finally {
        $this->travelBack();
    }

    expect($breaker->isOpen())->toBeFalse()
        ->and($store->get('{search_circuit}:failures'))->toBeNull();
});

it('serializes concurrent Redis completions and recovery admissions across independent processes', function (): void {
    expect(getenv('ILMU360_TEST_REDIS'))->toBe('1');

    config()->set('discovery.cache.store', 'redis');
    config()->set('discovery.search.circuit_failure_threshold', 20);
    $store = Cache::store('redis')->getStore();
    expect($store)->toBeInstanceOf(Illuminate\Cache\RedisStore::class);

    $originalPrefix = $store->getPrefix();
    $prefix = $originalPrefix.'circuit-test:'.Str::uuid().':';
    $store->setPrefix($prefix);
    $breaker = app(SearchCircuitBreaker::class);
    $worker = <<<'PHP'
    require 'vendor/autoload.php';
    $app = require 'bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    config()->set('discovery.cache.store', 'redis');
    config()->set('discovery.search.circuit_failure_threshold', 20);
    config()->set('discovery.search.circuit_cooldown_seconds', 120);
    config()->set('discovery.search.circuit_window_seconds', 300);
    Illuminate\Support\Facades\Cache::store('redis')->getStore()->setPrefix($argv[1]);
    $breaker = app(App\Platform\Search\SearchCircuitBreaker::class);
    if ($argv[2] === 'admit') {
        echo $breaker->admitSearch() ?? '';
    } elseif ($argv[2] === 'success') {
        $breaker->recordSuccess($argv[3]);
    } else {
        $breaker->recordFailure($argv[3]);
    }
    PHP;

    $run = static function (array $operations, string $admission) use ($worker, $prefix): array {
        $processes = [];
        $outputs = [];
        try {
            foreach ($operations as $operation) {
                $process = new Process([PHP_BINARY, '-r', $worker, '--', $prefix, $operation, $admission], base_path(), ['APP_ENV' => 'testing']);
                $process->start();
                $processes[] = $process;
            }

            foreach ($processes as $process) {
                $process->wait();
                expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
                $outputs[] = trim($process->getOutput());
            }

            return $outputs;
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    };

    try {
        $admission = $breaker->admitSearch();
        expect($admission)->toBeString()->not->toBe('');
        $run(array_fill(0, 8, 'failure'), (string) $admission);

        expect((int) $store->get('{search_circuit}:failures'))->toBe(8)
            ->and($breaker->isOpen())->toBeFalse();

        config()->set('discovery.search.circuit_failure_threshold', 3);
        $breaker->recordFailure((string) $admission);
        expect($breaker->isOpen())->toBeTrue();
        $run(['success', 'failure'], (string) $admission);
        expect($breaker->isOpen())->toBeTrue()
            ->and((int) $store->get('{search_circuit}:failures'))->toBe(9);

        Cache::store('redis')->forever('{search_circuit}:opened_at', now()->timestamp - 121);
        $admissions = array_values(array_filter($run(array_fill(0, 8, 'admit'), '')));
        expect($admissions)->toHaveCount(1);
        $run(['success'], $admissions[0]);
        expect($breaker->isOpen())->toBeFalse()
            ->and($store->get('{search_circuit}:failures'))->toBeNull();

        $next = $breaker->admitSearch();
        expect($next)->toBeString()->not->toBe($admission);
        $breaker->recordFailure((string) $next);
        $breaker->recordFailure((string) $next);
        $run(['failure', 'success'], (string) $next);
        expect((int) $store->get('{search_circuit}:failures'))->toBeIn([0, 1])
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        foreach (['failures', 'opened_at', 'generation'] as $key) {
            $store->forget('{search_circuit}:'.$key);
        }
        $store->setPrefix($originalPrefix);
    }
});

it('ignores stale closed and expired recovery completions', function (): void {
    $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

    try {
        $breaker = app(SearchCircuitBreaker::class);
        $old = $breaker->admitSearch();
        expect($old)->toBeString()->not->toBe('');
        foreach (range(1, 3) as $failure) {
            $breaker->recordFailure((string) $old);
        }

        $breaker->recordSuccess((string) $old);
        $breaker->recordFailure((string) $old);
        expect($breaker->isOpen())->toBeTrue()
            ->and((int) Cache::get('{search_circuit}:failures'))->toBe(3);

        $this->travel(121)->seconds();
        $expired = $breaker->admitSearch();
        expect($expired)->toBeString()->not->toBe($old)
            ->and($breaker->admitSearch())->toBeNull();

        $this->travel(121)->seconds();
        $breaker->recordSuccess((string) $expired);
        $current = $breaker->admitSearch();
        expect($current)->toBeString()->not->toBe($expired);
        $breaker->recordFailure((string) $expired);
        $breaker->recordSuccess((string) $expired);
        expect($breaker->admitSearch())->toBeNull();

        $breaker->recordSuccess((string) $current);
        expect($breaker->isOpen())->toBeFalse()
            ->and(Cache::get('{search_circuit}:failures'))->toBeNull();
    } finally {
        $this->travelBack();
    }
});

it('releases half-open admission when the transport returns an invalid query response', function (string $store): void {
    config()->set('discovery.cache.store', $store);
    config()->set('discovery.search.circuit_failure_threshold', 1);
    $breaker = app(SearchCircuitBreaker::class);
    $breaker->recordFailure($breaker->admitSearch() ?? throw new RuntimeException('Expected admission'));
    expect($breaker->admitSearch())->toBeNull();
    $this->travel(121)->seconds();
    try {
        $recovery = $breaker->admitSearch();
        expect($recovery)->not->toBeNull()->and($breaker->admitSearch())->toBeNull();
        $breaker->recordInvalidQuery($recovery);
        expect($breaker->admitSearch())->not->toBeNull();
    } finally {
        $this->travelBack();
    }
})->with(['array', 'redis']);
