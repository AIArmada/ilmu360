<?php

declare(strict_types=1);

namespace App\Features\Prayer\Api;

use App\Shared\Exceptions\ProviderUnavailable;

interface MonthlyPrayerTimesProvider extends PrayerTimesProvider
{
    /**
     * @return array<string, PrayerTimesDTO> date Y-m-d => DTO
     *
     * @throws ProviderUnavailable
     */
    public function monthlyPrayers(PrayerQuery $query): array;
}
