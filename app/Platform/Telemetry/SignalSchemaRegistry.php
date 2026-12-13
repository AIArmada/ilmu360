<?php

declare(strict_types=1);

namespace App\Platform\Telemetry;

use AIArmada\Signals\Features\Ingestion\Api\EventCatalog;
use App\Platform\Telemetry\Contracts\SignalSchemaContributor;
use LogicException;

final readonly class SignalSchemaRegistry
{
    public function __construct(private EventCatalog $catalog) {}

    public function register(SignalSchemaContributor $contributor, string $producer): void
    {
        $definitions = $this->catalog->definitions();

        foreach ($contributor->schemas() as $event => $schema) {
            $properties = [];

            foreach ($schema as $key => $type) {
                $properties[$key] = ['type' => $type, 'sensitivity' => 'analytics'];
            }

            $definition = [
                'producer' => $producer,
                'sources' => ['trusted'],
                'properties' => $properties,
            ];

            if (isset($definitions[$event]) && $definitions[$event] !== $definition) {
                throw new LogicException('Conflicting Signals event definition: '.$event);
            }

            $definitions[$event] = $definition;
        }

        config(['signals.ingestion.event_definitions' => $definitions]);
    }

    /** @return list<string> */
    public function allowedProperties(string $eventName): array
    {
        $definition = $this->catalog->definitions()[$eventName] ?? null;

        if (! is_array($definition) || ! is_string($definition['producer'] ?? null)
            || ! str_starts_with($definition['producer'], 'ilmu360.')
            || ! is_array($definition['properties'] ?? null)) {
            return [];
        }

        return array_values(array_filter(array_keys($definition['properties']), is_string(...)));
    }
}
