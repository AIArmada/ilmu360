<?php

declare(strict_types=1);

namespace App\Features\Persons\Support\Telemetry;

use App\Platform\Telemetry\Contracts\SignalSchemaContributor;

final class PersonsSignalSchemaContributor implements SignalSchemaContributor
{
    /** @return array<string, array<string, string>> */
    public function schemas(): array
    {
        return [
            'author.quick_created' => ['person_id' => 'string', 'status' => 'string', 'surface' => 'string'],
        ];
    }
}
