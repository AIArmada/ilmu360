<?php

declare(strict_types=1);

namespace App\Features\References\Api;

use AIArmada\References\Enums\ReferencePartType;

final readonly class ReferencePartTypePresenter
{
    public static function label(ReferencePartType $type): string
    {
        return match ($type) {
            ReferencePartType::Volume => (string) __('Jilid'),
            ReferencePartType::Juz => (string) __('Juz'),
            ReferencePartType::Surah => (string) __('Surah'),
            ReferencePartType::Chapter => (string) __('Bab'),
            ReferencePartType::Section => (string) __('Bahagian'),
            ReferencePartType::Page => (string) __('Halaman'),
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        $options = [];

        foreach (ReferencePartType::cases() as $type) {
            $options[$type->value] = self::label($type);
        }

        return $options;
    }
}
