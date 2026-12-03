<?php

declare(strict_types=1);

namespace App\Platform\Media;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\MediaCollection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

final readonly class EloquentMediaCollectionSync implements MediaCollectionSync
{
    public function __construct(private Filesystem $filesystem) {}

    public function cleanUpFailedWrites(HasMedia $model, Closure $write): void
    {
        if (! $model instanceof Model || ! $model->exists) {
            throw new InvalidArgumentException('The media target must be a persisted model.');
        }

        $model->getConnection()->transaction(function () use ($model, $write): void {
            $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $model->unsetRelation('media');
            $mediaBefore = array_fill_keys($model->media()->pluck('id')->map(static fn (mixed $id): string => (string) $id)->all(), true);

            try {
                $write();
            } finally {
                foreach ($model->media()->lazyById(100) as $media) {
                    if ($media instanceof Media && ! isset($mediaBefore[(string) $media->getKey()])) {
                        $this->removeFilesOnRollback($media);
                    }
                }
            }
        });
    }

    public function removeFilesOnRollback(Media $media): void
    {
        $connection = $media->getConnection();

        if ($connection->transactionLevel() > 0) {
            $connection->afterRollBack(function () use ($media): void {
                $this->removeFiles($media);
            });
        }
    }

    public function deleteMedia(Media $media): void
    {
        if (! $media->delete()) {
            throw new RuntimeException('Media deletion was cancelled.');
        }
    }

    public function clearCollection(HasMedia $model, string $collection): void
    {
        $this->clearExcept($model, $collection, []);
    }

    public function syncSingle(HasMedia $model, ?UploadedFile $file, string $collection): void
    {
        if (! $file instanceof UploadedFile) {
            return;
        }

        $this->storeSingle($model, $file, $collection);
    }

    /**
     * @param  array<string, mixed>  $customProperties
     */
    public function storeSingle(
        HasMedia $model,
        UploadedFile $file,
        string $collection,
        ?string $name = null,
        array $customProperties = [],
    ): Media {
        $media = $this->addMedia($model, $file, $collection, $name, $customProperties);
        $this->removeFilesOnRollback($media);
        $this->clearExcept($model, $collection, [$media]);

        return $media;
    }

    /**
     * @param  array<array-key, mixed>|null  $files
     */
    public function syncMultiple(HasMedia $model, ?array $files, string $collection, bool $replace = false): void
    {
        $added = [];

        try {
            foreach ($files ?? [] as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }

                $media = $this->addMedia($model, $file, $collection);
                $this->removeFilesOnRollback($media);
                $added[] = $media;
            }
        } catch (Throwable $exception) {
            foreach ($added as $media) {
                $this->deleteMedia($media);
            }

            throw $exception;
        }

        if (! $replace) {
            return;
        }

        if ($added === []) {
            $this->clearExcept($model, $collection, []);

            return;
        }

        $this->clearExcept($model, $collection, $added);
    }

    /**
     * @param  array<string, mixed>  $customProperties
     */
    public function syncFromDisk(
        HasMedia $model,
        string $path,
        string $disk,
        string $collection,
        ?string $fileName = null,
        ?string $name = null,
        array $customProperties = [],
    ): void {
        $modelRecord = $model instanceof Model ? $model : null;
        $originalFileName = is_string($customProperties['original_file_name'] ?? null)
            ? $customProperties['original_file_name']
            : ($fileName ?? basename($path));
        $fileName ??= MediaFileNamer::generateStorageFileName($modelRecord, pathinfo($path, PATHINFO_EXTENSION));
        $name ??= MediaFileNamer::resolveDisplayNameFromModel($modelRecord, $collection, $originalFileName);

        $media = $model
            ->addMediaFromDisk($path, $disk)
            ->preservingOriginal()
            ->usingFileName($fileName)
            ->usingName($name)
            ->withCustomProperties([
                'collection' => $collection,
                'original_file_name' => $originalFileName,
                ...$customProperties,
            ])
            ->toMediaCollection($collection);

        $this->removeFilesOnRollback($media);
    }

    /**
     * @param  iterable<int, Media>  $stagedMedia
     * @param  (Closure(Media): bool)|null  $specialHandler
     */
    public function applyStagedMedia(HasMedia $model, iterable $stagedMedia, ?Closure $specialHandler = null): void
    {
        if (! $model instanceof Model) {
            throw new InvalidArgumentException('The media target must be a persisted model.');
        }

        $model->getConnection()->transaction(function () use ($model, $stagedMedia, $specialHandler): void {
            $model->newQuery()->whereKey($model->getKey())->lockForUpdate()->firstOrFail();
            $model->unsetRelation('media');
            $copies = [];

            foreach ($stagedMedia as $media) {
                if ($specialHandler instanceof Closure && $specialHandler($media) === true) {
                    continue;
                }

                $field = (string) $media->getCustomProperty('contribution_field', 'cover');

                if (! $model->getMediaCollection($field) instanceof MediaCollection) {
                    throw ValidationException::withMessages([
                        'pending_media' => __('A staged file targets an unsupported media collection.'),
                    ]);
                }

                $isSingle = (bool) $media->getCustomProperty('is_single', true);

                $replacement = $model->addMediaFromDisk($media->getPathRelativeToRoot(), $media->disk)
                    ->preservingOriginal()
                    ->usingFileName($media->file_name)
                    ->toMediaCollection($field);

                $this->removeFilesOnRollback($replacement);
                $copies[] = [$media, $field, $isSingle, $replacement];
            }

            foreach ($copies as [$media, $field, $isSingle, $replacement]) {
                if ($isSingle) {
                    $this->clearExcept($model, $field, [$replacement]);
                }

                $this->deleteMedia($media);
            }
        });
    }

    /** @param array<string, mixed> $customProperties */
    private function addMedia(
        HasMedia $model,
        UploadedFile $file,
        string $collection,
        ?string $name = null,
        array $customProperties = [],
    ): Media {
        $modelRecord = $model instanceof Model ? $model : null;
        $extension = (string) ($file->extension() ?: $file->getClientOriginalExtension());
        $fileName = MediaFileNamer::generateStorageFileName($modelRecord, $extension);

        return $model
            ->addMedia($file)
            ->usingFileName($fileName)
            ->usingName($name ?? MediaFileNamer::resolveDisplayNameFromModel(
                $modelRecord,
                $collection,
                $file->getClientOriginalName(),
            ))
            ->withCustomProperties([
                'collection' => $collection,
                'original_file_name' => $file->getClientOriginalName(),
                ...$customProperties,
            ])
            ->toMediaCollection($collection);
    }

    /** @param list<Media> $keep */
    private function clearExcept(HasMedia $model, string $collection, array $keep): void
    {
        $ids = array_map(static fn (Media $media) => $media->getKey(), $keep);

        $model->media()->where('collection_name', $collection)
            ->whereNotIn('id', $ids)
            ->eachById(fn (Media $media) => $this->deleteMedia($media));

        if ($model instanceof Model) {
            $model->unsetRelation('media');
        }
    }

    private function removeFiles(Media $media): void
    {
        try {
            $this->filesystem->removeAllFiles($media);
            $this->filesystem->removeResponsiveImages($media);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
