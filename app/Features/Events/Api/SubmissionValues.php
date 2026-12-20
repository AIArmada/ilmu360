<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

use BackedEnum;

final readonly class SubmissionValues
{
    public static function enumValue(mixed $value, string $default = ''): string
    {
        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return $default;
    }

    public static function prefixedKey(string $field, string $validationKeyPrefix = ''): string
    {
        return $validationKeyPrefix === '' ? $field : $validationKeyPrefix.$field;
    }
}
