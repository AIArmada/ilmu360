<?php

declare(strict_types=1);

namespace App\Platform\Cache;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Shared\Cache\DiscoveryCache;
use Closure;
use Illuminate\Database\Eloquent\Model;

final class PublicHomepageCountCache
{
    /** @param Closure(): int $resolver */
    public static function remember(DiscoveryCache $cache, string $key, Closure $resolver): int
    {
        if (OwnerContext::resolve() instanceof Model) {
            return $resolver();
        }

        return $cache->rememberInt(
            self::versionKey(),
            $key,
            (int) config('discovery.cache.ttls.homepage_stats', 300),
            $resolver,
        );
    }

    public static function bust(DiscoveryCache $cache): void
    {
        $cache->bump(self::versionKey());
    }

    private static function versionKey(): string
    {
        $configured = config('discovery.cache.versions.homepage_stats', 'discovery:v:homepage:stats');

        return is_string($configured) && $configured !== '' ? $configured : 'discovery:v:homepage:stats';
    }
}
