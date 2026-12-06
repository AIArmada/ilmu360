<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use AIArmada\Events\Data\EventVisibility;

final readonly class EventVisibilityPresenter
{
    public static function label(?EventVisibility $visibility): ?string
    {
        return match ($visibility) {
            EventVisibility::Public => (string) __('Awam'),
            EventVisibility::Unlisted => (string) __('Tidak Tersenarai'),
            EventVisibility::Private => (string) __('Peribadi'),
            default => null,
        };
    }

    public static function color(EventVisibility $visibility): string
    {
        return match ($visibility) {
            EventVisibility::Public => 'success',
            EventVisibility::Unlisted => 'warning',
            EventVisibility::Private => 'danger',
            default => 'gray',
        };
    }

    public static function icon(EventVisibility $visibility): string
    {
        return match ($visibility) {
            EventVisibility::Public => 'heroicon-m-globe-alt',
            EventVisibility::Unlisted => 'heroicon-m-eye-slash',
            EventVisibility::Private => 'heroicon-m-lock-closed',
            default => 'heroicon-m-question-mark-circle',
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (EventVisibilityPolicy::cases() as $visibility) {
            $options[$visibility->value] = self::label($visibility) ?? $visibility->value;
        }

        return $options;
    }
}
