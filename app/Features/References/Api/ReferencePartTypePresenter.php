<?php

declare(strict_types=1);

namespace App\Features\References\Api;

use AIArmada\References\Enums\ReferencePartType;

final readonly class ReferencePartTypePresenter
{
    public static function label(ReferencePartType $type): string
    {
        return match ($type) {
            ReferencePartType::Volume => __('Jilid'),
            ReferencePartType::Juz => __('Juz'),
            ReferencePartType::Surah => __('Surah'),
            ReferencePartType::Chapter => __('Bab'),
            ReferencePartType::Section => __('Bahagian'),
            ReferencePartType::Page => __('Halaman'),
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
