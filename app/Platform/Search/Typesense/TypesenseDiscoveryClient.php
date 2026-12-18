<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use GuzzleHttp\Client as GuzzleClient;
use Throwable;
use Typesense\Client;
use Typesense\Exceptions\ObjectNotFound;

final class TypesenseDiscoveryClient implements DiscoveryTypesenseClient
{
    private ?Client $client = null;

    public function __construct(private readonly string $purpose = 'indexing') {}

    private function client(): Client
    {
        return $this->client ??= $this->buildClient($this->purpose);
    }

    public static function forPurpose(string $purpose): self
    {
        return new self($purpose);
    }

    public function isHealthy(): bool
    {
        try {
            $this->client()->health->retrieve();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public function retrieveAlias(string $alias): ?array
    {
        try {
            return $this->client()->aliases[$alias]->retrieve();
        } catch (ObjectNotFound) {
            return null;
        }
    }

    public function upsertAlias(string $alias, string $collection): void
    {
        $this->client()->aliases->upsert($alias, ['collection_name' => $collection]);
    }

    public function createCollection(array $schema): void
    {
        $this->client()->collections->create($schema);
    }

    public function retrieveCollection(string $name): ?array
    {
        try {
            return $this->client()->collections[$name]->retrieve();
        } catch (ObjectNotFound) {
            return null;
        }
    }

    public function deleteCollection(string $name): void
    {
        try {
            $this->client()->collections[$name]->delete();
        } catch (ObjectNotFound) {
        }
    }

    public function importDocuments(string $collection, array $documents): array
    {
        if ($documents === []) {
            return [];
        }

        /** @var list<array<string, mixed>> $results */
        $results = $this->client()->collections[$collection]->documents->import($documents, ['action' => 'upsert']);

        $normalized = [];

        foreach ($results as $result) {
            $normalized[] = [
                'success' => (bool) ($result['success'] ?? false),
                'error' => isset($result['error']) && is_string($result['error']) ? $result['error'] : null,
            ];
        }

        return $normalized;
    }

    public function deleteDocument(string $collection, string $id): void
    {
        try {
            $this->client()->collections[$collection]->documents[$id]->delete();
        } catch (ObjectNotFound) {
        }
    }

    private function buildClient(string $purpose): Client
    {
        $settings = config('scout.typesense.client-settings');

        if (! is_array($settings)) {
            $settings = [];
        }

        $deadline = (float) config('discovery.typesense.request_deadline_seconds', 2);
        $connectTimeout = (float) config('discovery.typesense.connect_timeout_seconds', 1);

        $settings['api_key'] = $this->scopedKey($purpose, $settings);
        $settings['num_retries'] = 0;
        $settings['connection_timeout_seconds'] = $connectTimeout;
        $settings['client'] = new GuzzleClient([
            'timeout' => $deadline > 0 ? $deadline : 2.0,
            'connect_timeout' => $connectTimeout > 0 ? $connectTimeout : 1.0,
        ]);

        return new Client($settings);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function scopedKey(string $purpose, array $settings): string
    {
        $candidates = $purpose === 'search'
            ? [config('discovery.typesense.search_key'), $settings['api_key'] ?? null]
            : [config('discovery.typesense.indexing_key'), $settings['api_key'] ?? null];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return 'xyz';
    }
}
