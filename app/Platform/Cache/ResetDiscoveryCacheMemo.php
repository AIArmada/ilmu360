<?php

declare(strict_types=1);

namespace App\Platform\Cache;

use App\Shared\Cache\DiscoveryCache;

final class ResetDiscoveryCacheMemo
{
    public function handle(): void
    {
        app(DiscoveryCache::class)->resetRequestMemo();
    }
}
