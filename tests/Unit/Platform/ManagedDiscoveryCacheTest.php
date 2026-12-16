<?php

declare(strict_types=1);

use App\Platform\Cache\ManagedDiscoveryCache;
use App\Shared\Cache\DiscoveryCache;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Repository as RepositoryContract;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\TestCase;

pest()->extend(TestCase::class)->use(DatabaseTruncation::class);

beforeEach(function (): void {
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.cache.store');
    config()->set('cache.default', 'array');
    app('cache')->setDefaultDriver('array');
    config()->set('discovery.cache.generation_store', 'database');
    Cache::flush();
    Cache::store('database')->flush();
});

it('resolves ManagedDiscoveryCache as the scoped DiscoveryCache binding', function (): void {
    expect(app(DiscoveryCache::class))
        ->toBeInstanceOf(ManagedDiscoveryCache::class);
});

it('uses read-first version lookups with zero writes on warm hits', function (): void {
    $cache = app(DiscoveryCache::class);
    $key = 'test:discovery:read-first';

    $warmVersion = (string) Str::ulid();
    Cache::store('database')->forever($key, $warmVersion);

    $spyStore = Mockery::mock(RepositoryContract::class);
    $spyStore->shouldReceive('get')->once()->with($key)->andReturn($warmVersion);
    $spyStore->shouldNotReceive('add');
    $spyStore->shouldNotReceive('forever');

    Cache::shouldReceive('store')->once()->with('database')->andReturn($spyStore);

    expect($cache->version($key))->toBe($warmVersion);
});

it('generates and adds a ULID on cold version miss and updates on bump', function (): void {
    $cache = app(DiscoveryCache::class);
    $key = 'test:discovery:cold-miss';

    $initial = $cache->version($key);

    expect(Str::isUlid($initial))->toBeTrue()
        ->and(Cache::store('database')->get($key))->toBe($initial)
        ->and($cache->version($key))->toBe($initial);

    $bumped = $cache->bump($key);

    expect($bumped)->not->toBe($initial)
        ->and(Str::isUlid($bumped))->toBeTrue()
        ->and($cache->version($key))->toBe($bumped)
        ->and(Cache::store('database')->get($key))->toBe($bumped);
});

it('bypasses caching when DISCOVERY_CACHE_ENABLED is false', function (): void {
    config()->set('discovery.cache.enabled', false);

    $cache = app(DiscoveryCache::class);
    $calls = 0;

    $first = $cache->remember('test:discovery:disabled:v', 'test:discovery:disabled:k', 60, function () use (&$calls): string {
        $calls++;

        return 'call-'.$calls;
    });
    $second = $cache->remember('test:discovery:disabled:v', 'test:discovery:disabled:k', 60, function () use (&$calls): string {
        $calls++;

        return 'call-'.$calls;
    });

    expect($first)->toBe('call-1')
        ->and($second)->toBe('call-2')
        ->and($calls)->toBe(2)
        ->and(Cache::has('test:discovery:disabled:v'))->toBeFalse();
});

it('supports store override, rememberInt, forget, and authoritative database generations', function (): void {
    config()->set('discovery.cache.store', 'file');
    config()->set('discovery.cache.generation_store', 'database');
    $fileStore = Cache::store('file');
    $fileStore->flush();
    $generationStore = Cache::store('database');

    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:file:v';

    $v1 = $cache->version($versionKey);
    expect($generationStore->get($versionKey))->toBe($v1);

    // Database generations are authoritative: an external clear is visible immediately.
    $generationStore->forget($versionKey);
    $v2 = $cache->version($versionKey);
    expect($v2)->not->toBe($v1)
        ->and($generationStore->get($versionKey))->toBe($v2);

    // rememberInt coerces numeric strings
    $fileStore->put("test:discovery:int:{$v2}", '77', 60);
    expect($cache->rememberInt($versionKey, 'test:discovery:int', 60, static fn (): int => 0))->toBe(77);

    $cache->forget("test:discovery:int:{$v2}");
    expect($fileStore->has("test:discovery:int:{$v2}"))->toBeFalse();

    $fileStore->flush();
});

