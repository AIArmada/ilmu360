<?php

declare(strict_types=1);

namespace App\Platform\Search;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Shared\Contracts\SearchEngineResolver;
use App\Shared\Contracts\SearchHealthCheck;

final readonly class ScoutSearchEngineResolver implements SearchEngineResolver
{
    public function __construct(
        private SearchHealthCheck $healthCheck,
        private SearchCircuitBreaker $breaker,
    ) {}

    public function activeDriver(): string
    {
        $configured = config('discovery.search.driver');

        if (is_string($configured) && trim($configured) !== '') {
            return strtolower(trim($configured));
        }

        return strtolower(trim((string) config('scout.driver')));
    }

    public function usesScout(): bool
    {
        return in_array($this->activeDriver(), ['typesense', 'meilisearch', 'algolia', 'database'], true);
    }

    public function usesTypesense(): bool
    {
        return $this->activeDriver() === 'typesense';
    }

    public function isRemoteEngineAvailable(): bool
    {
        if (OwnerContext::resolve() instanceof \Illuminate\Database\Eloquent\Model) {
            return false;
        }

        $driver = $this->activeDriver();

        if ($driver !== strtolower(trim((string) config('scout.driver')))) {
            return false;
        }

        if ($driver === 'typesense') {
            if (! config('discovery.typesense.outbox_enabled') || ! config('discovery.typesense.enabled')) {
                return false;
            }

            return $this->healthCheck->isAvailable();
        }

        return in_array($driver, ['meilisearch', 'algolia'], true);
    }

    public function admitRemoteSearch(): ?string
    {
        if (! $this->isRemoteEngineAvailable()) {
            return null;
        }

        return $this->usesTypesense() ? $this->breaker->admitSearch() : '';
    }

    public function recordRemoteSuccess(string $admission): void
    {
        $this->breaker->recordSuccess($admission);
    }

    public function recordRemoteFailure(string $admission): void
    {
        $this->breaker->recordFailure($admission);
    }

    public function recordRemoteInvalidQuery(string $admission): void
    {
        $this->breaker->recordInvalidQuery($admission);
    }

    public function isSurfaceReady(string $surface): bool
    {
        if (! $this->usesTypesense() || OwnerContext::resolve() instanceof \Illuminate\Database\Eloquent\Model) {
            return false;
        }

        $surfaceEnum = Typesense\DiscoverySurface::tryFrom($surface);

        return $surfaceEnum !== null
            && app(Typesense\DiscoverySearchReadiness::class)->isReady($surfaceEnum);
    }

    public function resultLimit(): int
    {
        $configured = config('discovery.search.result_limit');

        if (is_numeric($configured)) {
            return max(50, (int) $configured);
        }

        return max(50, (int) (config('scout.typesense.max_total_results') ?? 250));
    }
}
