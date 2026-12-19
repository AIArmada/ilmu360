<?php

declare(strict_types=1);

namespace App\Features\Prayer\Persistence;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class PrayerZoneMemo
{
    public function get(float $latitude, float $longitude): ?string
    {
        try {
            $zone = $this->cache()->get($this->memoKey($latitude, $longitude));
        } catch (Throwable) {
            return null;
        }

        return is_string($zone) && $zone !== '' ? $zone : null;
    }

    public function remember(float $latitude, float $longitude, string $zone): void
    {
        try {
            $this->cache()->put($this->memoKey($latitude, $longitude), strtoupper($zone), now()->addDays(30));
        } catch (Throwable) {
        }
    }

    public function forget(float $latitude, float $longitude): void
    {
        try {
            $this->cache()->forget($this->memoKey($latitude, $longitude));
        } catch (Throwable) {
        }
    }

    private function memoKey(float $latitude, float $longitude): string
    {
        $prefix = (string) config('prayer.cache.prefix', 'prayer:v3');

        return sprintf('%s:gps-memo:%.7F:%.7F', $prefix, $latitude, $longitude);
    }

    private function cache(): Repository
    {
        /** @var string|null $store */
        $store = config('prayer.cache.store');

        return Cache::store($store);
    }
}