it('reads database generations authoritatively without a stale request memo', function (): void {
    $generationStore = Cache::store('database');
    expect($generationStore)->toBeInstanceOf(Repository::class);

    $cache = app(DiscoveryCache::class);
    $key = 'test:discovery:database-authoritative';

    $v1 = $cache->version($key);
    $external = (string) Str::ulid();
    $generationStore->forever($key, $external);

    expect($cache->version($key))->toBe($external)
        ->and($external)->not->toBe($v1);
});

it('uses the configured cache store lock and never publishes a competing fill', function (): void {
    config()->set('discovery.cache.store', 'file');
    config()->set('discovery.cache.generation_store', 'database');
    $store = Cache::store('file');
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:lock:'.Str::uuid();
    $key = 'test:discovery:value:'.Str::uuid();
    $version = $cache->version($versionKey);
    $cacheKey = "{$key}:{$version}";
    $lock = $store->lock($cacheKey.':fill', 60);

    expect($lock->get())->toBeTrue();

    try {
        expect($cache->remember($versionKey, $key, 60, static fn (): string => 'uncached'))->toBe('uncached')
            ->and($store->has($cacheKey))->toBeFalse();
    } finally {
        $lock->release();
    }

    expect($cache->remember($versionKey, $key, 60, static fn (): string => 'committed'))->toBe('committed')
        ->and($cache->remember($versionKey, $key, 60, static fn (): string => 'unexpected'))->toBe('committed');
    $store->forget($cacheKey);
    Cache::store('database')->forget($versionKey);
});

it('does not publish an in-flight fill after the discovery generation changes', function (): void {
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:race:v';
    $key = 'test:discovery:race:k';
    $old = $cache->version($versionKey);

    $value = $cache->remember($versionKey, $key, 60, function () use ($cache, $versionKey): string {
        $cache->bump($versionKey);

        return 'old';
    });

    expect($value)->toBe('old')
        ->and(Cache::has("{$key}:{$old}"))->toBeFalse()
        ->and($cache->remember($versionKey, $key, 60, static fn (): string => 'current'))->toBe('current');
});

it('bypasses unavailable discovery cache storage without retrying its resolver', function (): void {
    $store = Mockery::mock(RepositoryContract::class);
    $store->shouldReceive('get')->once()->andThrow(new RuntimeException('unavailable'));
    Cache::shouldReceive('store')->once()->withNoArgs()->andReturn($store);
    Cache::shouldReceive('store')->once()->with('database')->andReturn($store);
    $calls = 0;

    $value = app(DiscoveryCache::class)->remember('test:failure:v', 'test:failure:k', 60, function () use (&$calls): string {
        $calls++;

        return 'database';
    });

    expect($value)->toBe('database')->and($calls)->toBe(1);
});

it('reads the authoritative generation even when the request memo has an older value', function (): void {
    config()->set('discovery.cache.store', 'file');
    config()->set('discovery.cache.generation_store', 'database');
    $store = Cache::store('file');
    $generationStore = Cache::store('database');
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:external-bump:'.Str::uuid();
    $key = 'test:discovery:external-value:'.Str::uuid();
    $old = $cache->version($versionKey);
    $store->put("{$key}:{$old}", 'old', 60);
    $current = (string) Str::ulid();
    $generationStore->forever($versionKey, $current);

    try {
        expect($cache->remember($versionKey, $key, 60, static fn (): string => 'current'))->toBe('current')
            ->and($cache->version($versionKey))->toBe($current)
            ->and($store->get("{$key}:{$current}"))->toBe('current');
    } finally {
        $generationStore->forget($versionKey);
        $store->forget("{$key}:{$old}");
        $store->forget("{$key}:{$current}");
    }
});

it('does not extend a cache fill lifetime by the time spent resolving it', function (): void {
    $this->freezeTime();
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:expiry:v';
    $key = 'test:discovery:expiry:k';
    $version = $cache->version($versionKey);

    expect($cache->remember($versionKey, $key, 10, function (): string {
        $this->travel(8)->seconds();

        return 'first';
    }))->toBe('first')
        ->and(Cache::get("{$key}:{$version}"))->toBe('first');

    $this->travel(3)->seconds();

    expect(Cache::get("{$key}:{$version}"))->toBeNull()
        ->and($cache->remember($versionKey, $key, 10, static fn (): string => 'fresh'))->toBe('fresh');
});

