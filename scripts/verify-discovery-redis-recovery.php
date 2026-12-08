<?php

declare(strict_types=1);

use App\Shared\Cache\DiscoveryCache;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (getenv('GITHUB_ACTIONS') !== 'true' || ! $app->environment('testing') || config('database.connections.pgsql.database') !== 'ilmu360_discovery_benchmark' || config('discovery.cache.store') !== 'redis' || config('discovery.cache.generation_store') !== 'database') {
    throw new RuntimeException('Disposable CI benchmark services are required.');
}

$cache = $app->make(DiscoveryCache::class);
$versionKey = 'verification:discovery:redis:generation';
$key = 'verification:discovery:redis:payload';
$mode = $argv[1] ?? '';
$state = $argv[2] ?? '';

switch ($mode) {
    case 'prime':
        $old = $cache->bump($versionKey);

        if ($cache->remember($versionKey, $key, 600, static fn (): string => 'stale') !== 'stale' || Cache::store('redis')->get($key.':'.$old) !== 'stale') {
            throw new RuntimeException('Redis payload was not populated.');
        }

        DB::beginTransaction();

        try {
            $changed = $cache->bump($versionKey);

            if ($changed === $old || $cache->remember($versionKey, $key, 600, static fn (): string => 'uncommitted') !== 'uncommitted' || Cache::store('redis')->has($key.':'.$changed)) {
                throw new RuntimeException('Uncommitted generation was not isolated.');
            }
        } finally {
            DB::rollBack();
        }

        if ($cache->version($versionKey) !== $old || $cache->remember($versionKey, $key, 600, static fn (): string => 'unexpected-miss') !== 'stale') {
            throw new RuntimeException('Rolled-back generation escaped the transaction.');
        }

        file_put_contents($state, $old);

        break;
    case 'invalidate':
        $old = file_get_contents($state);

        if ($cache->bump($versionKey) === $old || $cache->remember($versionKey, $key, 600, static fn (): string => 'during-outage') !== 'during-outage') {
            throw new RuntimeException('Durable invalidation or fallback failed during Redis outage.');
        }

        break;
    case 'recover':
        $old = file_get_contents($state);

        if (Cache::store('redis')->get($key.':'.$old) !== 'stale') {
            throw new RuntimeException('Old Redis payload did not survive restart; recovery was not actually tested.');
        }

        if ($cache->remember($versionKey, $key, 600, static fn (): string => 'fresh') !== 'fresh' || $cache->remember($versionKey, $key, 600, static fn (): string => 'unexpected-miss') !== 'fresh') {
            throw new RuntimeException('Stale generation resurfaced or recovered payload was not cached.');
        }

        break;
    default:
        throw new RuntimeException('Unknown recovery verification phase.');
}

fwrite(STDOUT, $mode.": passed\n");
