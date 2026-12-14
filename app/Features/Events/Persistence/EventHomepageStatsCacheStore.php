<?php

declare(strict_types=1);

namespace App\Features\Events\Persistence;

use App\Features\Events\Api\EventHomepageStats;
use App\Features\Events\Models\Event;
use App\Platform\Cache\PublicHomepageCountCache;
use App\Shared\Cache\DiscoveryCache;

final readonly class EventHomepageStatsCacheStore implements EventHomepageStats
{
    public function __construct(
        private DiscoveryCache $cache,
    ) {}

    public function activeEventCount(): int
    {
        return PublicHomepageCountCache::remember($this->cache, 'home:stats:events:active', static fn (): int => Event::active()->count('id'));
    }

    public function forgetCachedCount(): void
    {
        PublicHomepageCountCache::bust($this->cache);
    }
}
