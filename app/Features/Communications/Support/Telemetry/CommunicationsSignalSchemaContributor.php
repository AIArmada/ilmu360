<?php

declare(strict_types=1);

namespace App\Features\Communications\Support\Telemetry;

final class CommunicationsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'notification.read' => ['notification_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'family' => ['type' => 'string', 'sensitivity' => 'analytics'], 'trigger' => ['type' => 'string', 'sensitivity' => 'analytics'], 'action_url' => ['type' => 'string', 'sensitivity' => 'analytics']],
            'notification.read_all' => ['updated_count' => ['type' => 'integer', 'sensitivity' => 'analytics']],
        ];
    }
}
