<?php

declare(strict_types=1);

namespace App\Features\Prayer\Api;

use AIArmada\Events\Data\EventFormat;
use BackedEnum;

final readonly class PrayerTargetSelector
{
    /**
     * @return array{0: string|null, 1: string|null}
     */
    public static function forOnline(?string $organizerKind, ?string $organizerId): array
    {
        return [$organizerKind === 'institution' ? $organizerId : null, null];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    public static function forSave(
        mixed $eventFormat,
        ?string $organizerKind,
        ?string $organizerId,
        ?string $institutionId,
        ?string $venueId,
    ): array {
        $format = $eventFormat instanceof BackedEnum ? $eventFormat->value : $eventFormat;

        if ($format === EventFormat::Online->value) {
            return self::forOnline($organizerKind, $organizerId);
        }

        return [$institutionId, $venueId];
    }
}
