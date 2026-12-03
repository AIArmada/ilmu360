<?php

declare(strict_types=1);

namespace App\Shared\Auth;

use Illuminate\Support\Str;

final class AuthenticationThrottleIdentity
{
    public static function normalize(mixed $value): string
    {
        return is_string($value) && strlen($value) <= 1024 ? Str::lower(trim($value)) : '';
    }
}