it('does not publish an observation that was invalidated during a probe', function (): void {
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:observation:v';
    $key = 'test:discovery:observation:k';
    $old = $cache->version($versionKey);

    $result = $cache->refreshBoolObservation($versionKey, $key, 45, function () use ($cache, $versionKey): bool {
        $cache->bump($versionKey);

        return true;
    });

    expect($result)->toBeFalse()
        ->and(Cache::has("{$key}:{$old}"))->toBeFalse();
});

it('does not claim a generation exists when the store rejects its creation', function (): void {
    $store = Mockery::mock(RepositoryContract::class);
    $key = 'test:discovery:failed-create';
    $store->shouldReceive('get')->twice()->with($key)->andReturnNull();
    $store->shouldReceive('add')->once()->with($key, Mockery::type('string'))->andReturnFalse();
    Cache::shouldReceive('store')->once()->with('database')->andReturn($store);

    expect(fn (): string => app(DiscoveryCache::class)->version($key))
        ->toThrow(RuntimeException::class, 'Discovery cache generation could not be established.');
});

it('does not acknowledge a rejected generation invalidation', function (): void {
    $store = Mockery::mock(RepositoryContract::class);
    $key = 'test:discovery:failed-bump';
    $store->shouldReceive('forever')->once()->with($key, Mockery::type('string'))->andReturnFalse();
    Cache::shouldReceive('store')->once()->with('database')->andReturn($store);

    expect(fn (): string => app(DiscoveryCache::class)->bump($key))
        ->toThrow(RuntimeException::class, 'Discovery cache generation could not be invalidated.');
});

it('invalidates independently of payload storage availability and never resurrects an old generation', function (): void {
    config()->set('discovery.cache.store', 'file');
    $payloads = Cache::store('file');
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:recovery:v:'.Str::uuid();
    $key = 'test:discovery:recovery:k:'.Str::uuid();
    $old = $cache->version($versionKey);

    expect($cache->remember($versionKey, $key, 60, static fn (): string => 'old'))->toBe('old')
        ->and($payloads->get("{$key}:{$old}"))->toBe('old');

    config()->set('discovery.cache.store', 'unavailable-discovery-store');
    $current = $cache->bump($versionKey);
    expect($current)->not->toBe($old)
        ->and($cache->remember($versionKey, $key, 60, static fn (): string => 'database'))->toBe('database');

    config()->set('discovery.cache.store', 'file');

    try {
        expect($payloads->get("{$key}:{$old}"))->toBe('old')
            ->and($cache->remember($versionKey, $key, 60, static fn (): string => 'current'))->toBe('current')
            ->and($payloads->get("{$key}:{$current}"))->toBe('current');
    } finally {
        $payloads->forget("{$key}:{$old}");
        $payloads->forget("{$key}:{$current}");
    }
});

it('records cache resolver misses hits and disabled bypass without exposing cache keys or values', function (): void {
    $cache = app(DiscoveryCache::class);
    config()->set('discovery.performance_logging', true);

    Log::shouldReceive('info')->once()->with('Discovery cache outcome', ['outcome' => 'resolver_miss']);
    Log::shouldReceive('info')->once()->with('Discovery cache outcome', ['outcome' => 'hit']);
    Log::shouldReceive('info')->once()->with('Discovery cache outcome', ['outcome' => 'disabled']);

    $first = $cache->remember('test:telemetry:v', 'test:telemetry:private:k', 60, static fn (): string => 'private value');
    $second = $cache->remember('test:telemetry:v', 'test:telemetry:private:k', 60, static fn (): string => 'unexpected');
    config()->set('discovery.cache.enabled', false);
    $third = $cache->remember('test:telemetry:v', 'test:telemetry:private:k', 60, static fn (): string => 'uncached');

    expect($first)->toBe('private value')
        ->and($second)->toBe('private value')
        ->and($third)->toBe('uncached');
});

it('fails fast when the generation store is not a database store on the primary connection', function (): void {
    $cache = app(DiscoveryCache::class);

    config()->set('discovery.cache.generation_store', 'redis');

    expect(fn (): string => $cache->version('test:discovery:fail-fast:redis'))
        ->toThrow(RuntimeException::class, 'must be a database cache store on the primary database connection');

    config()->set('cache.stores.discovery_generation_other_connection', [
        'driver' => 'database',
        'connection' => 'other_connection',
        'table' => 'cache',
    ]);
    config()->set('discovery.cache.generation_store', 'discovery_generation_other_connection');

    expect(fn (): string => $cache->version('test:discovery:fail-fast:connection'))
        ->toThrow(RuntimeException::class, 'must use the primary database connection');
});

