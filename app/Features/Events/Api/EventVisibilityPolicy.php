<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use AIArmada\Events\Data\EventVisibility;

final readonly class EventVisibilityPolicy
{
    /** @return list<EventVisibility> */
    public static function cases(): array
    {
        return [EventVisibility::Public, EventVisibility::Unlisted, EventVisibility::Private];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public static function tryFrom(string $value): ?EventVisibility
    {
        $visibility = EventVisibility::tryFrom($value);

        return in_array($visibility, self::cases(), true) ? $visibility : null;
    }
}
