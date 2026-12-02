<?php

declare(strict_types=1);

namespace App\Features\Events\Persistence;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final readonly class EventMediaExtractionCacheStore
{
    /**
     * @param  Closure(): array<string, mixed>  $resolver
     * @return array<string, mixed>
     */
    public function remember(string $identity, Closure $resolver): array
    {
        $ttl = max(1, (int) config('ai.features.event_media_extraction.cache_ttl_seconds', 900));

        $key = 'event-media-extraction:'.$identity;
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $lock = Cache::lock($key.':fill', 600);

        try {
            $lock->block(3);
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('AI media extraction is already in progress. Retry shortly.', previous: $exception);
        }

        try {
            /** @var array<string, mixed> $result */
            $result = Cache::remember($key, $ttl, $resolver);

            return $result;
        } finally {
            $lock->release();
        }
    }
}
