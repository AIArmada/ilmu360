<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

final readonly class AccountInputLimits
{
    public const int PHONE_LENGTH = 20;

    public const int PRAYER_INSTITUTIONS = 100;
}
