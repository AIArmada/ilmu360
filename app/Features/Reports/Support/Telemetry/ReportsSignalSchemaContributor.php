<?php

declare(strict_types=1);

namespace App\Features\Reports\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class ReportsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'report.submitted' => ['report_id' => 'string', 'entity_type' => 'string', 'entity_id' => 'string', 'category' => 'string', 'status' => 'string'],
        ];
    }
}
