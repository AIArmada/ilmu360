<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface AccountPreferences
{
    public function read(string $accountId): AccountPreferencesSnapshot;

    /**
     * @param  list<string>  $institutionIds
     */
    public function syncPrayerInstitutions(string $accountId, PrayerType $prayerType, array $institutionIds): void;
}
