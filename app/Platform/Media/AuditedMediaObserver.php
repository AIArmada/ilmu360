<?php

namespace App\Platform\Media;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Database\Eloquent\Model;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;
use RuntimeException;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\MediaLibrary\MediaCollections\Models\Observers\MediaObserver;
use WeakMap;

class AuditedMediaObserver extends MediaObserver implements ShouldHandleEventsAfterCommit
{
    /**
     * @var WeakMap<Media, array<string, mixed>>|null
     */
    private static ?WeakMap $pendingUpdateSnapshots = null;

    /**
     * @var WeakMap<Media, array<string, mixed>>|null
     */
    private static ?WeakMap $pendingDeleteSnapshots = null;

    public function created(Media $media): void
    {
        $this->notifyMediaChanged($media, 'created');
    }

    public function auditCreated(Media $media): void
    {
        app(MediaCollectionSync::class)->removeFilesOnRollback($media);
        $owner = $this->resolveAuditableOwner($this->resolveCurrentOwner($media));

        if (! $owner instanceof Model) {
            return;
        }

        $field = MediaCollectionAuditSnapshot::field($media->collection_name);
        $after = MediaCollectionAuditSnapshot::forOwner($owner, $media->collection_name);
        $before = array_values(array_filter(
            $after,
            fn (array $item): bool => ($item['id'] ?? null) !== (string) $media->getKey(),
        ));

        $this->recordOwnerAuditDifferences($owner, 'media_created', [$field => $before], [$field => $after]);
    }

    #[\Override]
    public function updating(Media $media): void
    {
        if ($media->isDirty(['file_name', 'model_type', 'model_id', 'collection_name', 'disk', 'conversions_disk'])) {
            throw new RuntimeException('Replace media instead of changing its storage identity.');
        }

        unset($this->pendingUpdateSnapshots()[$media]);

        $owner = $this->resolveAuditableOwner($this->resolveCurrentOwner($media));

        if ($this->mediaUpdateAffectsAudit($media) && $owner instanceof Model) {
            $this->pendingUpdateSnapshots()[$media] = [
                'owner' => $owner,
                'field' => MediaCollectionAuditSnapshot::field($media->collection_name),
                'before' => MediaCollectionAuditSnapshot::forOwner($owner, $media->collection_name),
            ];
        }

        parent::updating($media);
    }

    #[\Override]
    public function updated(Media $media): void
    {
        parent::updated($media);
        $this->notifyMediaChanged($media, 'updated');
    }

    public function auditUpdated(Media $media): void
    {
        $pendingSnapshots = $this->pendingUpdateSnapshots();
        $snapshot = $pendingSnapshots[$media] ?? null;

        unset($pendingSnapshots[$media]);

        if (! is_array($snapshot)) {
            return;
        }

        $owner = $this->resolveAuditableOwner($this->resolveCurrentOwner($media));

        if ($owner instanceof Model && $owner->is($snapshot['owner'])) {
            $field = $snapshot['field'];
            $this->recordOwnerAuditDifferences(
                $owner,
                'media_updated',
                [$field => $snapshot['before']],
                [$field => MediaCollectionAuditSnapshot::forOwner($owner, $media->collection_name)],
            );
        }
    }

    public function deleting(Media $media): void
    {
        unset($this->pendingDeleteSnapshots()[$media]);

        $owner = $this->resolveCurrentOwner($media);

        if (! $this->canAuditOwner($owner)) {
            return;
        }

        $this->pendingDeleteSnapshots()[$media] = [
            'owner' => $owner,
            'field' => MediaCollectionAuditSnapshot::field($media->collection_name),
            'before' => MediaCollectionAuditSnapshot::forOwner($owner, $media->collection_name),
        ];
    }

    #[\Override]
    public function deleted(Media $media): void
    {
        parent::deleted($media);
        $this->notifyMediaChanged($media, 'deleted');
    }

    public function auditDeleted(Media $media): void
    {
        $pendingSnapshots = $this->pendingDeleteSnapshots();
        $snapshot = $pendingSnapshots[$media] ?? null;

        unset($pendingSnapshots[$media]);

        if (! is_array($snapshot) || ! $this->canAuditOwner($snapshot['owner'])) {
            return;
        }

        $owner = $snapshot['owner'];
        $field = $snapshot['field'];

        $this->recordOwnerAuditDifferences(
            $owner,
            'media_deleted',
            [$field => $snapshot['before']],
            [$field => MediaCollectionAuditSnapshot::forOwner($owner, $media->collection_name)],
        );
    }

    /**
     * @param  'created'|'updated'|'deleted'  $change
     */
    private function notifyMediaChanged(Media $media, string $change): void
    {
        foreach (app()->tagged(MediaChangeListener::TAG) as $listener) {
            if ($listener instanceof MediaChangeListener) {
                $listener->mediaChanged($media, $change);
            }
        }
    }

    private function mediaUpdateAffectsAudit(Media $media): bool
    {
        return $media->isDirty([
            'name',
            'order_column',
            'custom_properties',
            'manipulations',
        ]);
    }

    private function resolveCurrentOwner(Media $media): ?Model
    {
        return MediaCollectionAuditSnapshot::resolveOwner((string) $media->model_type, $media->model_id);
    }

    /**
     * @phpstan-assert-if-true (Model&AuditableContract) $owner
     */
    private function canAuditOwner(?Model $owner): bool
    {
        return $owner instanceof AuditableContract && method_exists($owner, 'recordCustomAuditDifferences');
    }

    /**
     * @return (Model&AuditableContract)|null
     */
    private function resolveAuditableOwner(?Model $owner): ?Model
    {
        return $this->canAuditOwner($owner) ? $owner : null;
    }

    /**
     * @param  Model&AuditableContract  $owner
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    private function recordOwnerAuditDifferences(Model $owner, string $event, array $before, array $after): void
    {
        $callback = [$owner, 'recordCustomAuditDifferences'];

        if (! is_callable($callback)) {
            return;
        }

        $callback($event, $before, $after);
    }

    /**
     * @return WeakMap<Media, array<string, mixed>>
     */
    private function pendingUpdateSnapshots(): WeakMap
    {
        /** @var WeakMap<Media, array<string, mixed>> $snapshots */
        $snapshots = self::$pendingUpdateSnapshots ?? new WeakMap;

        self::$pendingUpdateSnapshots = $snapshots;

        return $snapshots;
    }

    /**
     * @return WeakMap<Media, array<string, mixed>>
     */
    private function pendingDeleteSnapshots(): WeakMap
    {
        /** @var WeakMap<Media, array<string, mixed>> $snapshots */
        $snapshots = self::$pendingDeleteSnapshots ?? new WeakMap;

        self::$pendingDeleteSnapshots = $snapshots;

        return $snapshots;
    }
}
