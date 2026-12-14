<?php

declare(strict_types=1);

namespace App\Features\Rewards\Support\Telemetry;

final class RewardsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'rewards.program_enrolled' => ['program_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'program_family' => ['type' => 'string', 'sensitivity' => 'analytics'], 'enrollment_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
