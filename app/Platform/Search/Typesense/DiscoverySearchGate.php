<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use App\Platform\Search\ScoutSearchEngineResolver;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

final readonly class DiscoverySearchGate
{
    public function __construct(
        private DiscoveryDocumentProvider $provider,
        private DiscoverySearchReadiness $readiness,
        private ScoutSearchEngineResolver $resolver,
        private TypesenseErrorClassifier $classifier,
    ) {}

    public function applies(): bool
    {
        return (bool) config('discovery.typesense.outbox_enabled', false);
    }

    /**
     * @param  Closure(int, int): mixed  $fetchPage
     * @param  Builder<Model>  $publicQuery
     * @return list<string>|null
     */
    public function validatedIds(DiscoverySurface $surface, Closure $fetchPage, Builder $publicQuery, int $limit, bool $compatible = true): ?array
    {
        if (! $compatible || ! $this->applies()) {
            return null;
        }

        if (! $this->readiness->isReady($surface)) {
            return null;
        }

        $admission = $this->resolver->admitRemoteSearch();

        if ($admission === null) {
            return null;
        }

        $limit = max(1, $limit);
        $maxFetches = 1 + max(0, (int) config('discovery.typesense.max_refill_fetches', 2));
        $maxStaleRatio = (float) config('discovery.typesense.max_stale_ratio', 0.2);
        $perPage = min(250, $limit);

        try {
            $consumed = [];
            $valid = [];
            $fetched = 0;
            $dropped = 0;
            $found = null;
            $fetches = 0;

            while ($fetches < $maxFetches && count($valid) < $limit) {
                $fetches++;
                $payload = $fetchPage($perPage, $fetches);

                if (! is_array($payload) || ! is_int($payload['found'] ?? null) || ! is_array($payload['hits'] ?? null)) {
                    throw new RuntimeException('Invalid Typesense search page.');
                }

                $found ??= $payload['found'];

                if ($found < 0 || $payload['found'] !== $found || count($payload['hits']) !== min($perPage, $found - $fetched)) {
                    throw new RuntimeException('Typesense search results changed during pagination.');
                }

                if ($found > $perPage * $maxFetches || $found > max($limit, (int) config('discovery.search.result_limit', 250))) {
                    $this->resolver->recordRemoteInvalidQuery($admission);

                    return null;
                }

                $pageHits = $this->extractHits($payload);
                if (count($pageHits) !== count($payload['hits'])) {
                    throw new RuntimeException('Typesense search results changed during pagination.');
                }
                $newIds = [];

                foreach ($pageHits as $id => $revision) {
                    if (isset($consumed[$id])) {
                        throw new RuntimeException('Duplicate Typesense search result.');
                    }

                    $consumed[$id] = true;
                    $newIds[$id] = $revision;
                }

                $fetched += count($newIds);
                $pageValid = $this->validatePage($publicQuery, $newIds);
                $dropped += count($newIds) - count($pageValid);

                foreach ($pageValid as $id) {
                    if (count($valid) < $limit) {
                        $valid[] = $id;
                    }
                }

                if ($found <= count($consumed)) {
                    break;
                }

                if ($fetches >= $maxFetches && count($valid) < $limit) {
                    Log::warning('Discovery Typesense refill exhausted', [
                        'surface' => $surface->value,
                        'fetched' => $fetched,
                        'dropped' => $dropped,
                    ]);
                    $this->resolver->recordRemoteInvalidQuery($admission);

                    return null;
                }
            }

            if ($fetched >= 10 && $maxStaleRatio >= 0.0 && ($dropped / $fetched) > $maxStaleRatio) {
                Log::warning('Discovery Typesense drift detected', [
                    'surface' => $surface->value,
                    'fetched' => $fetched,
                    'dropped' => $dropped,
                ]);
                $this->resolver->recordRemoteInvalidQuery($admission);

                return null;
            }

            if ($found > $fetched || ($found > 0 && $valid === []) || count($valid) < $fetched - $dropped) {
                $this->resolver->recordRemoteInvalidQuery($admission);

                return null;
            }

            $this->resolver->recordRemoteSuccess($admission);

            return $valid;
        } catch (Throwable $exception) {
            if ($this->classifier->isInvalidQuery($exception)) {
                $this->resolver->recordRemoteInvalidQuery($admission);
            } else {
                $this->resolver->recordRemoteFailure($admission);
            }

            Log::warning('Discovery Typesense gate fell back to PostgreSQL', [
                'surface' => $surface->value,
                'exception_type' => $exception::class,
            ]);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, ?string>
     */
    private function extractHits(array $payload): array
    {
        $hits = [];

        foreach ($payload['hits'] as $hit) {
            if (! is_array($hit)) {
                continue;
            }

            $document = is_array($hit['document'] ?? null) ? $hit['document'] : [];
            $id = $document['id'] ?? $hit['id'] ?? null;

            if (! is_scalar($id) || trim((string) $id) === '') {
                continue;
            }

            $revision = $document['document_revision'] ?? null;
            $hits[trim((string) $id)] = is_string($revision) && $revision !== '' ? $revision : null;
        }

        return $hits;
    }

    /**
     * @param  array<string, ?string>  $hitRevisions
     * @return list<string>
     */
    private function validatePage(Builder $publicQuery, array $hitRevisions): array
    {
        if ($hitRevisions === []) {
            return [];
        }

        $model = $publicQuery->getModel();
        $column = $model->qualifyColumn($model->getKeyName());
        $ids = array_keys($hitRevisions);

        /** @var \Illuminate\Database\Eloquent\Collection<int, Model> $models */
        $models = (clone $publicQuery)->useWritePdo()->whereIn($column, $ids)->get();

        $currentRevisions = $this->provider->revisionsFor($models);

        $valid = [];

        foreach ($hitRevisions as $id => $revision) {
            if ($revision !== null
                && array_key_exists($id, $currentRevisions)
                && $currentRevisions[$id] === $revision) {
                $valid[] = $id;
            }
        }

        return $valid;
    }
}
