<?php

declare(strict_types=1);

namespace App\Features\Persons\Persistence;

use App\Features\Persons\Api\PersonHomepageStats;
use App\Features\Persons\Models\Person;
use App\Platform\Cache\PublicHomepageCountCache;
use App\Shared\Cache\DiscoveryCache;

final readonly class PersonHomepageStatsCacheStore implements PersonHomepageStats
{
    public function __construct(
        private DiscoveryCache $cache,
    ) {}

    public function activePersonCount(): int
    {
        return PublicHomepageCountCache::remember($this->cache, 'home:stats:persons:active', static fn (): int => Person::active()->count('id'));
    }

    public function forgetCachedCount(): void
    {
        PublicHomepageCountCache::bust($this->cache);
    }
}
