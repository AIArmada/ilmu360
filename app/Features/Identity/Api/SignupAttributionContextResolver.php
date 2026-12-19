<?php

declare(strict_types=1);

namespace App\Features\Identity\Api;

interface SignupAttributionContextResolver
{
    public function resolve(): SignupAttributionContext;
}
