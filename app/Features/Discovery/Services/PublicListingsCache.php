<?php

declare(strict_types=1);

namespace App\Features\Discovery\Services;

use App\Features\Discovery\Api\PublicListingsCacheInvalidator;
use App\Features\Events\Api\EventSearchCache;
use App\Platform\Cache\PublicHomepageCountCache;
use App\Shared\Cache\DiscoveryCache;

final readonly class PublicListingsCache implements PublicListingsCacheInvalidator
{
    public function __construct(
        private EventSearchCache $eventSearchCache,
        private DiscoveryCache $cache,
    ) {}

    public function bustHomepageStats(): void
    {
        PublicHomepageCountCache::bust($this->cache);
    }

    public function bustMajlisListing(): void
    {
        $this->eventSearchCache->bust();
    }
}
