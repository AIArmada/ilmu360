<?php

declare(strict_types=1);

namespace App\Platform\Cache;

use App\Platform\Search\DiscoveryPerformance;
use App\Shared\Cache\DiscoveryCache;
use Closure;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Request-scoped, read-first versioned discovery cache backed by a configurable store.
 */
final class ManagedDiscoveryCache implements DiscoveryCache
{
    public function version(string $versionKey): string
    {
        return $this->readVersion($this->generationStore(), $versionKey);
    }

    public function existingVersion(string $versionKey): ?string
    {
        $store = $this->generationStore();
        $value = $this->pendingVersion($store, $versionKey) ?? $store->get($versionKey);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function readVersion(Repository $store, string $versionKey): string
    {
        $existing = $this->pendingVersion($store, $versionKey) ?? $store->get($versionKey);

        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $candidate = (string) Str::ulid();

        if ($this->stageVersion($store, $versionKey, $candidate)) {
            return $candidate;
        }

        if ($store->add($versionKey, $candidate)) {
            return $candidate;
        }

        $raced = $store->get($versionKey);

        if (! is_string($raced) || $raced === '') {
            throw new RuntimeException('Discovery cache generation could not be established.');
        }

        return $raced;
    }

    public function bump(string $versionKey): string
    {
        $store = $this->generationStore();
        $version = (string) Str::ulid();

        if ($this->stageVersion($store, $versionKey, $version)) {
            return $version;
        }

        if (! $store->forever($versionKey, $version)) {
            throw new RuntimeException('Discovery cache generation could not be invalidated.');
        }

        return $version;
    }

    public function remember(string $versionKey, string $key, int $ttlSeconds, Closure $resolver, ?Closure $validUntil = null): mixed
    {
        if ($ttlSeconds <= 0 || ! (bool) config('discovery.cache.enabled', true)) {
            DiscoveryPerformance::cacheOutcome('disabled');

            return $resolver();
        }

        try {
            $generations = $this->generationStore();
            $transactional = $this->generationTransactionOpen($generations);
        } catch (Throwable $exception) {
            Log::warning('Discovery generation unavailable', ['exception_type' => $exception::class]);
            DiscoveryPerformance::cacheOutcome('generation_unavailable');

            return $resolver();
        }

        if ($transactional) {
            DiscoveryPerformance::cacheOutcome('transaction_bypass');

            return $resolver();
        }

        try {
            $store = $this->store();
            $version = $this->readVersion($generations, $versionKey);
            $cacheKey = "{$key}:{$version}";
            $cached = $store->get($cacheKey);

            if ($cached !== null && $this->isTemporallyValid($cached, $validUntil)) {
                DiscoveryPerformance::cacheOutcome('hit');

                return $cached;
            }

            $lock = $store instanceof CacheRepository && $store->getStore() instanceof LockProvider
                ? $store->getStore()->lock($cacheKey.':fill', 60)
                : null;
            $acquired = $lock !== null && $lock->get();
        } catch (Throwable $exception) {
            Log::warning('Discovery cache unavailable', ['exception_type' => $exception::class]);
            DiscoveryPerformance::cacheOutcome('payload_unavailable');

            return $resolver();
        }

        if (! $acquired) {
            DiscoveryPerformance::cacheOutcome('lock_unavailable');

            return $resolver();
        }

        try {
            try {
                $cached = $store->get($cacheKey);
            } catch (Throwable $exception) {
                Log::warning('Discovery cache read failed', ['exception_type' => $exception::class]);
                DiscoveryPerformance::cacheOutcome('read_failed');

                return $resolver();
            }

            if ($cached !== null && $this->isTemporallyValid($cached, $validUntil)) {
                DiscoveryPerformance::cacheOutcome('hit');

                return $cached;
            }

            $expiresAt = now()->addSeconds($ttlSeconds);
            DiscoveryPerformance::cacheOutcome('resolver_miss');
            $value = $resolver();
            $boundary = $validUntil instanceof Closure ? $validUntil($value) : null;

            if ($boundary !== null && $boundary < $expiresAt->getTimestamp()) {
                $expiresAt = $expiresAt->setTimestamp($boundary);
            }

            try {
                if ($expiresAt->isFuture() && $generations->get($versionKey) === $version) {
                    $store->put($cacheKey, $value, $expiresAt);
                }
            } catch (Throwable $exception) {
                Log::warning('Discovery cache publication failed', ['exception_type' => $exception::class]);
            }

            return $value;
        } finally {
            try {
                $lock->release();
            } catch (Throwable $exception) {
                Log::warning('Discovery cache lock release failed', ['exception_type' => $exception::class]);
            }
        }
    }

    /**
     * @template TValue
     *
     * @param  TValue  $value
     * @param  (Closure(TValue): ?int)|null  $validUntil
     */
    private function isTemporallyValid(mixed $value, ?Closure $validUntil): bool
    {
        $boundary = $validUntil instanceof Closure ? $validUntil($value) : null;

        return $boundary === null || $boundary > now()->getTimestamp();
    }

    /** @param Closure(): bool $resolver */
    public function refreshBoolObservation(string $versionKey, string $key, int $ttl, Closure $resolver): bool
    {
        if (! (bool) config('discovery.cache.enabled', true)) {
            return false;
        }

        $generations = $this->generationStore();

        if ($this->generationTransactionOpen($generations)) {
            return false;
        }

        $store = $this->store();
        $version = $this->readVersion($generations, $versionKey);
        $key .= ':'.$version;

        if (! $store instanceof CacheRepository || ! $store->getStore() instanceof LockProvider) {
            return false;
        }

        $lock = $store->getStore()->lock($key.':probe', 15);

        if (! $lock->get()) {
            return false;
        }

        try {
            $expiresAt = now()->addSeconds($ttl);
            $healthy = $resolver();

            if (! $expiresAt->isFuture() || $generations->get($versionKey) !== $version) {
                return false;
            }

            return $store->put($key, $healthy, $expiresAt) && $healthy;
        } finally {
            $lock->release();
        }
    }

    public function rememberInt(string $versionKey, string $key, int $ttlSeconds, Closure $resolver): int
    {
        /** @var mixed $value */
        $value = $this->remember($versionKey, $key, $ttlSeconds, $resolver);

        return is_numeric($value) ? (int) $value : 0;
    }

    public function forget(string $key): void
    {
        $this->store()->forget($key);
    }

    private function store(): Repository
    {
        $storeName = config('discovery.cache.store');

        return is_string($storeName) && $storeName !== ''
            ? Cache::store($storeName)
            : Cache::store();
    }

    public static function assertValidGenerationConfiguration(): void
    {
        $storeName = (string) config('discovery.cache.generation_store', 'database');
        $storeConfig = config("cache.stores.{$storeName}");

        if (! is_array($storeConfig) || ($storeConfig['driver'] ?? null) !== 'database') {
            throw new RuntimeException("Discovery generation store [{$storeName}] must be a database cache store on the primary database connection.");
        }

        $connection = $storeConfig['connection'] ?? null;
        $primaryConnection = (string) config('database.default');

        if ($connection !== null && $connection !== $primaryConnection) {
            throw new RuntimeException("Discovery generation store [{$storeName}] must use the primary database connection [{$primaryConnection}].");
        }
    }

    private function generationStore(): Repository
    {
        self::assertValidGenerationConfiguration();

        $storeName = (string) config('discovery.cache.generation_store', 'database');
        $repository = Cache::store($storeName);

        if ($repository instanceof CacheRepository && ! $repository->getStore() instanceof DatabaseStore) {
            throw new RuntimeException("Discovery generation store [{$storeName}] must be a database cache store on the primary database connection.");
        }

        return $repository;
    }

    private function transactionalConnection(Repository $repository): ?Connection
    {
        if (! $repository instanceof CacheRepository || ! $repository->getStore() instanceof DatabaseStore) {
            return null;
        }

        $connection = $repository->getStore()->getConnection();

        return $connection instanceof Connection && $connection->transactionLevel() > 0 ? $connection : null;
    }

    private function pendingVersion(Repository $repository, string $key): ?string
    {
        $connection = $this->transactionalConnection($repository);

        if ($connection === null) {
            return null;
        }

        $value = $connection->scalar("select jsonb_extract_path_text(nullif(current_setting('ilmu360.discovery_generation_pending', true), '')::jsonb, cast(? as text))", [$key]);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function stageVersion(Repository $repository, string $key, string $version): bool
    {
        $connection = $this->transactionalConnection($repository);

        if ($connection === null) {
            return false;
        }

        $connection->scalar(
            "select set_config('ilmu360.discovery_generation_pending', (coalesce(nullif(current_setting('ilmu360.discovery_generation_pending', true), '')::jsonb, '{}'::jsonb) || jsonb_build_object(cast(? as text), cast(? as text)))::text, true)",
            [$key, $version],
        );

        return true;
    }

    public function flushTransactionalGenerations(Connection $connection): void
    {
        if ($connection->getName() !== config('database.default') || $connection->getDriverName() !== 'pgsql' || $connection->transactionLevel() !== 1) {
            return;
        }

        try {
            $pending = $connection->scalar("select nullif(current_setting('ilmu360.discovery_generation_pending', true), '')");

            if ($pending === null) {
                return;
            }

            $versions = json_decode((string) $pending, true, flags: JSON_THROW_ON_ERROR);

            if (! is_array($versions)) {
                throw new RuntimeException('Invalid pending discovery generations.');
            }

            $store = $this->generationStore();

            if ($this->transactionalConnection($store) !== $connection) {
                throw new RuntimeException('Discovery generations must commit on their writer connection.');
            }

            $connection->statement("select pg_advisory_xact_lock(hashtextextended('ilmu360.discovery.generations', 0))");
            ksort($versions, SORT_STRING);

            foreach ($versions as $key => $version) {
                if (! is_string($key) || ! is_string($version) || ! $store->forever($key, $version)) {
                    throw new RuntimeException('Discovery cache generation could not be invalidated.');
                }
            }
        } catch (Throwable $exception) {
            try {
                $pdo = $connection->getPdo();

                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable) {
                $connection->disconnect();
            }

            throw $exception;
        }
    }

    private function generationTransactionOpen(Repository $repository): bool
    {
        if (! $repository instanceof CacheRepository) {
            return false;
        }

        $store = $repository->getStore();

        return $store instanceof DatabaseStore && $store->getConnection()->transactionLevel() > 0;
    }
}
