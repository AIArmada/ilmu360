<?php

declare(strict_types=1);

namespace App\Features\Reports\Support\Telemetry;

final class ReportsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'report.submitted' => ['report_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'entity_type' => ['type' => 'string', 'sensitivity' => 'analytics'], 'entity_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'category' => ['type' => 'string', 'sensitivity' => 'analytics'], 'status' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
