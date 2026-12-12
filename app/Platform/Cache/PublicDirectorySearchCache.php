<?php

declare(strict_types=1);

namespace App\Platform\Cache;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Shared\Cache\DiscoveryCache;
use Closure;

final class PublicDirectorySearchCache
{
    /**
     * @param  Closure(): list<string>  $resolve
     * @return list<string>
     */
    public static function remember(DiscoveryCache $cache, string $versionKey, string $keyPrefix, string $normalizedSearch, Closure $resolve): array
    {
        if (OwnerContext::resolve() instanceof \Illuminate\Database\Eloquent\Model || mb_strlen($normalizedSearch) > 200) {
            return $resolve();
        }

        /** @var list<string> $ids */
        $ids = $cache->remember(
            $versionKey,
            sprintf('%s:%s', $keyPrefix, md5($normalizedSearch)),
            (int) config('discovery.cache.ttls.search_public', 300),
            $resolve,
        );

        return $ids;
    }
}
