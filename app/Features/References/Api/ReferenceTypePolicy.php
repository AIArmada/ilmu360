<?php

declare(strict_types=1);

namespace App\Features\References\Api;

use AIArmada\References\Enums\ReferenceType;

final class ReferenceTypePolicy
{
    /** @return list<ReferenceType> */
    public static function cases(): array
    {
        return [ReferenceType::Book, ReferenceType::Article, ReferenceType::Video, ReferenceType::Other];
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
