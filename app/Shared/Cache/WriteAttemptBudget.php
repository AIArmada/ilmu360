<?php

declare(strict_types=1);

namespace App\Shared\Cache;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;

final class WriteAttemptBudget
{
    public function consume(string $key, int $maxAttempts, int $decaySeconds): ?int
    {
        $storeName = config('cache.limiter');
        $store = Cache::store(is_string($storeName) ? $storeName : null);
        $limiter = new RateLimiter($store);

        /** @var int|null $retryAfter */
        $retryAfter = $store->lock($key.':lock', 10)->block(3, static function () use ($limiter, $key, $maxAttempts, $decaySeconds): ?int {
            if ($limiter->tooManyAttempts($key, $maxAttempts)) {
                return max(1, $limiter->availableIn($key));
            }

            $limiter->hit($key, $decaySeconds);

            return null;
        });

        return $retryAfter;
    }
}
