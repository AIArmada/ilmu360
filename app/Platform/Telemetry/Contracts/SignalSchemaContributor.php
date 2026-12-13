<?php

declare(strict_types=1);

namespace App\Platform\Telemetry\Contracts;

interface SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array;
}
