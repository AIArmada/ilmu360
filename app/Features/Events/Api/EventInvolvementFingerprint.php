<?php

declare(strict_types=1);

namespace App\Features\Events\Api;

interface EventInvolvementFingerprint
{
    public function current(): string;
}
