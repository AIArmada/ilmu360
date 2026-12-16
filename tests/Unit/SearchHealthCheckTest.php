<?php

declare(strict_types=1);

use App\Platform\Search\CachedSearchHealthCheck;
use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\SearchHealthCheck;
use App\Shared\Contracts\SearchHealthProbe;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

pest()->extend(TestCase::class);

beforeEach(function (): void {
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.cache.store');
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    Cache::flush();

    if (! Schema::hasTable('cache')) {
        Schema::create('cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
    }

    Cache::store('database')->flush();
    config()->set('discovery.search.driver', 'typesense');
    config()->set('scout.typesense.client-settings', [
        'api_key' => 'test',
        'nodes' => [['host' => 'typesense.test']],
    ]);
});

it('returns false without touching the probe for non-typesense drivers', function (): void {
    config()->set('discovery.search.driver', 'database');

    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldNotReceive('isHealthy');
    app()->instance(SearchHealthProbe::class, $probe);

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse()
        ->and(app(CachedSearchHealthCheck::class)->refresh())->toBeFalse();
});

it('never probes on a cold HTTP-path availability read', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldNotReceive('isHealthy');
    app()->instance(SearchHealthProbe::class, $probe);

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse()
        ->and(Cache::has('discovery:v:search:health'))->toBeFalse();
});

it('reads a fresh observation published by the console command', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    $this->artisan('discovery:refresh-search-health')->assertSuccessful();

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeTrue()
        ->and(app(SearchHealthCheck::class)->isAvailable())->toBeTrue();
});

it('refreshes a still-valid observation instead of waiting for it to expire', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->twice()->andReturn(true, false);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);
    expect($health->refresh())->toBeTrue()
        ->and($health->isAvailable())->toBeTrue()
        ->and($health->refresh())->toBeFalse()
        ->and($health->isAvailable())->toBeFalse();
});

it('fails closed for missing host or disabled discovery cache', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldNotReceive('isHealthy');
    app()->instance(SearchHealthProbe::class, $probe);

    config()->set('scout.typesense.client-settings.nodes.0.host', ' ');
    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse()
        ->and(app(CachedSearchHealthCheck::class)->refresh())->toBeFalse();

    config()->set('scout.typesense.client-settings.nodes.0.host', 'typesense.test');
    config()->set('discovery.cache.enabled', false);
    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse()
        ->and(app(CachedSearchHealthCheck::class)->refresh())->toBeFalse();
});

it('requires a new observation after busting the health version', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->twice()->andReturn(true, false);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);
    expect($health->refresh())->toBeTrue()
        ->and($health->isAvailable())->toBeTrue();

    $health->bust();

    expect($health->isAvailable())->toBeFalse()
        ->and($health->refresh())->toBeFalse()
        ->and($health->isAvailable())->toBeFalse();
});

it('does not serve an expired observation while another worker probes', function (): void {
    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldReceive('isHealthy')->once()->andReturn(true);
    app()->instance(SearchHealthProbe::class, $probe);

    $health = app(CachedSearchHealthCheck::class);
    expect($health->refresh())->toBeTrue();

    $version = app(DiscoveryCache::class)->version('discovery:v:search:health');
    $key = 'search_health_observation:'.$version;
    Cache::forget($key);

    $lock = Cache::lock($key.':probe', 15);
    expect($lock->get())->toBeTrue();

    try {
        expect($health->isAvailable())->toBeFalse()
            ->and(Cache::has($key))->toBeFalse();
    } finally {
        $lock->release();
    }
});

it('fails closed when the observation store cannot be read', function (): void {
    config()->set('discovery.cache.store', 'unavailable-discovery-store');

    $probe = Mockery::mock(SearchHealthProbe::class);
    $probe->shouldNotReceive('isHealthy');
    app()->instance(SearchHealthProbe::class, $probe);

    expect(app(SearchHealthCheck::class)->isAvailable())->toBeFalse();
});

it('does not configure transport retries for discovery search', function (): void {
    $settings = require config_path('scout.php');

    expect(data_get($settings, 'typesense.client-settings.num_retries'))->toBe(0);
});
