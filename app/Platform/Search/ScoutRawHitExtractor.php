<?php

declare(strict_types=1);

namespace App\Platform\Search;

use Closure;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

final class ScoutRawHitExtractor
{
    private const int MAX_CANDIDATE_PAGES = 4;

    /**
     * Extract normalized string record IDs from a raw Scout search payload.
     *
     * Supports Typesense (`hits[].document.id`), Meilisearch (`hits[].id`),
     * Algolia (`hits[].objectID`), and generic Scout result arrays.
     *
     * @return list<string>
     */
    public function extractIds(mixed $rawResults): array
    {
        if (! is_array($rawResults)) {
            return [];
        }

        $hits = null;

        if (isset($rawResults['hits']) && is_array($rawResults['hits'])) {
            $hits = $rawResults['hits'];
        } elseif (isset($rawResults['results']) && is_array($rawResults['results'])) {
            $hits = $rawResults['results'];
        } elseif (array_is_list($rawResults)) {
            $hits = $rawResults;
        }

        if ($hits === null) {
            return [];
        }

        $ids = [];

        foreach ($hits as $hit) {
            $id = $this->extractHitId($hit);

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  Closure(int, int): mixed  $fetchPage
     * @return list<string>
     */
    public function collectTypesenseIds(int $batchSize, Closure $fetchPage): array
    {
        $perPage = clamp($batchSize, 1, 250);
        $ids = [];
        $expected = null;

        for ($page = 1; $page <= self::MAX_CANDIDATE_PAGES; $page++) {
            $payload = $fetchPage($perPage, $page);

            if (! is_array($payload) || ! is_int($payload['found'] ?? null) || ! is_array($payload['hits'] ?? null)) {
                throw new RuntimeException('Invalid Typesense search page.');
            }

            $expected ??= $payload['found'];

            if ($expected < 0 || $payload['found'] !== $expected) {
                throw new RuntimeException('Typesense search results changed during pagination.');
            }

            if ($expected > $perPage * self::MAX_CANDIDATE_PAGES) {
                throw new RuntimeException('Typesense candidate page budget exceeded.');
            }

            $pageIds = $this->extractIds($payload);

            if (count($pageIds) !== count($payload['hits']) || count($pageIds) !== min($perPage, $expected - count($ids))) {
                throw new RuntimeException('Incomplete Typesense search page.');
            }

            foreach ($pageIds as $id) {
                if (isset($ids[$id])) {
                    throw new RuntimeException('Duplicate Typesense search result.');
                }

                $ids[$id] = $id;
            }

            if (count($ids) === $expected) {
                return array_values($ids);
            }
        }

        throw new RuntimeException('Typesense candidate page budget exceeded.');
    }

    private function extractHitId(mixed $hit): ?string
    {
        if ($hit instanceof Model) {
            $key = $hit->getKey();

            return is_scalar($key) && trim((string) $key) !== '' ? trim((string) $key) : null;
        }

        if (! is_array($hit)) {
            return is_scalar($hit) && trim((string) $hit) !== '' ? trim((string) $hit) : null;
        }

        $document = $hit['document'] ?? null;
        $candidate = (is_array($document) ? ($document['id'] ?? null) : null)
            ?? $hit['id']
            ?? $hit['objectID']
            ?? null;

        if (! is_scalar($candidate)) {
            return null;
        }

        $normalized = trim((string) $candidate);

        return $normalized === '' ? null : $normalized;
    }
}
