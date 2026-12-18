<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use App\Platform\Search\Models\DiscoverySearchOutbox;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Throwable;

final class DiscoverySearchEnqueuer
{
    public function __construct(
        private readonly DiscoveryDocumentProvider $provider,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('discovery.typesense.outbox_enabled', false);
    }

    public function enqueueModel(Model $model): ?DiscoverySearchOutbox
    {
        if (! $this->enabled()) {
            return null;
        }

        $surface = $this->provider->surfaceForModel($model);

        if ($surface === null) {
            return null;
        }

        $id = $model->getKey();

        if (! is_scalar($id) || (string) $id === '') {
            return null;
        }

        try {
            $document = $model->exists ? $this->provider->documentFor($model) : null;
        } catch (Throwable) {
            $document = null;
        }

        if ($document === null) {
            return $this->enqueue($surface, (string) $id, DiscoverySearchOutbox::OPERATION_DELETE, null, $model->getConnectionName());
        }

        return $this->enqueue(
            $surface,
            (string) $id,
            DiscoverySearchOutbox::OPERATION_UPSERT,
            $this->provider->revisionOf($document),
            $model->getConnectionName(),
        );
    }

    public function enqueueDeletion(DiscoverySurface $surface, string $recordId, ?string $connection = null): ?DiscoverySearchOutbox
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->enqueue($surface, $recordId, DiscoverySearchOutbox::OPERATION_DELETE, null, $connection);
    }

    public function enqueue(DiscoverySurface $surface, string $recordId, string $operation = DiscoverySearchOutbox::OPERATION_UPSERT, ?string $revision = null, ?string $connection = null): ?DiscoverySearchOutbox
    {
        if (! $this->enabled()) {
            return null;
        }

        if (trim($recordId) === '') {
            throw new InvalidArgumentException('Discovery search record id must not be empty.');
        }

        $row = new DiscoverySearchOutbox([
            'surface' => $surface->value,
            'record_id' => $recordId,
            'operation' => $operation,
            'document_revision' => $revision,
            'status' => DiscoverySearchOutbox::STATUS_PENDING,
            'attempts' => 0,
            'available_at' => now(),
        ]);

        if ($connection !== null && $connection !== '') {
            $row->setConnection($connection);
        }

        $row->save();

        return $row;
    }

    /**
     * @param  iterable<Model>  $models
     */
    public function enqueueModels(iterable $models): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $count = 0;

        foreach ($models as $model) {
            if ($this->enqueueModel($model) !== null) {
                $count++;
            }
        }

        return $count;
    }

    public function connection(Model $model): string
    {
        return $model->getConnectionName() ?? (string) config('database.default', 'pgsql');
    }
}
