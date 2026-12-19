<?php

declare(strict_types=1);

namespace App\Platform\Search\Typesense;

use App\Platform\Search\Models\DiscoverySearchOutbox;
use App\Platform\Search\Models\DiscoverySearchStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;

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

        return $this->enqueue($surface, (string) $id, $model->exists ? DiscoverySearchOutbox::OPERATION_UPSERT : DiscoverySearchOutbox::OPERATION_DELETE, $model->getConnectionName());
    }

    public function enqueueDeletion(DiscoverySurface $surface, string $recordId, ?string $connection = null): ?DiscoverySearchOutbox
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->enqueue($surface, $recordId, DiscoverySearchOutbox::OPERATION_DELETE, $connection);
    }

    public function enqueue(DiscoverySurface $surface, string $recordId, string $operation = DiscoverySearchOutbox::OPERATION_UPSERT, ?string $connection = null): ?DiscoverySearchOutbox
    {
        if (! $this->enabled()) {
            return null;
        }

        if (trim($recordId) === '') {
            throw new InvalidArgumentException('Discovery search record id must not be empty.');
        }

        $query = DiscoverySearchOutbox::on($connection);
        $query->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'surface' => $surface->value,
            'record_id' => $recordId,
            'operation' => $operation,
            'status' => DiscoverySearchStatus::Pending,
            'available_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $query->where('surface', $surface->value)
            ->where('record_id', $recordId)
            ->where('status', DiscoverySearchStatus::Pending)
            ->first();
    }

    /** @param list<string> $ids */
    public function enqueueIds(DiscoverySurface $surface, array $ids): int
    {
        if (! $this->enabled() || $ids === []) {
            return 0;
        }

        $now = now();

        return DiscoverySearchOutbox::query()->insertOrIgnore(array_map(static fn (string $id): array => [
            'id' => (string) Str::uuid(),
            'surface' => $surface->value,
            'record_id' => $id,
            'operation' => DiscoverySearchOutbox::OPERATION_UPSERT,
            'status' => DiscoverySearchStatus::Pending->value,
            'created_at' => $now,
            'updated_at' => $now,
        ], $ids));
    }
}
