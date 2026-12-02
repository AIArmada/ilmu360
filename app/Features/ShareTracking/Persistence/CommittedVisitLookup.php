<?php

declare(strict_types=1);

namespace App\Features\ShareTracking\Persistence;

use AIArmada\Affiliates\Features\Attribution\Models\AffiliateTouchpoint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

final readonly class CommittedVisitLookup
{
    public function exists(string $browserKey, string $linkId, string $url): bool
    {
        $minutes = (int) config('share-tracking.visit_dedupe_minutes', 5);
        $query = AffiliateTouchpoint::query()->useWritePdo()
            ->where('visitor_key', $browserKey)
            ->where('affiliate_link_id', $linkId)
            ->where('touchpoint_type', 'visit')
            ->where('url', $url)
            ->where('touched_at', '>=', now()->subMinutes($minutes));

        $store = config('share-tracking.visit_cache_store');

        if (! is_string($store) || $store === '' || $minutes <= 0) {
            return $query->exists();
        }

        $key = 'share:committed-visit:'.hash('sha256', serialize([$browserKey, $linkId, $url]));
        $hint = null;

        try {
            $hint = Cache::store($store)->get($key);
        } catch (Throwable) {
        }

        if (is_string($hint) && Str::isUuid($hint) && (clone $query)->whereKey($hint)->exists()) {
            return true;
        }

        $record = $query->orderByDesc('touched_at')->first(['id', 'touched_at']);

        if ($record === null) {
            return false;
        }

        $id = (string) $record->getKey();
        $touchedAt = $record->touched_at;

        if ($touchedAt === null) {
            return true;
        }

        $expiresAt = $touchedAt->copy()->addMinutes($minutes);
        $connection = $record->getConnection();
        $publish = static function () use ($store, $key, $id, $expiresAt): void {
            if ($expiresAt->isPast()) {
                return;
            }

            try {
                Cache::store($store)->put($key, $id, $expiresAt);
            } catch (Throwable) {
            }
        };

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($publish);
        } else {
            $publish();
        }

        return true;
    }
}
