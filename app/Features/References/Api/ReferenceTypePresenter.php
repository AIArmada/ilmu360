<?php

declare(strict_types=1);

namespace App\Features\References\Api;

use AIArmada\References\Enums\ReferenceType;

final readonly class ReferenceTypePresenter
{
    public static function label(?ReferenceType $type): ?string
    {
        return match ($type) {
            ReferenceType::Book => (string) __('Book'),
            ReferenceType::Article => (string) __('Article'),
            ReferenceType::Video => (string) __('Video'),
            ReferenceType::Other => (string) __('Other'),
            default => null,
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (ReferenceTypePolicy::cases() as $type) {
            $options[$type->value] = self::label($type) ?? $type->value;
        }

        return $options;
    }
}
