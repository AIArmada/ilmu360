<?php

declare(strict_types=1);

namespace App\Features\Discovery\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class DiscoverySignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'search.executed' => ['interaction_type' => 'string', 'surface' => 'string', 'query' => 'string', 'filter_keys' => 'array', 'filters' => 'object', 'result_count' => 'integer', 'saved_search_id' => 'string'],
            'listing.filtered' => ['interaction_type' => 'string', 'surface' => 'string', 'filter_keys' => 'array', 'filters' => 'object', 'result_count' => 'integer', 'saved_search_id' => 'string'],
        ];
    }
}
