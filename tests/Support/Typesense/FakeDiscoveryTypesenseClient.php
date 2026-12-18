<?php

declare(strict_types=1);

namespace Tests\Support\Typesense;

use App\Platform\Search\Typesense\DiscoveryTypesenseClient;

class FakeDiscoveryTypesenseClient implements DiscoveryTypesenseClient
{
    public bool $healthy = true;

    public ?string $importErrorForId = null;

    /** @var array<string, array<string, mixed>> */
    public array $collections = [];

    /** @var array<string, string> */
    public array $aliases = [];

    /** @var array<string, array<string, array<string, mixed>>> */
    public array $documents = [];

    public function isHealthy(): bool
    {
        return $this->healthy;
    }

    public function retrieveAlias(string $alias): ?array
    {
        return isset($this->aliases[$alias]) ? ['collection_name' => $this->aliases[$alias]] : null;
    }

    public function upsertAlias(string $alias, string $collection): void
    {
        $this->aliases[$alias] = $collection;
    }

    public function createCollection(array $schema): void
    {
        $name = (string) $schema['name'];
        $this->collections[$name] = $schema;
        $this->documents[$name] ??= [];
    }

    public function retrieveCollection(string $name): ?array
    {
        return isset($this->collections[$name])
            ? [...$this->collections[$name], 'num_documents' => count($this->documents[$name])]
            : null;
    }

    public function deleteCollection(string $name): void
    {
        unset($this->collections[$name], $this->documents[$name]);
    }

    public function importDocuments(string $collection, array $documents): array
    {
        $results = [];

        foreach ($documents as $document) {
            $id = (string) $document['id'];

            if ($this->importErrorForId === $id) {
                $results[] = ['success' => false, 'error' => 'Injected import failure.'];

                continue;
            }

            $this->documents[$collection][$id] = $document;
            $results[] = ['success' => true, 'error' => null];
        }

        return $results;
    }

    public function deleteDocument(string $collection, string $id): void
    {
        unset($this->documents[$collection][$id]);
    }
}
