<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use App\Platform\Search\Models\DiscoverySearchAliasState;
use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Models\DiscoverySearchStatus;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

final readonly class DiscoverySearchReadiness
{
    private const string KEY_PREFIX = 'discovery:typesense:readiness:';

    public function __construct(
        private DiscoveryTypesenseClient $client,
        private DiscoveryDocumentProvider $provider,
    ) {}

    public function isReady(DiscoverySurface $surface): bool
    {
        try {
            $payload = $this->store()->get(self::KEY_PREFIX.$surface->value);
        } catch (Throwable) {
            return false;
        }

        return is_array($payload)
            && ($payload['ready'] ?? false) === true
            && is_int($payload['expires_at'] ?? null)
            && $payload['expires_at'] > now()->timestamp;
    }

    /**
     * @return array<string, bool>
     */
    public function refreshAll(): array
    {
        $results = [];

        try {
            $healthy = $this->client->isHealthy();
        } catch (Throwable) {
            $healthy = false;
        }

        foreach (DiscoverySurface::all() as $surface) {
            if (! $healthy) {
                $results[$surface->value] = $this->storeNotReady($surface);

                continue;
            }

            $results[$surface->value] = $this->refreshSurface($surface, true);
        }

        return $results;
    }

    public function invalidate(DiscoverySurface $surface): void
    {
        $this->store()->forget(self::KEY_PREFIX.$surface->value);
    }

    private function storeNotReady(DiscoverySurface $surface): bool
    {
        $ttl = max(1, (int) config('discovery.typesense.readiness_ttl_seconds', 90));

        try {
            $this->store()->put(self::KEY_PREFIX.$surface->value, [
                'ready' => false,
                'checked_at' => (int) now()->timestamp,
                'expires_at' => (int) now()->timestamp + $ttl,
            ], $ttl);
        } catch (Throwable) {
        }

        return false;
    }

    public function refreshSurface(DiscoverySurface $surface, bool $healthy = false): bool
    {
        $ready = $this->evaluate($surface, $healthy);
        $ttl = max(1, (int) config('discovery.typesense.readiness_ttl_seconds', 90));

        try {
            $this->store()->put(self::KEY_PREFIX.$surface->value, [
                'ready' => $ready,
                'checked_at' => (int) now()->timestamp,
                'expires_at' => (int) now()->timestamp + $ttl,
            ], $ttl);
        } catch (Throwable) {
        }

        return $ready;
    }

    public function evaluate(DiscoverySurface $surface, bool $healthy = false): bool
    {
        try {
            if (! $healthy && ! $this->client->isHealthy()) {
                return false;
            }

            $alias = $this->client->retrieveAlias($surface->alias());

            if ($alias === null) {
                return false;
            }

            $collectionName = is_string($alias['collection_name'] ?? null) ? $alias['collection_name'] : $surface->alias();
            $state = DiscoverySearchAliasState::query()->where('surface', $surface->value)->first();
            if ($state !== null && ($state->rolled_back_at !== null || $state->current_collection !== $collectionName)) {
                return false;
            }

            $collection = $this->client->retrieveCollection($collectionName);

            if ($collection === null || ! $this->schemaMatches($surface, $collection)) {
                return false;
            }

            return $this->lagWithinThreshold($surface);
        } catch (Throwable) {
            return false;
        }
    }

    public function lagSeconds(DiscoverySurface $surface): ?int
    {
        if (! Schema::hasTable('discovery_search_outbox')) {
            return null;
        }

        $oldest = DiscoverySearchOutbox::query()
            ->where('surface', $surface->value)
            ->whereIn('status', [DiscoverySearchStatus::Pending, DiscoverySearchStatus::Retrying, DiscoverySearchStatus::Processing])
            ->oldest('created_at')
            ->first();

        if ($oldest === null || $oldest->created_at === null) {
            return 0;
        }

        return max(0, (int) now()->timestamp - (int) $oldest->created_at->timestamp);
    }

    private function lagWithinThreshold(DiscoverySurface $surface): bool
    {
        if (! Schema::hasTable('discovery_search_outbox')) {
            return false;
        }

        $failed = DiscoverySearchOutbox::query()
            ->where('surface', $surface->value)
            ->where('status', DiscoverySearchStatus::Failed)
            ->exists();

        if ($failed) {
            return false;
        }

        $lag = $this->lagSeconds($surface);

        return $lag !== null && $lag <= max(0, (int) config('discovery.typesense.lag_threshold_seconds', 300));
    }

    /**
     * @param  array<string, mixed>  $collection
     */
    private function schemaMatches(DiscoverySurface $surface, array $collection): bool
    {
        $fields = $collection['fields'] ?? null;

        if (! is_array($fields) || $fields === []) {
            return false;
        }

        $actual = [];

        foreach ($fields as $field) {
            if (is_array($field) && is_string($field['name'] ?? null)) {
                $actual[$field['name']] = (string) ($field['type'] ?? '');
            }
        }

        return array_all($this->provider->fieldTypes($surface), fn ($type, $name) => $name === 'id' || ($actual[$name] ?? null) === $type);
    }

    private function store(): Repository
    {
        $store = config('discovery.cache.store');

        return is_string($store) && $store !== ''
            ? Cache::store($store)
            : Cache::store();
    }
}
