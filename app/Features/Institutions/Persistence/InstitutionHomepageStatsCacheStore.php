<?php

declare(strict_types=1);

namespace App\Features\Institutions\Persistence;

use App\Features\Institutions\Api\InstitutionHomepageStats;
use App\Features\Institutions\Models\Institution;
use App\Platform\Cache\PublicHomepageCountCache;
use App\Shared\Cache\DiscoveryCache;

final readonly class InstitutionHomepageStatsCacheStore implements InstitutionHomepageStats
{
    public function __construct(
        private DiscoveryCache $cache,
    ) {}

    public function activeInstitutionCount(): int
    {
        return PublicHomepageCountCache::remember($this->cache, 'home:stats:institutions:active', static fn (): int => Institution::active()->count('id'));
    }

    public function forgetCachedCount(): void
    {
        PublicHomepageCountCache::bust($this->cache);
    }
}
