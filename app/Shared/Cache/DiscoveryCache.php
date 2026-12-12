<?php

declare(strict_types=1);

namespace App\Shared\Cache;

use Closure;

interface DiscoveryCache
{
    public function version(string $versionKey): string;

    public function existingVersion(string $versionKey): ?string;

    public function bump(string $versionKey): string;

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $resolver
     * @param  (Closure(TValue): ?int)|null  $validUntil  Exclusive UTC Unix-second boundary; null means no known transition.
     * @return TValue
     */
    public function remember(string $versionKey, string $key, int $ttlSeconds, Closure $resolver, ?Closure $validUntil = null): mixed;

    /**
     * @param  Closure(): int  $resolver
     */
    public function rememberInt(string $versionKey, string $key, int $ttlSeconds, Closure $resolver): int;

    /** @param Closure(): bool $resolver */
    public function refreshBoolObservation(string $versionKey, string $key, int $ttl, Closure $resolver): bool;

    public function forget(string $key): void;

    public function resetRequestMemo(): void;
}
