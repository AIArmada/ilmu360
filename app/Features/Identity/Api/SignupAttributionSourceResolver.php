<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface SignupAttributionSourceResolver
{
    public function resolve(): ?SignupAttributionSource;
}
