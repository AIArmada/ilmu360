<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class SearchCircuitBreaker
{
    private const string FAILURES_KEY = '{search_circuit}:failures';

    private const string OPENED_AT_KEY = '{search_circuit}:opened_at';

    public function isOpen(): bool
    {
        try {
            $openedAt = $this->store()->get(self::OPENED_AT_KEY);
        } catch (Throwable $exception) {
            Log::warning('Search circuit state unavailable', ['exception_type' => $exception::class]);

            return false;
        }

        $openedAt = is_numeric($openedAt) ? (int) $openedAt : null;

        if ($openedAt === null) {
            return false;
        }

        return now()->timestamp < $openedAt + $this->cooldownSeconds();
    }

    public function admitSearch(): bool
    {
        try {
            $store = $this->store();

            if ($store instanceof CacheRepository && ($redis = $store->getStore()) instanceof RedisStore) {
                $lua = <<<'LUA'
                local opened = redis.call('GET', KEYS[1])
                if not opened then return 1 end
                if tonumber(ARGV[1]) < tonumber(opened) + tonumber(ARGV[2]) then return 0 end
                redis.call('SET', KEYS[1], ARGV[1])
                return 1
                LUA;

                return $this->evaluate($redis, $lua, 1, [
                    $redis->getPrefix().self::OPENED_AT_KEY,
                    (int) now()->timestamp,
                    $this->cooldownSeconds(),
                ]) === 1;
            }

            $openedAt = $store->get(self::OPENED_AT_KEY);

            if (! is_numeric($openedAt)) {
                return true;
            }

            if (now()->timestamp < (int) $openedAt + $this->cooldownSeconds()) {
                return false;
            }

            if (! $store instanceof CacheRepository || ! $store->getStore() instanceof LockProvider) {
                return false;
            }

            $lock = $store->getStore()->lock('{search_circuit}:admission', 5);

            if (! $lock->get()) {
                return false;
            }

            try {
                $openedAt = $store->get(self::OPENED_AT_KEY);

                if (! is_numeric($openedAt)) {
                    return true;
                }

                return now()->timestamp >= (int) $openedAt + $this->cooldownSeconds()
                    && $store->forever(self::OPENED_AT_KEY, now()->timestamp);
            } finally {
                $lock->release();
            }
        } catch (Throwable $exception) {
            Log::warning('Search circuit admission unavailable', ['exception_type' => $exception::class]);

            return true;
        }
    }

    public function recordFailure(): void
    {
        try {
            $store = $this->store();

            if ($store instanceof CacheRepository && ($redis = $store->getStore()) instanceof RedisStore) {
                $this->recordRedisFailure($redis);

                return;
            }

            $store->add(self::FAILURES_KEY, 0, $this->windowSeconds());
            $count = (int) $store->increment(self::FAILURES_KEY);

            if ($count >= $this->failureThreshold() || is_numeric($store->get(self::OPENED_AT_KEY))) {
                $store->forever(self::OPENED_AT_KEY, now()->timestamp);
            }
        } catch (Throwable $exception) {
            Log::warning('Search circuit failure recording failed', ['exception_type' => $exception::class]);
        }
    }

    private function recordRedisFailure(RedisStore $store): void
    {
        $lua = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 then
          redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        if count >= tonumber(ARGV[2]) or redis.call('EXISTS', KEYS[2]) == 1 then
          redis.call('SET', KEYS[2], ARGV[3])
        end
        LUA;

        $arguments = [
            $store->getPrefix().self::FAILURES_KEY,
            $store->getPrefix().self::OPENED_AT_KEY,
            $this->windowSeconds(),
            $this->failureThreshold(),
            (int) now()->timestamp,
        ];

        $this->evaluate($store, $lua, 2, $arguments);
    }

    public function recordSuccess(): void
    {
        try {
            $store = $this->store();
            if ($store instanceof CacheRepository && ($redis = $store->getStore()) instanceof RedisStore) {
                $lua = "return redis.call('DEL', KEYS[1], KEYS[2])";
                $keys = [
                    $redis->getPrefix().self::FAILURES_KEY,
                    $redis->getPrefix().self::OPENED_AT_KEY,
                ];

                $this->evaluate($redis, $lua, 2, $keys);

                return;
            }

            $store->forget(self::FAILURES_KEY);
            $store->forget(self::OPENED_AT_KEY);
        } catch (Throwable $exception) {
            Log::warning('Search circuit reset failed', ['exception_type' => $exception::class]);
        }
    }

    /**
     * @param  list<int|string>  $arguments
     */
    private function evaluate(RedisStore $store, string $script, int $keyCount, array $arguments): mixed
    {
        $connection = $store->connection();

        return $connection->command('eval', $connection instanceof PhpRedisConnection
            ? [$script, $arguments, $keyCount]
            : [$script, $keyCount, ...$arguments]);
    }

    private function failureThreshold(): int
    {
        $configured = (int) config('discovery.search.circuit_failure_threshold', 3);

        return $configured < 1 ? PHP_INT_MAX : $configured;
    }

    private function cooldownSeconds(): int
    {
        return max(1, (int) config('discovery.search.circuit_cooldown_seconds', 120));
    }

    private function windowSeconds(): int
    {
        return max(1, (int) config('discovery.search.circuit_window_seconds', 300));
    }

    private function store(): Repository
    {
        $store = config('discovery.cache.store');

        return is_string($store) && $store !== ''
            ? Cache::store($store)
            : Cache::store();
    }
}