it('rolls back generation changes with the primary database transaction', function (): void {
    $cache = app(DiscoveryCache::class);
    $versionKey = 'test:discovery:tx:'.Str::uuid();
    $key = 'test:discovery:tx-value:'.Str::uuid();

    $committed = $cache->version($versionKey);

    DB::beginTransaction();

    try {
        $inside = $cache->bump($versionKey);

        expect($inside)->not->toBe($committed)
            ->and($cache->version($versionKey))->toBe($inside)
            ->and($cache->remember($versionKey, $key, 60, static fn (): string => 'uncommitted'))->toBe('uncommitted')
            ->and(Cache::store('array')->has("{$key}:{$inside}"))->toBeFalse();
    } finally {
        DB::rollBack();
    }

    expect($cache->version($versionKey))->toBe($committed);

    Cache::store('database')->forget($versionKey);
});

it('stages generations without global locks and publishes only the committed savepoint state', function (): void {
    $cache = app(DiscoveryCache::class);
    $first = 'test:discovery:lock-first:'.Str::uuid();
    $second = 'test:discovery:lock-second:'.Str::uuid();
    $initialFirst = $cache->version($first);
    $initialSecond = $cache->version($second);
    $connection = DB::connection();
    config()->set('database.connections.discovery_lock_test', $connection->getConfig());
    $other = DB::connection('discovery_lock_test');
    $lockSql = "select pg_try_advisory_xact_lock(hashtextextended('ilmu360.discovery.generations', 0))";

    $connection->beginTransaction();
    $other->beginTransaction();

    try {
        $changedFirst = $cache->bump($first);

        expect($other->scalar($lockSql))->toBeTrue()
            ->and(Cache::store('database')->get($first))->toBe($initialFirst)
            ->and($cache->version($first))->toBe($changedFirst);

        $connection->beginTransaction();
        $cache->bump($first);
        $cache->bump($second);
        $connection->rollBack();

        expect($cache->version($first))->toBe($changedFirst)
            ->and($cache->version($second))->toBe($initialSecond);

        $changedSecond = $connection->transaction(fn (): string => $cache->bump($second));
        $other->rollBack();
        $connection->commit();

        expect(Cache::store('database')->get($first))->toBe($changedFirst)
            ->and(Cache::store('database')->get($second))->toBe($changedSecond)
            ->and($cache->version($first))->toBe($changedFirst);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
        if ($other->transactionLevel() > 0) {
            $other->rollBack();
        }
        DB::purge('discovery_lock_test');
    }
});

it('rolls back the whole native transaction when generation publication fails before commit', function (): void {
    $cache = app(DiscoveryCache::class);
    $key = 'test:discovery:failed-commit:'.Str::uuid();
    $initial = $cache->version($key);
    $connection = DB::connection();

    expect(fn () => $connection->transaction(function () use ($connection, $cache, $key): void {
        $cache->bump($key);
        $connection->scalar("select set_config('ilmu360.discovery_generation_pending', 'invalid-json', true)");
    }))->toThrow(JsonException::class)
        ->and($connection->transactionLevel())->toBe(0)
        ->and($connection->getPdo()->inTransaction())->toBeFalse()
        ->and($cache->version($key))->toBe($initial);
});

it('restores the native transaction level after a failed explicit commit', function (): void {
    $cache = app(DiscoveryCache::class);
    $key = 'test:discovery:failed-explicit-commit:'.Str::uuid();
    $initial = $cache->version($key);
    $connection = DB::connection();
    $connection->beginTransaction();

    try {
        $cache->bump($key);
        $connection->scalar("select set_config('ilmu360.discovery_generation_pending', 'invalid-json', true)");

        expect(fn () => $connection->commit())->toThrow(JsonException::class)
            ->and($connection->transactionLevel())->toBe(0)
            ->and($connection->getPdo()->inTransaction())->toBeFalse()
            ->and($cache->version($key))->toBe($initial);

        $committed = $connection->transaction(fn (): string => $cache->bump($key));

        expect($cache->version($key))->toBe($committed);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }
});
