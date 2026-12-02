<?php

declare(strict_types=1);

namespace App\Features\Events\Persistence;

use Closure;
use Illuminate\Support\Facades\Cache;

final readonly class EventMediaExtractionCacheStore
{
    /**
     * @param  Closure(): array<string, mixed>  $resolver
     * @return array<string, mixed>
     */
    public function remember(string $identity, Closure $resolver): array
    {
        $key = 'event-media-extraction:'.$identity;
        $ttl = max(1, (int) config('ai.features.event_media_extraction.cache_ttl_seconds', 900));

        /** @var array<string, mixed> $result */
        $result = Cache::remember($key, $ttl, $resolver);

        return $result;
    }
}
