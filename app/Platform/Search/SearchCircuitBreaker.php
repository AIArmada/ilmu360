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
use Illuminate\Support\Str;
use Throwable;

final readonly class SearchCircuitBreaker
{
    private const string FAILURES_KEY = '{search_circuit}:failures';

    private const string OPENED_AT_KEY = '{search_circuit}:opened_at';

    private const string GENERATION_KEY = '{search_circuit}:generation';

    private const string LOCK_KEY = '{search_circuit}:state';

    public function isOpen(): bool
    {
        try {
            $openedAt = $this->store()->get(self::OPENED_AT_KEY);

            return is_numeric($openedAt) && now()->timestamp < (int) $openedAt + $this->cooldownSeconds();
        } catch (Throwable $exception) {
            Log::warning('Search circuit state unavailable', ['exception_type' => $exception::class]);

            return false;
        }
    }

    public function admitSearch(): ?string
    {
        try {
            $store = $this->store();
            $candidate = (string) Str::uuid();

            if ($store instanceof CacheRepository && ($redis = $store->getStore()) instanceof RedisStore) {
                $lua = <<<'LUA'
                local opened = redis.call('GET', KEYS[1])
                if opened then
                  if tonumber(ARGV[1]) < tonumber(opened) + tonumber(ARGV[2]) then return false end
                  redis.call('SET', KEYS[1], ARGV[1])
                  redis.call('SET', KEYS[2], ARGV[3])
                  return ARGV[3]
                end
                local generation = redis.call('GET', KEYS[2])
                if generation then return generation end
                redis.call('SET', KEYS[2], ARGV[3])
                return ARGV[3]
                LUA;

                $admission = $this->evaluate($redis, $lua, 2, [
                    $redis->getPrefix().self::OPENED_AT_KEY,
                    $redis->getPrefix().self::GENERATION_KEY,
                    (int) now()->timestamp,
                    $this->cooldownSeconds(),
                    $candidate,
                ]);

                return is_string($admission) ? $admission : null;
            }

            if (! $store instanceof CacheRepository || ! $store->getStore() instanceof LockProvider) {
                return null;
            }

            $lock = $store->getStore()->lock(self::LOCK_KEY, 5);
            $admission = $lock->block(1, function () use ($store, $candidate): ?string {
                $openedAt = $store->get(self::OPENED_AT_KEY);
                if (is_numeric($openedAt)) {
                    if (now()->timestamp < (int) $openedAt + $this->cooldownSeconds()) {
                        return null;
                    }

                    $store->forever(self::OPENED_AT_KEY, now()->timestamp);
                    $store->forever(self::GENERATION_KEY, $candidate);

                    return $candidate;
                }

                $generation = $store->get(self::GENERATION_KEY);
                if (is_string($generation) && $generation !== '') {
                    return $generation;
                }

                $store->forever(self::GENERATION_KEY, $candidate);

                return $candidate;
            });

            return is_string($admission) ? $admission : null;
        } catch (Throwable $exception) {
            Log::warning('Search circuit admission unavailable', ['exception_type' => $exception::class]);

            return null;
        }
    }

    public function recordFailure(string $admission): void
    {
        $this->complete($admission, false);
    }

    public function recordInvalidQuery(string $admission): void
    {
        $this->complete($admission, true, true);
    }

    public function recordSuccess(string $admission): void
    {
        $this->complete($admission, true);
    }

    private function complete(string $admission, bool $success, bool $invalidQuery = false): void
    {
        if ($admission === '') {
            return;
        }

        try {
            $store = $this->store();
            $candidate = (string) Str::uuid();

            if ($store instanceof CacheRepository && ($redis = $store->getStore()) instanceof RedisStore) {
                $lua = <<<'LUA'
                if redis.call('GET', KEYS[3]) ~= ARGV[1] then return 0 end
                local opened = redis.call('GET', KEYS[2])
                if opened and tonumber(ARGV[2]) >= tonumber(opened) + tonumber(ARGV[3]) then return 0 end
                if ARGV[8] == '1' and not opened then return 0 end
                if ARGV[4] == '1' then
                  redis.call('DEL', KEYS[1], KEYS[2])
                  if opened then redis.call('SET', KEYS[3], ARGV[7]) end
                  return 1
                end
                local count = redis.call('INCR', KEYS[1])
                if count == 1 then redis.call('EXPIRE', KEYS[1], ARGV[5]) end
                if opened or count >= tonumber(ARGV[6]) then
                  redis.call('SET', KEYS[2], ARGV[2])
                  redis.call('SET', KEYS[3], ARGV[7])
                end
                return 1
                LUA;

                $this->evaluate($redis, $lua, 3, [
                    $redis->getPrefix().self::FAILURES_KEY,
                    $redis->getPrefix().self::OPENED_AT_KEY,
                    $redis->getPrefix().self::GENERATION_KEY,
                    $admission,
                    (int) now()->timestamp,
                    $this->cooldownSeconds(),
                    $success ? 1 : 0,
                    $this->windowSeconds(),
                    $this->failureThreshold(),
                    $candidate,
                    $invalidQuery ? '1' : '0',
                ]);

                return;
            }

            if (! $store instanceof CacheRepository || ! $store->getStore() instanceof LockProvider) {
                return;
            }

            $store->getStore()->lock(self::LOCK_KEY, 5)->block(1, function () use ($store, $admission, $success, $candidate, $invalidQuery): void {
                if ($store->get(self::GENERATION_KEY) !== $admission) {
                    return;
                }

                $openedAt = $store->get(self::OPENED_AT_KEY);
                $opened = is_numeric($openedAt);
                if ($opened && now()->timestamp >= (int) $openedAt + $this->cooldownSeconds()) {
                    return;
                }

                if ($invalidQuery && ! $opened) {
                    return;
                }

                if ($success) {
                    $store->forget(self::FAILURES_KEY);
                    $store->forget(self::OPENED_AT_KEY);
                    if ($opened) {
                        $store->forever(self::GENERATION_KEY, $candidate);
                    }

                    return;
                }

                $store->add(self::FAILURES_KEY, 0, $this->windowSeconds());
                $count = (int) $store->increment(self::FAILURES_KEY);
                if ($opened || $count >= $this->failureThreshold()) {
                    $store->forever(self::OPENED_AT_KEY, now()->timestamp);
                    $store->forever(self::GENERATION_KEY, $candidate);
                }
            });
        } catch (Throwable $exception) {
            Log::warning('Search circuit completion failed', ['exception_type' => $exception::class]);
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
