<?php

declare(strict_types=1);

namespace App\Features\References\Support\Telemetry;

final class ReferencesSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'reference.quick_created' => ['reference_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'record_kind' => ['type' => 'string', 'sensitivity' => 'analytics'], 'parent_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'status' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
