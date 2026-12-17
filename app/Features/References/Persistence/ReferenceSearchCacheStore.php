<?php

declare(strict_types=1);

namespace App\Features\References\Persistence;

use App\Features\References\Api\ReferenceSearchCache;
use App\Platform\Cache\PublicDirectorySearchCache;
use App\Shared\Cache\DiscoveryCache;
use Closure;

/**
 * Public reference-search cache store.
 */
final readonly class ReferenceSearchCacheStore implements ReferenceSearchCache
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
        return PublicDirectorySearchCache::remember($this->cache, $this->versionKey(), 'reference_search_public', $normalizedSearch, $resolve);
    }

    /**
     * @param  Closure(): list<string>  $resolve
     * @return list<string>
     */
    public function rememberPublicFuzzySearchIds(string $normalizedSearch, Closure $resolve): array
    {
        return PublicDirectorySearchCache::remember($this->cache, $this->versionKey(), 'reference_search_public_fuzzy', $normalizedSearch, $resolve);
    }

    public function bumpPublicSearchVersion(): void
    {
        $this->cache->bump($this->versionKey());
    }

    private function versionKey(): string
    {
        $configured = config('discovery.cache.versions.references_search', 'discovery:v:references:search');

        return is_string($configured) && $configured !== '' ? $configured : 'discovery:v:references:search';
    }
}
