<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

interface DiscoveryTypesenseClient
{
    public function isHealthy(): bool;

    /** @return array<string, mixed>|null */
    public function retrieveAlias(string $alias): ?array;

    public function upsertAlias(string $alias, string $collection): void;

    /** @param array<string, mixed> $schema */
    public function createCollection(array $schema): void;

    /** @return array<string, mixed>|null */
    public function retrieveCollection(string $name): ?array;

    public function deleteCollection(string $name): void;

    /**
     * @param  list<array<string, mixed>>  $documents
     * @return list<array{success: bool, error: ?string}>
     */
    public function importDocuments(string $collection, array $documents): array;

    public function deleteDocument(string $collection, string $id): void;
}
