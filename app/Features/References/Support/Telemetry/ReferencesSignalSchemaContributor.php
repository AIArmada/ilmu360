<?php

declare(strict_types=1);

namespace App\Features\References\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class ReferencesSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'reference.quick_created' => ['reference_id' => 'string', 'record_kind' => 'string', 'parent_id' => 'string', 'status' => 'string', 'surface' => 'string'],
        ];
    }
}
