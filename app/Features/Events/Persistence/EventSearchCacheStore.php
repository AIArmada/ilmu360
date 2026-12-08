<?php

declare(strict_types=1);

namespace App\Features\Events\Persistence;

use AIArmada\CommerceSupport\Support\OwnerContext;
use App\Features\Events\Api\DefaultEventSearchCacheResult;
use App\Features\Events\Api\EventSearchCache;
use App\Shared\Cache\DiscoveryCache;
use Closure;
use Illuminate\Database\Eloquent\Model;

final readonly class EventSearchCacheStore implements EventSearchCache
{
    public function __construct(
        private DiscoveryCache $cache,
    ) {}

    /**
     * @param  Closure(): array{ids: list<string>, total: int}  $resolver
     */
    public function rememberDefaultSearch(string $scopeKey, Closure $resolver): DefaultEventSearchCacheResult
    {
        /** @var array{ids: list<string>, total: int} $payload */
        $payload = $this->rememberGlobal(
            "default_events_search:{$scopeKey}",
            (int) config('discovery.cache.ttls.default_schedule', 60),
            $resolver,
        );

        return new DefaultEventSearchCacheResult(
            ids: $payload['ids'],
            total: $payload['total'],
        );
    }

    /**
     * @param  Closure(): array{rows: list<array{event_id: string, occurrence_id: string}>, total: int, valid_until: ?int}  $resolver
     * @return array{rows: list<array{event_id: string, occurrence_id: string}>, total: int, valid_until: ?int}
     */
    public function rememberDefaultSchedulePage(string $scopeKey, Closure $resolver): array
    {
        /** @var array{rows: list<array{event_id: string, occurrence_id: string}>, total: int, valid_until: ?int} $payload */
        $payload = $this->rememberGlobal(
            "default_schedule_page:{$scopeKey}",
            (int) config('discovery.cache.ttls.default_schedule', 60),
            $resolver,
            static fn (array $page): ?int => $page['valid_until'],
        );

        return $payload;
    }

    /**
     * @param  Closure(): array{rows: list<array{event_id: string, occurrence_id: string}>, valid_until: ?int}  $resolver
     * @return list<array{event_id: string, occurrence_id: string}>
     */
    public function rememberHomepageFeatured(Closure $resolver): array
    {
        /** @var array{rows: list<array{event_id: string, occurrence_id: string}>, valid_until: ?int} $payload */
        $payload = $this->rememberGlobal(
            'homepage_featured_occurrences',
            (int) config('discovery.cache.ttls.homepage_featured', 120),
            $resolver,
            static fn (array $selection): ?int => $selection['valid_until'],
        );

        return $payload['rows'];
    }

    public function bust(): void
    {
        $this->cache->bump($this->versionKey());
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $resolver
     * @param  (Closure(TValue): ?int)|null  $validUntil
     * @return TValue
     */
    private function rememberGlobal(string $key, int $ttlSeconds, Closure $resolver, ?Closure $validUntil = null): mixed
    {
        if (OwnerContext::resolve() instanceof Model) {
            return $resolver();
        }

        return $this->cache->remember($this->versionKey(), $key, $ttlSeconds, $resolver, $validUntil);
    }

    private function versionKey(): string
    {
        $configured = config('discovery.cache.versions.events_schedule', 'discovery:v:events:schedule');

        return is_string($configured) && $configured !== '' ? $configured : 'discovery:v:events:schedule';
    }
}
