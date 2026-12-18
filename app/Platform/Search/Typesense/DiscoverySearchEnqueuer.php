<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Models\DiscoverySearchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final readonly class DiscoverySearchEnqueuer
{
    public function __construct(
        private DiscoveryDocumentProvider $provider,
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

        if (! $surface instanceof DiscoverySurface) {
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
            'status' => DiscoverySearchStatus::Pending,
            'attempts' => 0,
            'available_at' => now(),
        ]);

        if ($connection !== null && $connection !== '') {
            $row->setConnection($connection);
        }

        $inserted = $row->newQuery()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'surface' => $surface->value,
            'record_id' => $recordId,
            'operation' => $operation,
            'document_revision' => $revision,
            'status' => DiscoverySearchStatus::Pending,
            'attempts' => 0,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($inserted === 1) {
            return $row->newQuery()
                ->where('surface', $surface->value)
                ->where('record_id', $recordId)
                ->where('status', DiscoverySearchStatus::Pending)
                ->latest('created_at')
                ->latest('id')
                ->first() ?? $row;
        }

        $existing = $row->newQuery()
            ->where('surface', $surface->value)
            ->where('record_id', $recordId)
            ->where('status', DiscoverySearchStatus::Pending)
            ->oldest('created_at')
            ->oldest('id')
            ->first();

        if ($existing !== null && $revision !== null && $existing->document_revision !== $revision) {
            $existing->newQuery()
                ->where('id', $existing->id)
                ->where('status', DiscoverySearchStatus::Pending)
                ->update(['document_revision' => $revision]);

            $existing->document_revision = $revision;
        }

        return $existing;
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
            if ($this->enqueueModel($model) instanceof DiscoverySearchOutbox) {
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
