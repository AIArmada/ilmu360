<?php

declare(strict_types=1);

namespace App\Features\Events\Actions\Series;

use AIArmada\Events\Features\Catalog\Models\EventSeries;
use App\Features\Events\Support\EventModel;
use App\Platform\Media\MediaCollectionSync;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lorisleiva\Actions\Concerns\AsAction;
use RuntimeException;
use Spatie\MediaLibrary\HasMedia;

final readonly class SaveSeriesAction
{
    use AsAction;

    public function __construct(
        private MediaCollectionSync $mediaSyncService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(array $data, ?string $seriesId = null): EventSeries
    {
        if ($seriesId !== null && ! Str::isUuid($seriesId)) {
            throw ValidationException::withMessages(['series_id' => __('The selected series is invalid.')]);
        }

        $seriesClass = EventModel::series();

        return (new $seriesClass)->getConnection()->transaction(function () use ($seriesClass, $seriesId, $data): EventSeries {
            $creating = $seriesId === null;
            $series = $creating ? new $seriesClass : $seriesClass::query()->lockForUpdate()->findOrFail($seriesId);

            if (! $series instanceof EventSeries || ! $series instanceof HasMedia) {
                throw new RuntimeException('Expected a media-capable event series model.');
            }

            $series->fill([
                'title' => $this->normalizeRequiredString($data['title'] ?? $series->title, 'Series'),
                'slug' => $this->normalizeRequiredString($data['slug'] ?? $series->slug, 'slug'),
                'description' => array_key_exists('description', $data)
                    ? $this->normalizeOptionalString($data['description'])
                    : $series->description,
                'series_type' => $this->normalizeSeriesType($data['series_type'] ?? $series->series_type ?? 'recurring'),
                'visibility' => array_key_exists('visibility', $data)
                    ? $this->normalizeVisibility($data['visibility'])
                    : $this->normalizeVisibility($series->visibility ?? ($creating ? 'public' : null)),
                'status' => array_key_exists('status', $data)
                    ? (string) $data['status']
                    : ($creating ? 'active' : (string) $series->status),
            ]);

            $this->ensureUniqueSlug($seriesClass, $series, (string) $series->slug);
            if (! $series->save()) {
                throw new RuntimeException('Event series save was vetoed.');
            }

            $this->syncLanguages($series, $data);
            $this->syncMedia($series, $data);

            return $series->fresh(['languages', 'media']) ?? $series;
        });

    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncLanguages(EventSeries $series, array $data): void
    {
        if (! array_key_exists('languages', $data)) {
            return;
        }

        if (! method_exists($series, 'syncLanguages')) {
            throw new RuntimeException('Expected the event series model to support language assignments.');
        }

        $languages = $data['languages'] ?? [];

        if (! is_array($languages) || ! array_is_list($languages)) {
            throw ValidationException::withMessages(['languages' => __('The selected languages are invalid.')]);
        }

        $languageIds = [];

        foreach ($languages as $languageId) {
            if (! is_string($languageId) || ! Str::isUuid($languageId)) {
                throw ValidationException::withMessages(['languages' => __('The selected languages are invalid.')]);
            }

            $languageIds[] = $languageId;
        }

        $series->syncLanguages(array_values(array_unique($languageIds)));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncMedia(EventSeries&HasMedia $series, array $data): void
    {
        if (($data['clear_cover'] ?? false) === true) {
            $this->mediaSyncService->clearCollection($series, 'cover');
        }

        if (($data['clear_gallery'] ?? false) === true) {
            $this->mediaSyncService->clearCollection($series, 'gallery');
        }

        $cover = $data['cover'] ?? null;
        $gallery = $data['gallery'] ?? null;

        $this->mediaSyncService->syncSingle(
            $series,
            $cover instanceof UploadedFile ? $cover : null,
            'cover',
        );
        $this->mediaSyncService->syncMultiple(
            $series,
            is_array($gallery) ? $gallery : null,
            'gallery',
            replace: is_array($gallery),
        );
    }

    /**
     * @param  class-string<EventSeries>  $seriesClass
     */
    private function ensureUniqueSlug(string $seriesClass, EventSeries $series, string $slug): void
    {
        $query = $seriesClass::query()->where('slug', $slug);

        if ($series->exists) {
            $query->whereKeyNot($series->getKey());
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'slug' => __('The slug has already been taken.'),
            ]);
        }
    }

    private function normalizeVisibility(mixed $value): string
    {
        $visibility = is_scalar($value) ? trim((string) $value) : '';

        if (! in_array($visibility, ['public', 'unlisted', 'private'], true)) {
            throw ValidationException::withMessages([
                'visibility' => __('The selected series visibility is invalid.'),
            ]);
        }

        return $visibility;
    }

    private function normalizeSeriesType(mixed $value): string
    {
        $seriesType = is_scalar($value) ? trim((string) $value) : '';

        if ($seriesType === '') {
            throw ValidationException::withMessages([
                'series_type' => __('This field is required.'),
            ]);
        }

        return $seriesType;
    }

    private function normalizeRequiredString(mixed $value, string $field): string
    {
        $normalized = $this->normalizeOptionalString($value);

        if ($normalized === null) {
            throw ValidationException::withMessages([
                $field => __('This field is required.'),
            ]);
        }

        return $normalized;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : null;
    }
}
