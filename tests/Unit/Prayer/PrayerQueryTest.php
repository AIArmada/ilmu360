<?php

declare(strict_types=1);

use App\Features\Prayer\Api\PrayerQuery;

it('normalizes the country code', function () {
    $query = new PrayerQuery('my', '2026-10-15', 'Asia/Kuala_Lumpur');

    expect($query->countryCode)->toBe('MY');
});

it('rejects a non-ISO2 country code', function () {
    new PrayerQuery('MYS', '2026-10-15', 'Asia/Kuala_Lumpur');
})->throws(InvalidArgumentException::class);

it('rejects an invalid date', function (string $date) {
    new PrayerQuery('MY', $date, 'Asia/Kuala_Lumpur');
})->with([
    'wrong shape' => ['15-10-2026'],
    'impossible day' => ['2026-02-31'],
    'relative text' => ['tomorrow'],
])->throws(InvalidArgumentException::class);

it('rejects a missing timezone', function () {
    new PrayerQuery('MY', '2026-10-15', '  ');
})->throws(InvalidArgumentException::class);

it('rejects nonalphabetic ISO2 country codes', function (string $country): void {
    new PrayerQuery($country, '2026-10-15', 'UTC');
})->with(['1A', 'M.', '00'])->throws(InvalidArgumentException::class);

it('rejects nonfinite and out-of-range prayer query coordinates', function (float $latitude, float $longitude): void {
    new PrayerQuery('MY', '2026-10-15', 'UTC', $latitude, $longitude);
})->with([[91.0, 0.0], [0.0, -181.0], [INF, 0.0], [0.0, NAN]])->throws(InvalidArgumentException::class);
