<?php

declare(strict_types=1);

namespace App\Features\Ai\Support;

final class AiBudgetAmount
{
    private const int SCALE = 100_000_000;

    private const int MAX_UNITS = 99_999_999_999_999;

    public static function reservationCost(?float $cost): ?float
    {
        if ($cost === null || ! is_finite($cost) || $cost < 0 || $cost >= 1_000_000) {
            return null;
        }

        $units = (int) floor($cost * self::SCALE);

        if ($units / self::SCALE < $cost) {
            $units++;
        }

        return $units <= self::MAX_UNITS ? $units / self::SCALE : null;
    }
}
