<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

final class DiscoveryDocumentProvider
{
    /** @var list<string> */
    private const array PRIVATE_KEYS = [
        'owner_type',
        'owner_id',
        'created_by',
        'updated_by',
        'deleted_at',
    ];

    public function surfaceForModel(Model $model): ?DiscoverySurface
    {
        return DiscoverySurface::forModel($model);
    }

    public function aliasFor(Model|DiscoverySurface|string $subject): string
    {
        if ($subject instanceof DiscoverySurface) {
            return $subject->alias();
        }

        if (is_string($subject)) {
            $surface = DiscoverySurface::tryFrom($subject);

            return $surface?->alias() ?? $subject;
        }

        return DiscoverySurface::forModel($subject)?->alias() ?? (string) config('scout.prefix', '').$subject->getTable();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function documentFor(Model $model): ?array
    {
        $surface = DiscoverySurface::forModel($model);

        if ($surface === null) {
            return null;
        }

        if (method_exists($model, 'shouldBeSearchable') && ! $model->shouldBeSearchable()) {
            return null;
        }

        if (method_exists($model, 'makeSearchableUsing')) {
            $collection = $model->newCollection([$model]);

            /** @var Collection<int, Model> $prepared */
            $prepared = $model->makeSearchableUsing($collection);
            $model = $prepared->first() ?? $model;
        }

        if (! method_exists($model, 'toSearchableArray')) {
            return null;
        }

        /** @var array<string, mixed> $document */
        $document = $model->toSearchableArray();

        return $this->normalize($document, $surface);
    }

    public function revisionFor(Model $model): ?string
    {
        $document = $this->documentFor($model);

        return $document['document_revision'] ?? null;
    }

    /**
     * @param  Collection<int, Model>  $models
     * @return array<string, string>
     */
    public function revisionsFor(Collection $models): array
    {
        $first = $models->first();
        if ($first === null) {
            return [];
        }

        if (method_exists($first, 'makeSearchableUsing')) {
            $first->makeSearchableUsing($models);
        }

        $revisions = [];
        foreach ($models as $model) {
            $revision = $this->revisionFor($model);
            if ($revision !== null) {
                $revisions[(string) $model->getKey()] = $revision;
            }
        }

        return $revisions;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    public function revisionOf(array $document): string
    {
        unset($document['document_revision']);

        $canonical = $this->canonicalize($document);

        return hash('sha256', (string) json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    public function normalize(array $document, DiscoverySurface $surface): array
    {
        $fieldTypes = $this->fieldTypes($surface);
        $normalized = [];

        foreach ($document as $key => $value) {
            if (in_array($key, self::PRIVATE_KEYS, true)) {
                continue;
            }

            $type = $fieldTypes[$key] ?? null;

            if ($type === null && $key !== 'id') {
                continue;
            }

            $normalized[$key] = $this->castValue($value, $type);
        }

        $id = $document['id'] ?? null;
        $normalized['id'] = is_scalar($id) ? (string) $id : '';
        $normalized['document_revision'] = $this->revisionOf($normalized);

        return $normalized;
    }

    /**
     * @return array<string, string>
     */
    public function fieldTypes(DiscoverySurface $surface): array
    {
        $fields = $this->schemaFields($surface);
        $types = [];

        foreach ($fields as $field) {
            if (is_string($field['name'] ?? null) && is_string($field['type'] ?? null)) {
                $types[$field['name']] = $field['type'];
            }
        }

        return $types;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function schemaFields(DiscoverySurface $surface): array
    {
        $settings = $this->modelSettings($surface);
        $fields = $settings['collection-schema']['fields'] ?? [];

        return is_array($fields) ? array_values($fields) : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function schemaFor(DiscoverySurface $surface, ?string $collectionName = null): array
    {
        $settings = $this->modelSettings($surface);
        $schema = $settings['collection-schema'] ?? [];

        $schemaName = $collectionName ?? $surface->alias();

        return [
            'name' => $schemaName,
            'fields' => $this->schemaFields($surface),
            'default_sorting_field' => is_string($schema['default_sorting_field'] ?? null)
                ? $schema['default_sorting_field']
                : 'updated_at',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function searchParameters(DiscoverySurface $surface): array
    {
        $settings = $this->modelSettings($surface);
        $parameters = $settings['search-parameters'] ?? [];

        return is_array($parameters) ? $parameters : [];
    }

    /**
     * @return Builder<Model>
     */
    public function publicQuery(DiscoverySurface $surface): Builder
    {
        $class = $surface->modelClass();

        if (method_exists($class, 'makeAllSearchableQuery')) {
            /** @var Builder<Model> $query */
            $query = $class::makeAllSearchableQuery();
        } else {
            $query = (new $class)->newQuery();
        }

        return $query;
    }

    public function loadModel(DiscoverySurface $surface, string $id, ?string $connection = null): ?Model
    {
        $class = $surface->modelClass();
        $prototype = new $class;

        if ($connection !== null && $connection !== '') {
            $prototype->setConnection($connection);
        }

        /** @var Model|null $model */
        $model = $prototype->newQueryForRestoration($id)->useWritePdo()->first();

        return $model;
    }

    public function physicalCollection(DiscoverySurface $surface): string
    {
        $state = \App\Platform\Search\Models\DiscoverySearchAliasState::query()
            ->where('surface', $surface->value)
            ->first();

        if ($state instanceof \App\Platform\Search\Models\DiscoverySearchAliasState && $state->current_collection !== '') {
            return $state->current_collection;
        }

        return $surface->alias();
    }

    /**
     * @return array<string, mixed>
     */
    private function modelSettings(DiscoverySurface $surface): array
    {
        $settings = config('scout.typesense.model-settings.'.$surface->modelClass());

        return is_array($settings) ? $settings : [];
    }

    private function castValue(mixed $value, ?string $type): mixed
    {
        return match ($type) {
            'int64', 'int32' => is_numeric($value) ? (int) $value : $value,
            'string' => is_scalar($value) ? (string) $value : $value,
            'string[]' => is_array($value)
                ? array_values(array_map(static fn (mixed $item): string => is_scalar($item) ? (string) $item : '', $value))
                : $value,
            'bool' => is_bool($value) ? $value : (bool) $value,
            'float' => is_numeric($value) ? (float) $value : $value,
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>  $document
     * @return array<string, mixed>
     */
    private function canonicalize(array $document): array
    {
        $canonical = [];

        foreach ($document as $key => $value) {
            if (is_array($value)) {
                $isList = array_is_list($value);
                $value = $this->canonicalizeListOrMap($value, $isList);
            }

            $canonical[$key] = $value;
        }

        ksort($canonical);

        return $canonical;
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return array<int|string, mixed>
     */
    private function canonicalizeListOrMap(array $values, bool $isList): array
    {
        if (! $isList) {
            /** @var array<string, mixed> $values */
            return $this->canonicalize($values);
        }

        return array_map(
            static fn (mixed $item): mixed => is_array($item) ? (new self)->canonicalize($item) : $item,
            $values,
        );
    }
}
