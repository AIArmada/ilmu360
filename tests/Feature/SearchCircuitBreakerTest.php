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

it('blocks availability once consecutive probe failures reach the threshold', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);
    $health->refresh();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();

    $breaker = app(SearchCircuitBreaker::class);
    $breaker->recordFailure();
    $breaker->recordFailure();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();

    $breaker->recordFailure();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();
});

it('closes the circuit on a successful probe after failures', function (): void {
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

it('keeps the circuit open through cooldown and reopens on a failed half-open probe', function (): void {
    $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

    try {
        $probe = Mockery::mock(SearchHealthProbe::class);
        $probe->shouldReceive('isHealthy')->times(5)->andReturn(true, false, false, false, false);
        app()->instance(SearchHealthProbe::class, $probe);

        $health = app(CachedSearchHealthCheck::class);
        $health->refresh();

        expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();

        $health->refresh();
        $health->refresh();
        $health->refresh();

        expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();

        $this->travel(121)->seconds();

        $health->refresh();

        expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();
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
    $breaker->recordFailure();
    $breaker->recordFailure();
    $breaker->recordFailure();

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

    $resolver->recordRemoteFailure();
    $resolver->recordRemoteFailure();

    expect($resolver->isRemoteEngineAvailable())->toBeTrue();

    $resolver->recordRemoteFailure();

    expect($resolver->isRemoteEngineAvailable())->toBeFalse()
        ->and(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();

    $resolver->recordRemoteSuccess();

    expect($resolver->isRemoteEngineAvailable())->toBeTrue()
        ->and(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();
});

it('fails open when the circuit cache backend throws', function (): void {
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

    expect($breaker->isOpen())->toBeFalse();

    $breaker->recordFailure();
    $breaker->recordSuccess();

    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->andReturnFalse();
    app()->instance(SearchHealthProbe::class, $probe);

    $resolver = app(SearchEngineResolver::class);
    $resolver->recordRemoteFailure();
    $resolver->recordRemoteSuccess();

    expect(app(CachedSearchHealthCheck::class)->refresh())->toBeFalse();
});

it('counts failures atomically under a window TTL that increments cannot reset', function (): void {
    $this->travelTo(Carbon::parse('2026-12-09 12:00:00', 'UTC'));

    try {
        $breaker = app(SearchCircuitBreaker::class);
        $store = Cache::store();

        $breaker->recordFailure();
        $breaker->recordFailure();

        expect($breaker->isOpen())->toBeFalse()
            ->and((int) $store->get('{search_circuit}:failures'))->toBe(2);

        $breaker->recordFailure();

        expect($breaker->isOpen())->toBeTrue()
            ->and((int) $store->get('{search_circuit}:failures'))->toBe(3);

        $breaker->recordSuccess();

        expect($breaker->isOpen())->toBeFalse()
            ->and($store->get('{search_circuit}:failures'))->toBeNull();

        $breaker->recordFailure();
        $breaker->recordFailure();

        $this->travel(301)->seconds();

        expect($store->get('{search_circuit}:failures'))->toBeNull();

        $breaker->recordFailure();

        expect($breaker->isOpen())->toBeFalse()
            ->and($store->get('{search_circuit}:failures'))->toBe(1);

        $breaker->recordFailure();
        $breaker->recordFailure();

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
    $breaker->recordFailure();
    $breaker->recordFailure();

    expect($breaker->isOpen())->toBeFalse()
        ->and((int) $store->get('{search_circuit}:failures'))->toBe(2);

    $ttl = $store->getStore()->connection()->ttl($store->getStore()->getPrefix().'{search_circuit}:failures');

    expect($ttl)->toBeGreaterThan(0)
        ->and($ttl)->toBeLessThanOrEqual(300);

    $breaker->recordFailure();

    expect($breaker->isOpen())->toBeTrue()
        ->and((int) $store->get('{search_circuit}:failures'))->toBe(3);

    $breaker->recordSuccess();

    expect($breaker->isOpen())->toBeFalse()
        ->and($store->get('{search_circuit}:failures'))->toBeNull();
});

it('serializes concurrent Redis failures and success resets across independent processes', function (): void {
    expect(getenv('ILMU360_TEST_REDIS'))->toBe('1');

    config()->set('discovery.cache.store', 'redis');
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
    config()->set('discovery.search.circuit_failure_threshold', 3);
    config()->set('discovery.search.circuit_cooldown_seconds', 120);
    config()->set('discovery.search.circuit_window_seconds', 300);
    Illuminate\Support\Facades\Cache::store('redis')->getStore()->setPrefix($argv[1]);
    $breaker = app(App\Platform\Search\SearchCircuitBreaker::class);
    if ($argv[2] === 'success') {
        $breaker->recordSuccess();
    } else {
        $breaker->recordFailure();
    }
    PHP;

    $run = static function (array $operations) use ($worker, $prefix): void {
        $processes = [];
        try {
            foreach ($operations as $operation) {
                $process = new Process([PHP_BINARY, '-r', $worker, '--', $prefix, $operation], base_path(), ['APP_ENV' => 'testing']);
                $process->start();
                $processes[] = $process;
            }

            foreach ($processes as $process) {
                $process->wait();
                expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            }
        } finally {
            foreach ($processes as $process) {
                $process->stop();
            }
        }
    };

    try {
        $breaker->recordSuccess();
        $run(array_fill(0, 8, 'failure'));

        expect((int) $store->get('{search_circuit}:failures'))->toBe(8)
            ->and($breaker->isOpen())->toBeTrue();

        $breaker->recordSuccess();
        $breaker->recordFailure();
        $breaker->recordFailure();
        $run(['failure', 'success']);

        $count = (int) $store->get('{search_circuit}:failures');
        expect($count)->toBeIn([0, 1])
            ->and($breaker->isOpen())->toBeFalse();
    } finally {
        $breaker->recordSuccess();
        $store->setPrefix($originalPrefix);
    }
});
