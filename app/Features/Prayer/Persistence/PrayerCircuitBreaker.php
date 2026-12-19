<?php

declare(strict_types=1);

namespace App\Features\Prayer\Persistence;

use Carbon\Carbon;
use Carbon\CarbonInterval;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class PrayerCircuitBreaker
{
    public function allow(string $providerKey): bool
    {
        try {
            $openedUntil = $this->cache()->get($this->openKey($providerKey));

            if ($this->isOpen($openedUntil)) {
                return false;
            }

            if ($openedUntil === null) {
                return true;
            }

            try {
                return (bool) $this->underLifecycleLock($providerKey, function () use ($providerKey, $openedUntil): bool {
                    $fresh = $this->cache()->get($this->openKey($providerKey));

                    if ($fresh !== $openedUntil) {
                        return ! $this->isOpen($fresh);
                    }

                    $this->cache()->forget($this->openKey($providerKey));
                    $this->cache()->forget($this->failuresKey($providerKey));

                    return true;
                });
            } catch (LockTimeoutException) {
                return true;
            }
        } catch (Throwable) {
            return true;
        }
    }

    public function recordSuccess(string $providerKey): void
    {
        try {
            $this->underLifecycleLock($providerKey, function () use ($providerKey): void {
                $this->cache()->forget($this->failuresKey($providerKey));
                $this->cache()->forget($this->openKey($providerKey));
            });
        } catch (LockTimeoutException) {
        } catch (Throwable) {
        }
    }

    public function recordFailure(string $providerKey): void
    {
        try {
            $this->underLifecycleLock($providerKey, function () use ($providerKey): void {
                $cache = $this->cache();
                $openedUntil = $cache->get($this->openKey($providerKey));

                if ($openedUntil !== null && ! $this->isOpen($openedUntil)) {
                    $cache->forget($this->openKey($providerKey));
                    $cache->forget($this->failuresKey($providerKey));
                }

                $key = $this->failuresKey($providerKey);
                $failures = $cache->increment($key);

                if ($failures === false) {
                    // Database/memcached increments cannot create: one
                    // long-lived store-level seed, then count. The
                    // explicit TTL keeps Repository::add on the atomic
                    // store path instead of its get+put fallback.
                    $cache->add($key, 0, CarbonInterval::days(30));
                    $failures = $cache->increment($key);
                }

                $failures = (int) $failures;

                if ($failures >= $this->threshold()) {
                    $cache->put($this->openKey($providerKey), Carbon::now()->getTimestamp() + $this->cooldown(), CarbonInterval::days(30));

                    Log::warning('Prayer provider circuit opened after consecutive failures.', [
                        'provider' => $providerKey,
                        'failures' => $failures,
                        'cooldown' => $this->cooldown(),
                    ]);
                }
            });
        } catch (LockTimeoutException) {
        } catch (Throwable) {
        }
    }

    /**
     * @return array{failures: int, open: bool}
     */
    public function state(string $providerKey): array
    {
        try {
            $openedUntil = $this->cache()->get($this->openKey($providerKey));

            return [
                'failures' => (int) $this->cache()->get($this->failuresKey($providerKey), 0),
                'open' => $this->isOpen($openedUntil),
            ];
        } catch (Throwable) {
            return ['failures' => 0, 'open' => false];
        }
    }

    private function isOpen(mixed $openedUntil): bool
    {
        return is_numeric($openedUntil) && (int) $openedUntil > Carbon::now()->getTimestamp();
    }

    private function underLifecycleLock(string $providerKey, callable $transition): mixed
    {
        $store = $this->cache()->getStore();

        if (! $store instanceof LockProvider) {
            return $transition();
        }

        return $store->lock($this->prefix().":breaker:{$providerKey}:lifecycle", 10)->block(5, $transition);
    }

    public function threshold(): int
    {
        return max(1, (int) config('prayer.breaker.threshold', 5));
    }

    public function cooldown(): int
    {
        return max(1, (int) config('prayer.breaker.cooldown', 300));
    }

    private function failuresKey(string $providerKey): string
    {
        return $this->prefix().":breaker:{$providerKey}:failures";
    }

    private function openKey(string $providerKey): string
    {
        return $this->prefix().":breaker:{$providerKey}:open";
    }

    private function prefix(): string
    {
        return (string) config('prayer.cache.prefix', 'prayer:v3');
    }

    private function cache(): CacheRepository
    {
        /** @var string|null $store */
        $store = config('prayer.cache.store');

        return Cache::store($store);
    }
}
