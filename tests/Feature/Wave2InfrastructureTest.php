<?php

declare(strict_types=1);

use App\Features\Events\Models\Event;
use App\Shared\Cache\DiscoveryCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Wave2RedisProbeJob;

it('coordinates real Redis fills and releases locks after contention', function (): void {
    if (getenv('ILMU360_TEST_REDIS') !== '1') {
        $this->markTestSkipped('Requires the isolated CI Redis service.');
    }

    expect(config('database.redis.cache.host'))->toBe('127.0.0.1');

    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.cache.store', 'redis');
    $cache = app(DiscoveryCache::class);
    $store = Cache::store('redis');
    $versionKey = 'wave2:version:'.Str::uuid();
    $key = 'wave2:value:'.Str::uuid();
    $cacheKey = $key.':'.$cache->version($versionKey);
    $lock = $store->lock($cacheKey.':fill', 30);

    expect($lock->get())->toBeTrue();

    try {
        $contender = $store->lock($cacheKey.':fill', 30);
        expect($contender->get())->toBeFalse()
            ->and($cache->remember($versionKey, $key, 30, static fn (): string => 'uncached'))->toBe('uncached')
            ->and($store->has($cacheKey))->toBeFalse();

        $lock->release();

        expect($cache->remember($versionKey, $key, 30, static fn (): string => 'published'))->toBe('published')
            ->and($store->get($cacheKey))->toBe('published')
            ->and($contender->get())->toBeTrue();

        $contender->release();
    } finally {
        $lock->release();
        $store->forget($cacheKey);
        $store->forget($versionKey);
    }
});

it('publishes real Redis queue jobs after commit and discards rolled back jobs', function (): void {
    if (getenv('ILMU360_TEST_REDIS') !== '1') {
        $this->markTestSkipped('Requires the isolated CI Redis service.');
    }

    expect(config('database.redis.default.host'))->toBe('127.0.0.1');

    $queueName = 'wave2-'.Str::uuid();
    $queue = Queue::connection('redis');
    $level = DB::transactionLevel();

    try {
        DB::beginTransaction();
        $queue->push((new Wave2RedisProbeJob)->afterCommit(), '', $queueName);
        expect($queue->size($queueName))->toBe(0);
        DB::rollBack();
        expect($queue->size($queueName))->toBe(0);

        DB::beginTransaction();
        $queue->push((new Wave2RedisProbeJob)->afterCommit(), '', $queueName);
        expect($queue->size($queueName))->toBe(0);
        DB::commit();
        expect($queue->size($queueName))->toBe(1);
    } finally {
        while (DB::transactionLevel() > $level) {
            DB::rollBack();
        }

        $queue->clear($queueName);
    }
});

it('commits public listing generations atomically with visibility changes and rolls them back together', function (): void {
    config()->set('discovery.cache.enabled', true);
    config()->set('discovery.cache.store', 'array');
    config()->set('discovery.cache.generation_store', 'database');
    $event = Event::factory()->create([
        'status' => 'approved',
        'visibility' => 'public',
        'published_at' => now(),
    ]);

    $cache = app(DiscoveryCache::class);
    $versionKey = (string) config('discovery.cache.versions.events_schedule');
    $before = $cache->version($versionKey);

    DB::beginTransaction();

    try {
        $event->update(['visibility' => 'unlisted']);
        expect($cache->version($versionKey))->not->toBe($before);
    } finally {
        DB::rollBack();
    }

    expect($cache->version($versionKey))->toBe($before);

    $event->refresh();

    DB::transaction(function () use ($event, $cache, $versionKey, $before): void {
        $event->update(['visibility' => 'unlisted']);
        $event->update(['title' => 'Updated '.Str::random(10)]);

        expect($cache->version($versionKey))->not->toBe($before);
    });

    expect($cache->version($versionKey))->not->toBe($before);
});

it('sanitizes owner and lock failures without forcing browser requests to JSON', function (): void {
    Illuminate\Support\Facades\Route::get('/owner-failure-test', static fn () => throw new AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException('internal owner path'));
    Illuminate\Support\Facades\Route::middleware('api')->get('/api/v1/owner-failure-test', static fn () => throw new AIArmada\CommerceSupport\Exceptions\NoCurrentOwnerException('internal owner path'));
    Illuminate\Support\Facades\Route::middleware('api')->get('/api/v1/lock-failure-test', static fn () => throw new Illuminate\Contracts\Cache\LockTimeoutException('internal lock key'));

    $this->get('/owner-failure-test')->assertForbidden()->assertHeader('Content-Type', 'text/html; charset=UTF-8')->assertDontSee('internal owner path');
    $this->getJson('/api/v1/owner-failure-test')->assertForbidden()->assertJsonPath('error.code', 'forbidden')->assertDontSee('internal owner path');
    $this->getJson('/api/v1/lock-failure-test')->assertStatus(503)->assertJsonPath('error.code', 'service_unavailable')->assertDontSee('internal lock key');
});
