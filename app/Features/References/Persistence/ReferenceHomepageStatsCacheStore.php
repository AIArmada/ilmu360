<?php

declare(strict_types=1);

namespace App\Features\References\Persistence;

use App\Features\References\Api\ReferenceHomepageStats;
use App\Features\References\Models\Reference;
use App\Platform\Cache\PublicHomepageCountCache;
use App\Shared\Cache\DiscoveryCache;

final readonly class ReferenceHomepageStatsCacheStore implements ReferenceHomepageStats
{
    public function __construct(
        private DiscoveryCache $cache,
    ) {}

    public function rootReferenceCount(): int
    {
        return PublicHomepageCountCache::remember($this->cache, 'home:stats:references:active', static fn (): int => Reference::active()->root()->count('id'));
    }

    public function forgetCachedCount(): void
    {
        PublicHomepageCountCache::bust($this->cache);
    }
}
