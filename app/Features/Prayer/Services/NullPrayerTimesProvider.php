<?php

declare(strict_types=1);

namespace App\Features\Prayer\Services;

use App\Features\Prayer\Api\PrayerQuery;
use App\Features\Prayer\Api\PrayerTimesDTO;
use App\Features\Prayer\Api\PrayerTimesProvider;
use App\Shared\Exceptions\ProviderUnavailable;

final class NullPrayerTimesProvider implements PrayerTimesProvider
{
    public function key(): string
    {
        return 'null';
    }

    public function supports(string $countryCode): bool
    {
        return false;
    }

    public function requiresZone(): bool
    {
        return false;
    }

    public function cacheIdentitySegment(PrayerQuery $query): string
    {
        return 'null';
    }

    public function isSourceCurrent(string $source, string $countryCode): bool
    {
        return true;
    }

    public function calcFingerprint(PrayerQuery $query): ?string
    {
        return null;
    }

    public function dailyPrayers(PrayerQuery $query): PrayerTimesDTO
    {
        throw new ProviderUnavailable('Null prayer-times provider cannot resolve times.');
    }
}
