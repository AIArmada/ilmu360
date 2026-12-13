<?php

declare(strict_types=1);

namespace App\Features\Discovery\Support\Telemetry;

final class DiscoverySignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'search.executed' => ['interaction_type' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics'], 'filter_keys' => ['type' => 'array', 'sensitivity' => 'analytics'], 'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics']],
            'listing.filtered' => ['interaction_type' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics'], 'filter_keys' => ['type' => 'array', 'sensitivity' => 'analytics'], 'result_count' => ['type' => 'integer', 'sensitivity' => 'analytics']],
        ];
    }
}
