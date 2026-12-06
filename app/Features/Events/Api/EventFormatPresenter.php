<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use AIArmada\Events\Data\EventFormat;

final readonly class EventFormatPresenter
{
    public static function label(?EventFormat $format): ?string
    {
        return match ($format) {
            EventFormat::InPerson => __('Physical'),
            EventFormat::Online => __('Online'),
            EventFormat::Hybrid => __('Hybrid'),
            null => null,
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];
        foreach (EventFormat::cases() as $format) {
            $options[$format->value] = self::label($format) ?? $format->value;
        }

        return $options;
    }
}
