<?php

declare(strict_types=1);

namespace App\Features\Rewards\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class RewardsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'rewards.program_enrolled' => ['program_id' => 'string', 'program_family' => 'string', 'enrollment_id' => 'string', 'surface' => 'string'],
        ];
    }
}
