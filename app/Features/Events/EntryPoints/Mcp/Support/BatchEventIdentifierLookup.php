<?php

declare(strict_types=1);

namespace App\Features\Events\EntryPoints\Mcp\Support;

use App\Features\Institutions\Api\InstitutionLookup;
use App\Features\Persons\Api\PersonLookup;
use App\Features\Places\Api\PlaceCatalog;
use App\Features\References\Api\ReferenceLookup;
use Closure;

final class BatchEventIdentifierLookup
{
    /** @var array<string, array<string, string|null>> */
    private array $resolved = [];

    public function __construct(
        private readonly InstitutionLookup $institutions,
        private readonly PersonLookup $persons,
        private readonly PlaceCatalog $places,
        private readonly ReferenceLookup $references,
    ) {}

    public function institution(string $key): ?string
    {
        return $this->remember('institution', $key, $this->institutions->resolveIdentifier(...));
    }

    public function person(string $key): ?string
    {
        return $this->remember('person', $key, $this->persons->resolveIdentifier(...));
    }

    public function venue(string $key): ?string
    {
        return $this->remember('venue', $key, $this->places->resolveVenueIdentifier(...));
    }

    public function space(string $key): ?string
    {
        return $this->remember('space', $key, $this->places->resolveSpaceIdentifier(...));
    }

    public function reference(string $key): ?string
    {
        return $this->remember('reference', $key, $this->references->resolveIdentifier(...));
    }

    /** @param Closure(string): ?string $lookup */
    private function remember(string $type, string $key, Closure $lookup): ?string
    {
        $cacheKey = 'key:'.$key;

        if (! array_key_exists($cacheKey, $this->resolved[$type] ?? [])) {
            $this->resolved[$type][$cacheKey] = $lookup($key);
        }

        return $this->resolved[$type][$cacheKey];
    }
}
