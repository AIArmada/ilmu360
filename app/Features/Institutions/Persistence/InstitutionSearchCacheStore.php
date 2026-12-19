<?php

declare(strict_types=1);

namespace App\Features\Institutions\Persistence;

use App\Features\Institutions\Api\InstitutionSearchCache;
use App\Platform\Cache\PublicDirectorySearchCache;
use App\Shared\Cache\DiscoveryCache;
use Closure;

/**
 * Public institution-search cache store.
 */
final readonly class InstitutionSearchCacheStore implements InstitutionSearchCache
{
    public function __construct(
        private DiscoveryCache $cache,
    ) {}

    /**
     * @param  Closure(): list<string>  $resolve
     * @return list<string>
     */
    public function rememberPublicSearchIds(string $normalizedSearch, Closure $resolve): array
    {
        return PublicDirectorySearchCache::remember($this->cache, $this->versionKey(), 'institution_search_public', $normalizedSearch, $resolve);
    }

    /**
     * @param  Closure(): list<string>  $resolve
     * @return list<string>
     */
    public function rememberPublicFuzzySearchIds(string $normalizedSearch, Closure $resolve): array
    {
        return PublicDirectorySearchCache::remember($this->cache, $this->versionKey(), 'institution_search_public_fuzzy', $normalizedSearch, $resolve);
    }

    public function bumpPublicSearchVersion(): void
    {
        $this->cache->bump($this->versionKey());
    }

    private function versionKey(): string
    {
        $configured = config('discovery.cache.versions.institutions_search', 'discovery:v:institutions:search');

        return is_string($configured) && $configured !== '' ? $configured : 'discovery:v:institutions:search';
    }
}
