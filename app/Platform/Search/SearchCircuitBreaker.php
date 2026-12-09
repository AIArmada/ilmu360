<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

final readonly class SearchCircuitBreaker
{
    private const string FAILURES_KEY = 'search_circuit_failures';

    private const string OPENED_AT_KEY = 'search_circuit_opened_at';

    public function isOpen(): bool
    {
        $openedAt = $this->store()->get(self::OPENED_AT_KEY);

        if (! is_int($openedAt)) {
            return false;
        }

        return now()->timestamp < $openedAt + $this->cooldownSeconds();
    }

    public function recordFailure(): void
    {
        $store = $this->store();
        $failures = $store->get(self::FAILURES_KEY);
        $count = (is_int($failures) ? $failures : 0) + 1;

        $store->put(self::FAILURES_KEY, $count, $this->windowSeconds());

        if ($count >= $this->failureThreshold()) {
            $store->put(self::OPENED_AT_KEY, now()->timestamp, $this->cooldownSeconds());
        }
    }

    public function recordSuccess(): void
    {
        $store = $this->store();
        $store->forget(self::FAILURES_KEY);
        $store->forget(self::OPENED_AT_KEY);
    }

    private function failureThreshold(): int
    {
        $configured = (int) config('discovery.search.circuit_failure_threshold', 3);

        return $configured < 1 ? PHP_INT_MAX : $configured;
    }

    private function cooldownSeconds(): int
    {
        return max(1, (int) config('discovery.search.circuit_cooldown_seconds', 120));
    }

    private function windowSeconds(): int
    {
        return max(1, (int) config('discovery.search.circuit_window_seconds', 300));
    }

    private function store(): Repository
    {
        $store = config('discovery.cache.store');

        return is_string($store) && $store !== ''
            ? Cache::store($store)
            : Cache::store();
    }
}
