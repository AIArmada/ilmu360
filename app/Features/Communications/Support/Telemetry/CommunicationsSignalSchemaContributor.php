<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class CommunicationsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'notification.read' => ['notification_id' => 'string', 'family' => 'string', 'trigger' => 'string', 'action_url' => 'string'],
            'notification.read_all' => ['updated_count' => 'integer'],
        ];
    }
}
