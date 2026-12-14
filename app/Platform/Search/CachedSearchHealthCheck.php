<?php

declare(strict_types=1);

namespace App\Platform\Search;

use App\Shared\Cache\DiscoveryCache;
use App\Shared\Contracts\SearchHealthCheck;
use App\Shared\Contracts\SearchHealthProbe;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final readonly class CachedSearchHealthCheck implements SearchHealthCheck
{
    private const string VERSION_KEY = 'discovery:v:search:health';

    private const string CACHE_KEY = 'search_health_observation';

    public function __construct(
        private SearchHealthProbe $healthProbe,
        private DiscoveryCache $cache,
        private SearchCircuitBreaker $breaker,
    ) {}

    public function isAvailable(): bool
    {
        if (! $this->canObserve()) {
            return false;
        }

        try {
            $store = $this->store();
            $version = $this->cache->existingVersion(self::VERSION_KEY);

            return $version !== null
                && $store->get(self::CACHE_KEY.':'.$version) === true
                && ! $this->breaker->isOpen();
        } catch (Throwable) {
            return false;
        }
    }

    public function refresh(): bool
    {
        if (! $this->canObserve()) {
            return false;
        }

        try {
            return $this->cache->refreshBoolObservation(
                self::VERSION_KEY,
                self::CACHE_KEY,
                max(1, (int) config('discovery.cache.ttls.health_check', 45)),
                fn (): bool => $this->probeAndRecord(),
            );
        } catch (Throwable) {
            return false;
        }
    }

    public function bust(): void
    {
        $this->cache->bump(self::VERSION_KEY);
    }

    private function canObserve(): bool
    {
        $host = config('scout.typesense.client-settings.nodes.0.host');

        return $this->activeDriver() === 'typesense'
            && (bool) config('discovery.cache.enabled', true)
            && is_string($host) && trim($host) !== '';
    }

    private function store(): Repository
    {
        $store = config('discovery.cache.store');

        return is_string($store) && $store !== ''
            ? Cache::store($store)
            : Cache::store();
    }

    private function probeAndRecord(): bool
    {
        $healthy = $this->probeHealth();

        if ($healthy) {
            $this->breaker->recordSuccess();
        } else {
            $this->breaker->recordFailure();
        }

        return $healthy;
    }

    private function probeHealth(): bool
    {
        $settings = config('scout.typesense.client-settings');

        if (! is_array($settings)) {
            return false;
        }

        try {
            return $this->healthProbe->isHealthy($settings);
        } catch (Throwable) {
            Log::debug('Search health check failed');

            return false;
        }
    }

    private function activeDriver(): string
    {
        $configured = config('discovery.search.driver');

        if (is_string($configured) && trim($configured) !== '') {
            return strtolower(trim($configured));
        }

        return strtolower(trim((string) config('scout.driver')));
    }
}
