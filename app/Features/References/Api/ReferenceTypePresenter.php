<?php

declare(strict_types=1);

namespace App\Features\References\Api;

use AIArmada\References\Enums\ReferenceType;

final readonly class ReferenceTypePresenter
{
    public static function label(?ReferenceType $type): ?string
    {
        return match ($type) {
            ReferenceType::Book => __('Book'),
            ReferenceType::Article => __('Article'),
            ReferenceType::Video => __('Video'),
            ReferenceType::Other => __('Other'),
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
