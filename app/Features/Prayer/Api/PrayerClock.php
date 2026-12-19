<?php

declare(strict_types=1);

namespace App\Features\Prayer\Api;

use Carbon\CarbonImmutable;
use Throwable;

final readonly class PrayerClock
{
    public static function parseWallClock(mixed $clock, string $date, string $timezone): ?CarbonImmutable
    {
        if (! is_string($clock) || preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', trim($clock), $matches) !== 1) {
            return null;
        }

        $hour = (int) $matches[1];
        $minute = (int) $matches[2];

        if ($hour > 23 || $minute > 59 || (int) ($matches[3] ?? 0) > 59) {
            return null;
        }

        try {
            return CarbonImmutable::parse($date, $timezone)->setTime($hour, $minute)->setTimezone('UTC');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Parses one absolute provider datetime into a UTC anchor.
     *
     * Syntax is strict — full date plus time with an optional offset —
     * so relative text (`tomorrow`, `+1 day`) never sneaks through
     * Carbon's parser. An explicit offset wins; the fallback timezone
     * applies only when the provider omits it. The instant's LOCAL date
     * must be the row's prayer day: UTC crossover is fine, a wrong-day
     * stamp is not. Isha alone may land on the next local day
     * (post-midnight in extreme latitudes).
     */
    public static function parseAbsoluteDatetime(mixed $iso, string $date, string $timezone, bool $allowNextDay = false): ?CarbonImmutable
    {
        if (! is_string($iso)) {
            return null;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2}))?(?:\.\d+)?(Z|[+-]\d{2}:?\d{2})?$/', trim($iso), $matches) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if (! checkdate($month, $day, $year)
            || (int) $matches[4] > 23
            || (int) $matches[5] > 59
            || ((int) ($matches[6] ?? 0)) > 59) {
            return null;
        }

        try {
            $instant = CarbonImmutable::parse(trim($iso), $timezone);
        } catch (Throwable) {
            return null;
        }

        return self::isOnPrayerDay($instant, $date, $timezone, $allowNextDay)
            ? $instant->setTimezone('UTC')
            : null;
    }

    public static function isOnPrayerDay(CarbonImmutable $instant, string $date, string $timezone, bool $allowNextDay = false): bool
    {
        try {
            $local = $instant->setTimezone($timezone);

            if ($local->format('Y-m-d') === $date) {
                return true;
            }

            return $allowNextDay
                && $local->format('Y-m-d') === CarbonImmutable::parse($date, $timezone)->addDay()->format('Y-m-d')
                && (int) $local->format('H') < 6;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, CarbonImmutable>  $timesUtc
     */
    public static function isIshaAfterMaghrib(array $timesUtc): bool
    {
        $isha = $timesUtc['isha'] ?? null;
        $maghrib = $timesUtc['maghrib'] ?? null;

        if (! $isha instanceof CarbonImmutable || ! $maghrib instanceof CarbonImmutable) {
            return true;
        }

        return ! $isha->lessThan($maghrib);
    }

    /**
     * @param  array<string, CarbonImmutable>  $timesUtc
     */
    public static function isRowOnPrayerDay(array $timesUtc, string $date, string $timezone): bool
    {
        foreach ($timesUtc as $key => $instant) {
            if (! self::isOnPrayerDay($instant, $date, $timezone, $key === 'isha')) {
                return false;
            }
        }

        return self::isIshaAfterMaghrib($timesUtc);
    }

    /**
     * Rolls a clock-derived isha past midnight using row chronology: an
     * isha before maghrib on the same attached day belongs to the next
     * local day. The rollover is calendar arithmetic in the provider
     * timezone — adding 24 hours to the UTC instant would shift the
     * wall clock across a DST transition. Callers apply this to
     * clock-attached isha only — day-validated absolute stamps keep
     * whatever date they carry.
     *
     * @return ($isha is CarbonImmutable ? CarbonImmutable : null)
     */
    public static function rollOvernightIsha(?CarbonImmutable $isha, ?CarbonImmutable $maghrib, string $timezone): ?CarbonImmutable
    {
        if (! $isha instanceof CarbonImmutable || ! $maghrib instanceof CarbonImmutable) {
            return $isha;
        }

        if (! $isha->lessThan($maghrib)) {
            return $isha;
        }

        try {
            $local = $isha->setTimezone($timezone);
            $nextDay = CarbonImmutable::parse($local->format('Y-m-d'), $timezone)->addDay();

            return $nextDay->setTime($local->hour, $local->minute, $local->second)->setTimezone('UTC');
        } catch (Throwable) {
            return $isha->addDay();
        }
    }
}
