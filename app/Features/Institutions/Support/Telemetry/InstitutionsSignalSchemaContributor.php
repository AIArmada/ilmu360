<?php

declare(strict_types=1);

namespace App\Features\Institutions\Support\Telemetry;

final class InstitutionsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'admin.institution_facilities.updated' => ['institution_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'changed_codes' => ['type' => 'array', 'sensitivity' => 'analytics'], 'enabled_count' => ['type' => 'integer', 'sensitivity' => 'analytics'], 'disabled_count' => ['type' => 'integer', 'sensitivity' => 'analytics'], 'cleared' => ['type' => 'boolean', 'sensitivity' => 'analytics']],
        ];
    }
}
