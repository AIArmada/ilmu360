<?php

declare(strict_types=1);

namespace App\Shared\Cache;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class WriteAttemptBudget
{
    public function consume(string $key, int $maxAttempts, int $decaySeconds): ?int
    {
        $storeName = config('cache.limiter');
        $store = Cache::store(is_string($storeName) ? $storeName : null);
        $limiter = new RateLimiter($store);
        $backend = $store->getStore();

        if (! $backend instanceof LockProvider) {
            throw new RuntimeException('The write budget requires a cache store supporting atomic locks.');
        }

        /** @var int|null $retryAfter */
        $retryAfter = $backend->lock($key.':lock', 10)->block(3, static function () use ($limiter, $key, $maxAttempts, $decaySeconds): ?int {
            if ($limiter->tooManyAttempts($key, $maxAttempts)) {
                return max(1, $limiter->availableIn($key));
            }

            $limiter->hit($key, $decaySeconds);

            return null;
        });

        return $retryAfter;
    }
}
