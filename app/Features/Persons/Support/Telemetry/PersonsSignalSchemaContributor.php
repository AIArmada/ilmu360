<?php

declare(strict_types=1);

namespace App\Features\Persons\Support\Telemetry;

final class PersonsSignalSchemaContributor
{
    /** @return array<string, array<string, array{type: string, sensitivity: string}>> */
    public function schemas(): array
    {
        return [
            'author.quick_created' => ['person_id' => ['type' => 'string', 'sensitivity' => 'analytics'], 'status' => ['type' => 'string', 'sensitivity' => 'analytics'], 'surface' => ['type' => 'string', 'sensitivity' => 'analytics']],
        ];
    }
}
