<?php

declare(strict_types=1);

namespace App\Features\Institutions\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class InstitutionsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'admin.institution_facilities.updated' => ['institution_id' => 'string', 'changed_codes' => 'array', 'enabled_count' => 'integer', 'disabled_count' => 'integer', 'cleared' => 'boolean'],
        ];
    }
}
