<?php

namespace App\Features\Prayer\Api;

enum PrayerOffset: string
{
    case Before30 = 'before_30';
    case Before15 = 'before_15';
    case Immediately = 'immediately';
    case After15 = 'after_15';
    case After30 = 'after_30';
    case After45 = 'after_45';
    case After60 = 'after_60';

    public function label(): string
    {
        $key = "prayer.offset.{$this->value}";
        $translated = __($key);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Before30 => '30 minit sebelum',
            self::Before15 => '15 minit sebelum',
            self::Immediately => 'Sejurus selepas',
            self::After15 => '15 minit selepas',
            self::After30 => '30 minit selepas',
            self::After45 => '45 minit selepas',
            self::After60 => '1 jam selepas',
        };
    }

    public static function fromMinutes(int $signedMinutes): self
    {
        foreach (self::cases() as $case) {
            if ($case->minutes() === $signedMinutes) {
                return $case;
            }
        }

        $closest = self::cases()[0];
        $closestDistance = abs($signedMinutes - $closest->minutes());

        foreach (self::cases() as $case) {
            $distance = abs($signedMinutes - $case->minutes());

            if ($distance < $closestDistance) {
                $closest = $case;
                $closestDistance = $distance;
            }
        }

        return $closest;
    }

    public function minutes(): int
    {
        return match ($this) {
            self::Before30 => -30,
            self::Before15 => -15,
            self::Immediately => 5,
            self::After15 => 15,
            self::After30 => 30,
            self::After45 => 45,
            self::After60 => 60,
        };
    }

    public function displayText(PrayerReference $prayer): string
    {
        $prayerLabel = $prayer->label();
        $key = "prayer.display.{$this->value}";
        $translated = __($key, ['prayer' => $prayerLabel]);

        if ($translated !== $key) {
            return $translated;
        }

        return match ($this) {
            self::Before30 => "30 minit sebelum {$prayerLabel}",
            self::Before15 => "15 minit sebelum {$prayerLabel}",
            self::Immediately => "Selepas {$prayerLabel}",
            self::After15 => "15 minit selepas {$prayerLabel}",
            self::After30 => "30 minit selepas {$prayerLabel}",
            self::After45 => "45 minit selepas {$prayerLabel}",
            self::After60 => "1 jam selepas {$prayerLabel}",
        };
    }
}
