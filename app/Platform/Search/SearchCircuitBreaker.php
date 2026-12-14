<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Cache\RedisStore;
use Illuminate\Cache\Repository as CacheRepository;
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

            if ($count >= $this->failureThreshold()) {
                $store->put(self::OPENED_AT_KEY, now()->timestamp, $this->cooldownSeconds());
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
        if count >= tonumber(ARGV[2]) then
          redis.call('SET', KEYS[2], ARGV[3], 'EX', ARGV[4])
        end
        LUA;

        $connection = $store->connection();
        $arguments = [
            $store->getPrefix().self::FAILURES_KEY,
            $store->getPrefix().self::OPENED_AT_KEY,
            $this->windowSeconds(),
            $this->failureThreshold(),
            now()->timestamp,
            $this->cooldownSeconds(),
        ];

        $connection->command('eval', $connection instanceof PhpRedisConnection
            ? [$lua, $arguments, 2]
            : [$lua, 2, ...$arguments]);
    }

    public function recordSuccess(): void
    {
        try {
            $store = $this->store();
            if ($store instanceof CacheRepository && ($redis = $store->getStore()) instanceof RedisStore) {
                $connection = $redis->connection();
                $lua = "return redis.call('DEL', KEYS[1], KEYS[2])";
                $keys = [
                    $redis->getPrefix().self::FAILURES_KEY,
                    $redis->getPrefix().self::OPENED_AT_KEY,
                ];

                $connection->command('eval', $connection instanceof PhpRedisConnection
                    ? [$lua, $keys, 2]
                    : [$lua, 2, ...$keys]);

                return;
            }

            $store->forget(self::FAILURES_KEY);
            $store->forget(self::OPENED_AT_KEY);
        } catch (Throwable $exception) {
            Log::warning('Search circuit reset failed', ['exception_type' => $exception::class]);
        }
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
